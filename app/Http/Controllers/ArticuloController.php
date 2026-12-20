<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Articulo;
use App\Seccion;
use App\Unidad;
use App\Stock;
use DB;
use App\Exports\ArticulosExport;
use App\Exports\ArticulosExportCosto;
use App\Exports\articulosPreciosExport;
use Maatwebsite\Excel\Facades\Excel;
use Auth;
use App\ArticuloUnidad;
use App\Support\ArticuloLibre;
use App\Support\CameraSettings;
use App\Support\CloudinarySettings;
use App\Services\CloudinaryService;
use App\Oferta;
use App\Combo;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;




class ArticuloController extends Controller
{
    public function capturarImagen(Request $request)
    {
        $cfg = CameraSettings::all();
        $url = CameraSettings::snapshotUrl($cfg);

        if ($url === '') {
            return response()->json([
                'success' => false,
                'message' => 'Configurá la URL/IP de la cámara en Ajustes.',
            ], 422);
        }

        $nombre = 'articulo_' . time() . '_' . mt_rand(1000, 9999) . '.jpg';

        try {
            $options = [
                'verify' => false,
                'timeout' => 12,
            ];

            if ($cfg['user'] !== '') {
                $options['auth'] = [$cfg['user'], $cfg['password'], 'digest'];
            }

            $client = new Client($options);
            $response = $client->get($url);

            if ($response->getStatusCode() === 200) {
                $body = (string) $response->getBody();
                if (strlen($body) < 100) {
                    return response()->json([
                        'success' => false,
                        'message' => 'La cámara no devolvió una imagen válida.',
                    ], 422);
                }

                if (CloudinarySettings::isEnabled()) {
                    $cloudRes = CloudinaryService::upload($body, [
                        'folder' => CloudinarySettings::getFolder(),
                    ]);

                    if ($cloudRes['success']) {
                        return response()->json([
                            'success'  => true,
                            'path'     => $cloudRes['url'],
                            'filename' => $cloudRes['url'],
                            'driver'   => 'cloudinary',
                        ]);
                    }

                    Log::warning('Fallo subida de captura CCTV a Cloudinary, usando almacenamiento local: ' . ($cloudRes['message'] ?? ''));
                }

                Storage::disk('public')->put('articulos/' . $nombre, $body);

                return response()->json([
                    'success'  => true,
                    'path'     => asset('storage/articulos/' . $nombre),
                    'filename' => $nombre,
                    'driver'   => 'local',
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Error al capturar imagen. Código HTTP: ' . $response->getStatusCode(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'No se pudo capturar: ' . $e->getMessage(),
            ], 422);
        }
    }

    public function subirImagen(Request $request)
    {
        $request->validate([
            'imagen' => 'required|file|mimes:jpeg,jpg,png,webp|max:5120',
        ], [
            'imagen.required' => 'Seleccioná un archivo de imagen.',
            'imagen.mimes' => 'Solo se permiten JPG, PNG o WEBP.',
            'imagen.max' => 'La imagen no puede superar 5 MB.',
        ]);

        $file = $request->file('imagen');

        if (CloudinarySettings::isEnabled()) {
            $cloudRes = CloudinaryService::upload($file, [
                'folder' => CloudinarySettings::getFolder(),
            ]);

            if ($cloudRes['success']) {
                return response()->json([
                    'success'  => true,
                    'path'     => $cloudRes['url'],
                    'filename' => $cloudRes['url'],
                    'driver'   => 'cloudinary',
                ]);
            }

            Log::warning('Fallo subida a Cloudinary, usando almacenamiento local: ' . ($cloudRes['message'] ?? ''));
        }

        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        $nombre = 'articulo_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;
        Storage::disk('public')->putFileAs('articulos', $file, $nombre);

        return response()->json([
            'success'  => true,
            'path'     => asset('storage/articulos/' . $nombre),
            'filename' => $nombre,
            'driver'   => 'local',
        ]);
    }

    public $request= '';
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('permiso:articulos,open')->only(['index']);
        $this->middleware('permiso:articulos,add')->only(['store', 'capturarImagen', 'subirImagen']);
        $this->middleware('permiso:articulos,edit')->only(['update', 'toggleActivo', 'actualizarStock']);
        $this->middleware('permiso:articulos,del')->only(['destroy']);
        $this->middleware('permiso:articulos,export')->only(['export', 'exportPrecio', 'export_costo']);
        $this->middleware('permiso:ajuste,open')->only(['cm', 'cmupdate']);
        $this->middleware('accion:articulo_ver_costo')->only(['export_costo']);
    }
    public function index()
    {
        
        $secciones= Seccion::All();
        $unidades = Unidad::All();
        return view('articulo',compact('secciones','unidades'));
    }
    public function cm(){
        $secciones= Seccion::All();
        $unidades = Unidad::All();
        $camara = CameraSettings::publicConfig();
        return view('articulo.cm',compact('secciones','unidades','camara'));
    }
    public function cmupdate($id){
        $secciones= Seccion::All();
        $unidades = Unidad::All();
        $camara = CameraSettings::publicConfig();
        return view('articulo.cm',compact('secciones','unidades','camara'))->with('id',$id);
    }
    public function getArticulo(Request $request){
        $criterios = ["producto_nombre","producto_c_barra"];
        $columnas= ["articulos.producto_nombre","articulos.articulos_cod", "articulos.pre_venta1"];
        $columna=$columnas[$request->col ?? 0];
        $criterio=$criterios[$request->criterio ?? 0];
        $seccion= $request->seccion;
        $buscar = $request->buscar;
        $idsucursal= isset($request->suc) ? $request->suc : null;
        
            $articulos = Articulo::join('stock', 'articulos.articulos_cod', '=', 'stock.articulos_cod')
            ->join('presentacion','articulos.present_cod','=','presentacion.present_cod')
            ->join('unidad','articulos.uni_codigo','=','unidad.uni_codigo')
            ->select(
                'articulos.*',
                'presentacion.present_descripcion',
                DB::raw('SUM(stock.cantidad) AS cantidad'),
                DB::raw('MIN(stock.id_stock) AS id_stock'),
                'unidad.uni_nombre',
                'unidad.uni_abreviatura',
                DB::raw("(SELECT COUNT(*) FROM stock sv WHERE sv.ARTICULOS_cod = articulos.ARTICULOS_cod AND sv.stock_fech_venc IS NOT NULL AND sv.stock_fech_venc > '1900-01-01' AND sv.stock_fech_venc <> '2030-01-01') AS tiene_vencimiento"),
                DB::raw('(SELECT COUNT(*) FROM ofertas o WHERE o.articulos_cod = articulos.ARTICULOS_cod AND o.activo = 1) AS tiene_oferta'),
                DB::raw('(SELECT COUNT(*) FROM combo_items ci INNER JOIN combos c ON c.id = ci.combo_id AND c.activo = 1 WHERE ci.articulos_cod = articulos.ARTICULOS_cod) AS en_combo')
            )
            ->where('articulos.producto_c_barra', '!=', ArticuloLibre::CODIGO_BARRA)
            ->when($this->soloInactivos($request), function ($query) {
                $query->where('articulos.activo', 0);
            })
            ->when(!$this->soloInactivos($request) && !$this->incluyeInactivos($request), function ($query) {
                $query->where('articulos.activo', 1);
            })
            ->descripcion($buscar)
            ->seccion($seccion)
            ->bysucursal($idsucursal)
            ->groupBy('articulos.articulos_cod')
            ->orderBy($columna, $request->ord ?? 'ASC')
            ->get();
        
        return $articulos;
    }

