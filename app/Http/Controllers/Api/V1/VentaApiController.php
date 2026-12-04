<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\VentaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class VentaApiController extends ApiController
{
    public function index(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'ventas', 'open')) {
            return $deny;
        }

        $desde = $request->input('desde', date('Y-m-d'));
        $hasta = $request->input('hasta', date('Y-m-d'));
        $sucursal = (int) $request->input('sucursal', 0);
        $cliente = (int) $request->input('cliente', 0);
        $limit = (int) $request->input('limit', 40);
        if ($limit < 1) {
            $limit = 40;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $query = DB::table('ventas as v')
            ->join('clientes as c', 'v.clientes_cod', '=', 'c.CLIENTES_cod')
            ->select(
                'v.nro_fact_ventas',
                'v.venta_fecha',
                'v.venta_total',
                'v.venta_descuento',
                'v.tipo_factura',
                'v.forma_cobro',
                'v.documento',
                'v.cant_cuotas',
                'v.suc_cod',
                'v.cod_usuarios',
                'c.cliente_nombre',
                'c.cliente_ci'
            )
            ->whereBetween(DB::raw('DATE(v.venta_fecha)'), [$desde, $hasta])
            ->when($sucursal > 0, function ($builder) use ($sucursal) {
                $builder->where('v.suc_cod', $sucursal);
            })
            ->when($cliente > 0, function ($builder) use ($cliente) {
                $builder->where('v.clientes_cod', $cliente);
            })
            ->orderBy('v.nro_fact_ventas', 'DESC')
            ->limit($limit);

        return $this->ok([
            'ventas' => $query->get()->map(function ($v) {
                return $this->cabecera($v);
            })->values(),
        ]);
    }

    public function show($id)
    {
        if ($deny = $this->exigir($this->user(), 'ventas', 'open')) {
            return $deny;
        }

        $venta = DB::table('ventas as v')
            ->join('clientes as c', 'v.clientes_cod', '=', 'c.CLIENTES_cod')
            ->where('v.nro_fact_ventas', $id)
            ->select('v.*', 'c.cliente_nombre', 'c.cliente_ci', 'c.cliente_cel')
            ->first();
        if (!$venta) {
            return $this->fail('Venta no encontrada.', 404);
        }

        $detalle = DB::table('detalle_venta as dv')
            ->leftJoin('articulos as a', 'dv.ARTICULOS_cod', '=', 'a.articulos_cod')
            ->where('dv.nro_fact_ventas', $id)
            ->select(
                'dv.ARTICULOS_cod',
                'dv.venta_cantidad',
                'dv.venta_precio',
                'dv.precio_compra',
                'dv.descripcion_libre',
                'a.producto_nombre',
                'a.producto_c_barra'
            )
            ->get();

        $cuotas = DB::table('ctas_cobrar')->where('nro_fact_ventas', $id)->orderBy('nro_cuotas')->get();

        return $this->ok([
            'venta' => $this->cabecera($venta),
            'items' => collect($detalle)->map(function ($d) {
                $nombre = trim((string) $d->descripcion_libre);
                if ($nombre === '') {
                    $nombre = $d->producto_nombre;
                }
                return [
                    'articulo_id' => (int) $d->ARTICULOS_cod,
                    'codigo_barra' => $d->producto_c_barra,
                    'nombre' => $nombre,
                    'cantidad' => (float) $d->venta_cantidad,
                    'precio' => (float) $d->venta_precio,
                    'costo' => (float) $d->precio_compra,
                ];
            })->values(),
            'cuotas' => collect($cuotas)->map(function ($c) {
                return [
                    'nro' => (int) $c->nro_cuotas,
                    'venta_id' => (int) $c->nro_fact_ventas,
                    'monto' => (float) $c->monto_cuota,
                    'cobrado' => (float) $c->monto_cobrado,
                    'saldo' => (float) $c->monto_saldo,
                    'vencimiento' => $c->fecha_venc,
                    'estado' => (string) $c->estado,
                    'interes' => (float) $c->interes,
                ];
            })->values(),
        ]);
    }

    public function store(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'ventas', 'add')) {
            return $deny;
        }

        try {
            $payload = $request->has('ventaCabecera') ? $request->all() : $this->mapear($request);
        } catch (ValidationException $e) {
            return $this->fail($e->validator->errors()->first(), 422, [
                'errors' => $e->errors(),
            ]);
        }

        try {
            $result = app(VentaController::class)->store(Request::create('/venta', 'POST', $payload));
        } catch (\Throwable $e) {
            Log::error('api venta: ' . $e->getMessage());
            return $this->fail('No se pudo registrar la venta.', 500);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) {
            $body = $result->getData(true);
            if (!isset($body['ok'])) {
                $body['ok'] = $result->getStatusCode() < 400;
            }
            if (!isset($body['message']) && isset($body['error'])) {
                $body['message'] = $body['error'];
            }
            return response()->json($body, $result->getStatusCode());
        }

        return $this->ok([
            'message' => 'Venta registrada.',
            'nro_fact_ventas' => (int) $result,
        ], 201);
    }

    public function anular($id)
    {
        if ($deny = $this->exigir($this->user(), 'anular_venta', 'del')) {
            return $deny;
        }

        try {
            $result = app(VentaController::class)->destroy(Request::create('/anular_venta', 'POST', [
                'id' => $id,
            ]));
        } catch (\Throwable $e) {
            Log::error('api anular venta: ' . $e->getMessage());
            return $this->fail('No se pudo anular la venta.', 500);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) {
            $body = $result->getData(true);
            if (!isset($body['ok'])) {
                $body['ok'] = $result->getStatusCode() < 400;
            }
            return response()->json($body, $result->getStatusCode());
        }

        return $this->ok(['message' => 'Venta anulada.']);
    }

    private function mapear(Request $request)
    {
        $items = $request->input('items', []);
        if (!is_array($items) || count($items) === 0) {
            throw ValidationException::withMessages([
                'items' => 'La venta necesita al menos un artículo.',
            ]);
        }

        $sucursal = (int) $request->input('sucursal', 0);
        $operacion = (int) $request->input('nro_operacion', 0);
        if ($sucursal < 1 || $operacion < 1) {
            throw ValidationException::withMessages([
                'sucursal' => 'Indicá sucursal y nro_operacion de la caja abierta.',
            ]);
        }

        $detalle = [];
        $subtotal = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $cantidad = (float) (isset($item['cantidad']) ? $item['cantidad'] : 0);
            $factorVenta = max(1, (float) (isset($item['factor_venta']) ? $item['factor_venta'] : 1));
            $precio = (float) (isset($item['precio']) ? $item['precio'] : 0);
            if ($cantidad <= 0) {
                throw ValidationException::withMessages([
                    'items' => 'Cada artículo necesita cantidad mayor a cero.',
                ]);
            }
            $subtotal += $precio * $cantidad;
            $detalle[] = [
                'codigo' => isset($item['articulo_id']) ? $item['articulo_id'] : (isset($item['codigo']) ? $item['codigo'] : null),
                'cantidad' => $cantidad,
                'factor_venta' => $factorVenta,
                'precio' => $precio,
                'costo' => (isset($item['costo']) ? (float) $item['costo'] : 0) * $factorVenta,
                'idstock' => isset($item['id_stock']) ? $item['id_stock'] : null,
                'descripcion' => isset($item['nombre']) ? $item['nombre'] : (isset($item['descripcion']) ? $item['descripcion'] : ''),
                'descripcion_libre' => isset($item['descripcion_libre']) ? $item['descripcion_libre'] : null,
                'es_libre' => !empty($item['es_libre']),
                'es_combo' => !empty($item['es_combo']),
                'componentes' => isset($item['componentes']) ? $item['componentes'] : [],
            ];
        }

        $descuento = (float) $request->input('descuento', 0);
        if ($descuento < 0) {
            $descuento = 0;
        }
        $total = $subtotal - $descuento;
        if ($total < 0) {
            throw ValidationException::withMessages([
                'descuento' => 'El descuento no puede superar el total.',
            ]);
        }

        $condicion = (string) $request->input('condicion', '1');
        $cuotasIn = $request->input('cuotas', []);
        $cuotas = [];
        if ($condicion !== '1') {
            if (!is_array($cuotasIn) || count($cuotasIn) === 0) {
                throw ValidationException::withMessages([
                    'cuotas' => 'La venta a crédito necesita el plan de cuotas.',
                ]);
            }
            $suma = 0;
            $nro = 1;
            foreach ($cuotasIn as $cuota) {
                if (!is_array($cuota)) {
                    continue;
                }
                $monto = (float) (isset($cuota['monto']) ? $cuota['monto'] : 0);
                $suma += $monto;
                $cuotas[] = [
                    'nro' => isset($cuota['nro']) ? (int) $cuota['nro'] : $nro,
                    'tipo' => isset($cuota['tipo']) ? $cuota['tipo'] : 'Cuota',
                    'monto' => $monto,
                    'vencimiento' => isset($cuota['vencimiento']) ? $cuota['vencimiento'] : date('Y-m-d'),
                    'interes' => isset($cuota['interes']) ? $cuota['interes'] : 0,
                ];
                $nro++;
            }
            if (abs($suma - $total) > 1) {
                throw ValidationException::withMessages([
                    'cuotas' => 'La suma de las cuotas (' . $suma . ') no coincide con el total (' . $total . ').',
                ]);
            }
        }

        return [
            'ventaCabecera' => [
                'idSucursal' => $sucursal,
                'nro_operacion' => $operacion,
                'clienteId' => (int) $request->input('cliente_id', 1),
                'fecha' => $request->input('fecha', date('Y-m-d')),
                'condicionventa' => $condicion,
                'formacobro' => (string) $request->input('forma_cobro', '1'),
                'documento' => $request->input('documento', 'Ticket'),
                'descuento' => $descuento,
                'total' => $total,
            ],
            'detalle' => $detalle,
            'cuotas' => $cuotas,
            'venta_recibido' => (float) $request->input('recibido', 0),
            'venta_vuelto' => (float) $request->input('vuelto', 0),
        ];
    }

    private function cabecera($v)
    {
        return [
            'id' => (int) $v->nro_fact_ventas,
            'fecha' => $v->venta_fecha,
            'total' => (float) $v->venta_total,
            'descuento' => (float) $v->venta_descuento,
            'condicion' => (string) $v->tipo_factura,
            'condicion_nombre' => (string) $v->tipo_factura === '1' ? 'Contado' : 'Crédito',
            'forma_cobro' => (string) $v->forma_cobro,
            'documento' => $v->documento,
            'cuotas' => (int) $v->cant_cuotas,
            'sucursal_id' => (int) $v->suc_cod,
            'usuario_id' => (int) $v->cod_usuarios,
            'cliente' => $v->cliente_nombre,
            'documento_cliente' => $v->cliente_ci,
        ];
    }
}