    /**
     * Ofertas y combos vinculados a un artículo (detalle desde listado).
     */
    public function promoDetalle($id)
    {
        $articulo = Articulo::find($id);
        if (!$articulo) {
            return response()->json(['ok' => false, 'message' => 'Artículo no encontrado'], 404);
        }

        $ofertas = Oferta::where('articulos_cod', $id)
            ->orderBy('activo', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->map(function ($o) use ($articulo) {
                $precioBase = (float) $articulo->pre_venta1;
                return [
                    'id' => $o->id,
                    'nombre' => $o->nombre,
                    'codigo' => $o->codigo,
                    'tipo' => $o->tipo,
                    'cantidad_min' => $o->cantidad_min !== null ? (float) $o->cantidad_min : null,
                    'fecha_desde' => $o->fecha_desde,
                    'fecha_hasta' => $o->fecha_hasta,
                    'descuento_tipo' => $o->descuento_tipo,
                    'descuento_valor' => (float) $o->descuento_valor,
                    'precio_final' => $o->precioFinal($precioBase),
                    'activo' => (int) $o->activo,
                    'observacion' => $o->observacion,
                ];
            });

        $combos = Combo::with(['items.articulo'])
            ->whereHas('items', function ($q) use ($id) {
                $q->where('articulos_cod', $id);
            })
            ->orderBy('activo', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->map(function ($c) {
                return [
                    'id' => $c->id,
                    'nombre' => $c->nombre,
                    'codigo' => $c->codigo,
                    'precio' => (float) $c->precio,
                    'precio_credito' => (float) ($c->precio_credito ?? 0),
                    'precio_lista' => (float) $c->precio_lista,
                    'activo' => (int) $c->activo,
                    'observacion' => $c->observacion,
                    'items' => $c->items->map(function ($it) {
                        return [
                            'articulos_cod' => (int) $it->articulos_cod,
                            'cantidad' => (float) $it->cantidad,
                            'precio_ref' => (float) $it->precio_ref,
                            'nombre' => optional($it->articulo)->producto_nombre,
                        ];
                    })->values(),
                ];
            });

        return response()->json([
            'ok' => true,
            'articulo' => [
                'cod' => $articulo->ARTICULOS_cod,
                'nombre' => $articulo->producto_nombre,
                'c_barra' => $articulo->producto_c_barra,
                'precio' => (float) $articulo->pre_venta1,
            ],
            'ofertas' => $ofertas->values(),
            'combos' => $combos->values(),
        ]);
    }

    public function getInventario(Request $request)
    {
        $desde = $request->desde ?: date('Y-m-01');
        $hasta = $request->hasta ?: date('Y-m-d');
        $seccion = (int) $request->seccion;
        $sucursal = (int) $request->sucursal;
        $buscar = trim($request->buscar);

        $params = [
            'desde_c' => $desde,
            'hasta_c' => $hasta,
            'desde_v' => $desde,
            'hasta_v' => $hasta
        ];

        $stockWhere = '';
        $compraWhere = '';
        $ventaWhere = '';

        if ($sucursal > 0) {
            $stockWhere = " WHERE s.suc_cod = :suc_s ";
            $compraWhere = " AND c.suc_cod = :suc_c ";
            $ventaWhere = " AND v.suc_cod = :suc_v ";
            $params['suc_s'] = $sucursal;
            $params['suc_c'] = $sucursal;
            $params['suc_v'] = $sucursal;
        }

        $whereExtra = " WHERE a.producto_nombre IS NOT NULL AND a.producto_nombre != '' ";
        if ($seccion > 0) {
            $whereExtra .= " AND a.present_cod = :seccion ";
            $params['seccion'] = $seccion;
        }
        if (!empty($buscar)) {
            $whereExtra .= " AND (a.producto_nombre LIKE :buscar OR a.producto_c_barra LIKE :buscar_c) ";
            $params['buscar'] = "%{$buscar}%";
            $params['buscar_c'] = "%{$buscar}%";
        }

        $sql = "SELECT 
                    a.ARTICULOS_cod,
                    a.producto_c_barra,
                    a.producto_nombre,
                    COALESCE(a.producto_costo_compra, 0) AS costo,
                    COALESCE(a.pre_venta1, 0) AS pre_venta1,
                    COALESCE(p.present_descripcion, 'General') AS present_descripcion,
                    COALESCE(stk.cantidad, 0) AS cantidad,
                    COALESCE(ent.entrada, 0) AS entrada,
                    COALESCE(sal.salida, 0) AS salida
                FROM articulos a
                LEFT JOIN presentacion p ON a.present_cod = p.present_cod
                LEFT JOIN (
                    SELECT s.ARTICULOS_cod, SUM(s.cantidad) AS cantidad 
                    FROM stock s 
                    {$stockWhere}
                    GROUP BY s.ARTICULOS_cod
                ) stk ON a.ARTICULOS_cod = stk.ARTICULOS_cod
                LEFT JOIN (
                    SELECT dc.ARTICULOS_cod, SUM(dc.compra_cantidad) AS entrada 
                    FROM detalle_compra dc 
                    INNER JOIN compra c ON dc.compra_cod = c.compra_cod 
                    WHERE DATE(c.compra_fecha) BETWEEN :desde_c AND :hasta_c
                    {$compraWhere}
                    GROUP BY dc.ARTICULOS_cod
                ) ent ON a.ARTICULOS_cod = ent.ARTICULOS_cod
                LEFT JOIN (
                    SELECT dv.ARTICULOS_cod, SUM(dv.venta_cantidad) AS salida 
                    FROM detalle_venta dv 
                    INNER JOIN ventas v ON dv.nro_fact_ventas = v.nro_fact_ventas 
                    WHERE DATE(v.venta_fecha) BETWEEN :desde_v AND :hasta_v
                    {$ventaWhere}
                    GROUP BY dv.ARTICULOS_cod
                ) sal ON a.ARTICULOS_cod = sal.ARTICULOS_cod
                {$whereExtra}
                ORDER BY a.producto_nombre ASC";

        return DB::select($sql, $params);
    }
    public function getPrecios($id){
        return DB::select("SELECT id_precio, truncate(precio,0) as p, truncate(margen,0) as m, truncate(monto_cuota,0) as c, cant_cuota FROM precios WHERE articulos_cod = ? ORDER BY cant_cuota ASC, id_precio ASC", [$id]);
    }
    public function getPreciosPorCuota(Request $request){
        $codigos = $request->input('codigos', []);
        $cantCuota = (int) $request->input('cant_cuota');

        if (empty($codigos) || $cantCuota <= 0) {
            return response()->json([]);
        }

        $cleanCodigos = [];
        foreach ($codigos as $c) {
            $c = (int) $c;
            if ($c > 0) {
                $cleanCodigos[] = $c;
            }
        }

        if (empty($cleanCodigos)) {
            return response()->json([]);
        }

        $cleanCodigos = array_values(array_unique($cleanCodigos));
        $placeholders = implode(',', array_fill(0, count($cleanCodigos), '?'));
        $params = array_merge($cleanCodigos, [$cantCuota]);

        $sql = "SELECT articulos_cod, id_precio, truncate(precio,0) as precio, truncate(monto_cuota,0) as monto_cuota, cant_cuota 
                FROM precios 
                WHERE articulos_cod IN ($placeholders) AND cant_cuota = ? AND precio > 0";

        $precios = DB::select($sql, $params);
        return response()->json($precios);
    }
    public function getByCodigo(Request $request){
        return Articulo::join('stock', 'articulos.articulos_cod', '=', 'stock.articulos_cod')
            ->join('presentacion','articulos.present_cod','=','presentacion.present_cod')
            ->join('unidad','articulos.uni_codigo','=','unidad.uni_codigo')
            ->select(  'articulos.*','presentacion.present_descripcion',DB::raw('SUM(stock.cantidad) AS cantidad'),'unidad.uni_nombre','unidad.uni_abreviatura')
            ->where('articulos.producto_c_barra','=',$request->codigo)
            ->groupBy('articulos.articulos_cod')
            ->first();
    }
    public function getById(Request $request){
        return Articulo::join('stock', 'articulos.articulos_cod', '=', 'stock.articulos_cod')
            ->join('presentacion','articulos.present_cod','=','presentacion.present_cod')
            ->join('unidad','articulos.uni_codigo','=','unidad.uni_codigo')
            ->select(  'articulos.*','presentacion.present_descripcion',DB::raw('SUM(stock.cantidad) AS cantidad'),'unidad.uni_nombre','unidad.uni_abreviatura')
            ->where('articulos.articulos_cod','=',$request->codigo)
            ->groupBy('articulos.articulos_cod')
            ->first();
    }
    public function validarCbarra(Request $request){
        return Articulo::where('producto_c_barra',$request->cbarra)->count();
    }
    public function getUltimo(){
        return Articulo::max('articulos_cod');
    }
    public function reservarCodigo(Request $request){
       
        $articulo= new Articulo();
        $articulo->ARTICULOS_cod= $request->codigo;
        $articulo->uni_codigo=1;
        $articulo->present_cod=1;
        $articulo->save();
        return ["success"=>"OK"];
    }

  

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        
        $articulo= new Articulo();
        $articulo->uni_codigo=$request->articulo['unidad']; 
        $articulo->present_cod =  $request->articulo['seccion'];
        $articulo->producto_nombre = $request->articulo['descripcion'];
        $articulo->producto_costo_compra = $request->articulo['costo'];
        $articulo->producto_costo_venta = $request->articulo['p1'];
        $articulo->foto = $request->filled('imagen') ? $request->input('imagen') : '';
        $articulo->producto_fecHab = '0';
        $articulo->producto_vencimiento = '2030-01-01';
        $articulo->pre_venta1 = $request->articulo['p1'];
        $articulo->pre_venta2 = $request->articulo['p2'];
        $articulo->pre_venta3 = $request->articulo['p3'];
        $articulo->pre_venta4 = $request->articulo['p4'];
        $articulo->pre_venta5= $request->articulo['p5'];
        $articulo->producto_ubicacion = is_null($request->articulo['ubicacion'])? '' : $request->articulo['ubicacion'];
        $articulo->producto_peso = '0';
        $articulo->producto_factor =$request->articulo['factor'];
        $articulo->pre_margen1 = $request->articulo['m1'];
        $articulo->pre_margen2 = $request->articulo['m2'];
        $articulo->pre_margen3 = $request->articulo['m3'];
        $articulo->pre_margen4 = $request->articulo['m4'];
        $articulo->pre_margen5 = $request->articulo['m5'];
        $articulo->producto_indicaciones= is_null($request->articulo['indicaciones']) ? '' : $request->articulo['indicaciones'];
        $articulo->producto_dosis= is_null($request->articulo['modouso']) ? '' :$request->articulo['modouso'] ;
        $articulo->producto_formula= '';
        $articulo->producto_dimagen= '';
        $articulo->activo = $this->activoDesdeRequest($request, 1);
        $articulo->save();
        $articulo= Articulo::latest('ARTICULOS_cod', 'desc')->first();
        $cbarra= null;
        if (!is_null($request->articulo['c_barra'])){
            $cbarra=$request->articulo['c_barra'];
        }else{
            $cbarra= $this->rellenar($articulo->ARTICULOS_cod);
        }
        Articulo::where('articulos_cod',$articulo->ARTICULOS_cod)->update([
            'producto_c_barra'=>$cbarra
        ]);
        $stock= array();
        $filasStock = is_array($request->stock) ? $request->stock : [];
        for ($i=0; $i <count($filasStock); $i++){
            $temp= array('sucursal' => $filasStock[$i]['sucursal'],
                'cantidad' => $filasStock[$i]['cantidad'],
                'vencimiento' => $filasStock[$i]['vencimiento'],
                'loteold' => $filasStock[$i]['loteold'],
                'lotenew' => $filasStock[$i]['lotenew']);
            array_push($stock,$temp);
        }
        for ($i=0; $i <count($stock) ; $i++) { 
            $s = new Stock();
            $s->articulos_cod= $articulo->ARTICULOS_cod;
            $s->suc_cod=$request->stock[$i]['sucursal'];
            $s->cantidad= $request->stock[$i]['cantidad'];
            $s->stock_fech_venc= $this->setVencimiento($request->stock[$i]['vencimiento']);
            $s->lote_nro= $request->stock[$i]['lotenew'];
            $s->save();
            
        }
       
        $suma= 0;
        for($i=0;$i<=10;$i++){
            $suma += intval($request->precios[$i]["p"]);
        }
        if($suma > 0 ){
            for($i=2;$i<=18;$i++){
                DB::insert('INSERT INTO precios VALUES (?,?,?,?,?,?)',[$i,$articulo->ARTICULOS_cod,$request->precios[$i-2]["p"],$request->precios[$i-2]["m"],$i,$request->precios[$i-2]["c"]]);
            }
        }
        if (isset($request->unidades_venta)) {
            foreach ($request->unidades_venta as $unidad) {
                $articuloUnidad = new ArticuloUnidad();
                $articuloUnidad->articulo_id = $articulo->articulos_cod;
                $articuloUnidad->unidad_id = $unidad['unidad_id'];
                $articuloUnidad->factor_conversion = $unidad['factor_conversion'];
                $articuloUnidad->precio_venta = $unidad['precio_venta'];
                $articuloUnidad->es_principal = $unidad['es_principal'] ?? false;
                $articuloUnidad->save();
            }
        }
        return $articulo->ARTICULOS_cod;
        
    }

    private function rellenar($codigo){
       return str_pad($codigo,7,"0",STR_PAD_LEFT);
    }

 

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
       // return $request;
        
        $data = [
            'uni_codigo'=>$request->articulo['unidad'], 
            'producto_c_barra'=>$request->articulo['c_barra'],
            'present_cod' =>  $request->articulo['seccion'],
            'producto_nombre' => $request->articulo['descripcion'],
            'producto_costo_compra' => $request->articulo['costo'],
            'producto_costo_venta' => $request->articulo['p1'],
            'producto_fecHab' => '0',
            'producto_vencimiento' => '2030-01-01',
            'pre_venta1' => $request->articulo['p1'],
            'pre_venta2' => $request->articulo['p2'],
            'pre_venta3' => $request->articulo['p3'],
            'pre_venta4' => $request->articulo['p4'],
            'pre_venta5' => $request->articulo['p5'],
            'producto_ubicacion' => is_null($request->articulo['ubicacion']) ? '' : $request->articulo['ubicacion'] ,
            'producto_peso' => '0',
            'producto_factor' =>$request->articulo['factor'],
            'pre_margen1' => $request->articulo['m1'],
            'pre_margen2' => $request->articulo['m2'],
            'pre_margen3' => $request->articulo['m3'],
            'pre_margen4' => $request->articulo['m4'],
            'pre_margen5' => $request->articulo['m5'],
            'producto_indicaciones'=> is_null($request->articulo['indicaciones']) ? '' : $request->articulo['indicaciones'],
            'producto_dosis'=> is_null($request->articulo['modouso']) ? '' :$request->articulo['modouso'] ,
            'producto_formula'=> '',
            'producto_dimagen'=> ''
        ];
        $activo = $this->activoDesdeRequest($request, null);
        if ($activo !== null) {
            $data['activo'] = $activo;
        }

        if ($request->exists('imagen')) {
            $data['foto'] = (string) ($request->input('imagen') ?? '');
        }

        $ok= Articulo::where('articulos_cod',$id)->update($data);
        $this->guardarStockArticulo($id, $request->input('stock', []));
        $suma = 0;
        for($i=0;$i<=10;$i++){
            $suma += intval($request->precios[$i]["p"]);
        }
        for($i=0;$i< count($request->precios);$i++){
            if($request->articulo['existePrecios']){
                DB::update('UPDATE precios SET precio= ?,margen=?, cant_cuota=?, monto_cuota=? WHERE id_precio=? AND articulos_cod=?',[$request->precios[$i]["p"],$request->precios[$i]["m"],$i+2,$request->precios[$i]["c"],$i+2,$id]);
            }else{
                if($suma > 0){
                    DB::insert('INSERT INTO precios VALUES (?,?,?,?,?,?)',[$i+2,$id,$request->precios[$i]["p"],$request->precios[$i]["m"],$i+2,$request->precios[$i]["c"]]);
                }
            }
            
        }
        //$ok= $ok ? "OK": "ERROR";
        return $ok;
    }
    /**
     * Muestra u oculta el artículo en el buscador de ventas, compras y presupuestos.
     */
    public function toggleActivo(Request $request, $id)
    {
        $articulo = Articulo::where('articulos_cod', $id)->first();
        if (!$articulo) {
            return response()->json(['message' => 'Artículo no encontrado.'], 404);
        }

        if ($articulo->producto_c_barra === ArticuloLibre::CODIGO_BARRA) {
            return response()->json(['message' => 'El ítem libre no se puede ocultar del buscador.'], 422);
        }

        $activo = $request->has('activo')
            ? ((int) $request->input('activo') === 1 ? 1 : 0)
            : ((int) $articulo->activo === 1 ? 0 : 1);

        Articulo::where('articulos_cod', $id)->update(['activo' => $activo]);

        return response()->json([
            'ok' => true,
            'activo' => $activo,
        ]);
    }

    private function soloInactivos(Request $request)
    {
        $valor = $request->input('solo_inactivos');
        return $valor === true || $valor === 1 || $valor === '1' || $valor === 'true';
    }

    private function incluyeInactivos(Request $request)
    {
        $valor = $request->input('incluir_inactivos');
        return $valor === true || $valor === 1 || $valor === '1' || $valor === 'true';
    }

    private function activoDesdeRequest(Request $request, $default)
    {
        if (!$request->exists('articulo.activo') && !$request->has('articulo.activo')) {
            return $default;
        }
        return (int) $request->input('articulo.activo') === 0 ? 0 : 1;
    }

    /**
     * Guarda las cantidades de stock. Alcanza el permiso de editar artículos.
     */
    public function actualizarStock(Request $request, $id)
    {
        $articulo = Articulo::where('articulos_cod', $id)->first();
        if (!$articulo) {
            return response()->json(['message' => 'Artículo no encontrado.'], 404);
        }

        $this->guardarStockArticulo($id, $request->input('stock', []));
        $total = (int) Stock::where('articulos_cod', $id)->sum('cantidad');

        return response()->json([
            'ok' => true,
            'stock' => $total,
        ]);
    }

    private function guardarStockArticulo($articuloId, $filas)
    {
        if (!is_array($filas)) {
            return;
        }

        foreach ($filas as $row) {
            if (!is_array($row)) {
                continue;
            }

            $idStock = isset($row['id']) ? (int) $row['id'] : 0;
            $cantidad = isset($row['cantidad']) ? (int) $row['cantidad'] : 0;
            $vencimiento = $this->setVencimiento(isset($row['vencimiento']) ? $row['vencimiento'] : null);
            $lote = isset($row['lotenew']) ? (string) $row['lotenew'] : '';
            if (strlen($lote) > 10) {
                $lote = substr($lote, 0, 10);
            }
            $sucursal = isset($row['sucursal']) ? (int) $row['sucursal'] : 0;

            $existe = $idStock > 0
                && Stock::where('id_stock', $idStock)->where('articulos_cod', $articuloId)->exists();

            if ($existe) {
                $datos = [
                    'cantidad' => $cantidad,
                    'stock_fech_venc' => $vencimiento,
                    'lote_nro' => $lote,
                ];
                if ($sucursal > 0) {
                    $datos['suc_cod'] = $sucursal;
                }
                Stock::where('id_stock', $idStock)->where('articulos_cod', $articuloId)->update($datos);
            } else {
                $stock = new Stock();
                $stock->articulos_cod = $articuloId;
                $stock->suc_cod = $sucursal > 0 ? $sucursal : 1;
                $stock->cantidad = $cantidad;
                $stock->stock_fech_venc = $vencimiento;
                $stock->lote_nro = $lote;
                $stock->save();
            }
        }
    }

    private function setVencimiento($fecha){
        if(empty($fecha) || $fecha=="Sin vencimiento"){
            return "2030-01-01";
        }
        return $fecha;
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if( Auth::user()->roles()->first()->nom_rol=='Administrador'){
            DB::select("delete from stock where articulos_cod=?",[$id]);
            DB::select("delete from precios where articulos_cod=?",[$id]);
            $articulo= Articulo::where('ARTICULOS_cod',$id)->delete();
            if($articulo){
                return "OK";
            }else{
                return "Error";
            }
        }
        return "Sin Privilegio...";
    }
    public function informe(){
        return view('informes.articulo');
    }
    public function export(Request $request){
        //return Excel::download(new ArticulosExport, 'articulos.xlsx');
        //return (new InvoicesExport(2018))->download('invoices.xlsx');
        return (new ArticulosExport)->filtro($request)->download('articulos.xlsx');
    }
    public function export_costo(Request $request){
        //return Excel::download(new ArticulosExport, 'articulos.xlsx');
        //return (new InvoicesExport(2018))->download('invoices.xlsx');
        return (new ArticulosExportCosto)->filtro($request)->download('articulos.xlsx');
    }
    public function exportPrecio(Request $request){
      
        $date = date('d_m_Y');
       return (new articulosPreciosExport)->filtro($request)->download($date.'_precioscreditos.xlsx');
    }
   
}
