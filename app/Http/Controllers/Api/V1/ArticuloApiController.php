<?php

namespace App\Http\Controllers\Api\V1;

use App\Articulo;
use App\Http\Controllers\ArticuloController;
use App\Services\CloudinaryService;
use App\Support\ArticuloLibre;
use App\Support\CloudinarySettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ArticuloApiController extends ApiController
{
    public function store(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'articulos', 'add')) {
            return $deny;
        }

        $nombre = trim((string) $request->input('nombre', ''));
        if ($nombre === '') {
            return $this->fail('El nombre del artículo es obligatorio.');
        }

        $barra = trim((string) $request->input('codigo_barra', ''));
        if ($barra !== '' && $this->barraOcupada($barra, 0)) {
            return $this->fail('Ese código de barras ya está usado.');
        }

        try {
            $id = app(ArticuloController::class)->store(Request::create('/articulo', 'POST', $this->payload($request, null)));
        } catch (\Throwable $e) {
            Log::error('api articulo store: ' . $e->getMessage());
            return $this->fail('No se pudo crear el artículo.', 500);
        }

        if ($id instanceof \Illuminate\Http\JsonResponse) {
            return $id;
        }

        return $this->ok([
            'message' => 'Artículo creado.',
            'id' => (int) $id,
        ], 201);
    }

    public function update($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'articulos', 'edit')) {
            return $deny;
        }

        $articulo = Articulo::where('articulos_cod', $id)->first();
        if (!$articulo) {
            return $this->fail('Artículo no encontrado.', 404);
        }

        $barra = $request->exists('codigo_barra')
            ? trim((string) $request->input('codigo_barra'))
            : (string) $articulo->producto_c_barra;
        if ($barra !== '' && $this->barraOcupada($barra, $id)) {
            return $this->fail('Ese código de barras ya está usado.');
        }

        try {
            $result = app(ArticuloController::class)->update(
                Request::create('/articulo/' . $id, 'PUT', $this->payload($request, $articulo)),
                $id
            );
        } catch (\Throwable $e) {
            Log::error('api articulo update: ' . $e->getMessage());
            return $this->fail('No se pudo actualizar el artículo.', 500);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        return $this->ok([
            'message' => 'Artículo actualizado.',
            'id' => (int) $id,
        ]);
    }

    public function destroy($id)
    {
        if ($deny = $this->exigir($this->user(), 'articulos', 'del')) {
            return $deny;
        }

        $articulo = Articulo::where('articulos_cod', $id)->first();
        if (!$articulo) {
            return $this->fail('Artículo no encontrado.', 404);
        }
        if ($articulo->producto_c_barra === ArticuloLibre::CODIGO_BARRA) {
            return $this->fail('El ítem libre no se puede eliminar.', 422);
        }

        DB::beginTransaction();
        try {
            DB::delete('delete from stock where articulos_cod = ?', [$id]);
            DB::delete('delete from precios where articulos_cod = ?', [$id]);
            Articulo::where('articulos_cod', $id)->delete();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('api articulo destroy: ' . $e->getMessage());
            return $this->fail('No se pudo eliminar el artículo. Puede tener ventas u otros movimientos.', 409);
        }

        return $this->ok(['message' => 'Artículo eliminado.', 'id' => (int) $id]);
    }

    public function activo($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'articulos', 'edit')) {
            return $deny;
        }

        $result = app(ArticuloController::class)->toggleActivo($request, $id);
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

        return $this->ok(['id' => (int) $id]);
    }

    public function stock($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'articulos', 'edit')) {
            return $deny;
        }

        $filas = $request->input('stock', []);
        if (!is_array($filas) || count($filas) === 0) {
            return $this->fail('Indicá al menos una fila de stock.');
        }

        $inner = Request::create('/articulo/' . $id . '/stock', 'POST', [
            'stock' => $this->filasStock($filas),
        ]);

        try {
            $result = app(ArticuloController::class)->actualizarStock($inner, $id);
        } catch (ValidationException $e) {
            return $this->fail($e->validator->errors()->first(), 422);
        } catch (\Throwable $e) {
            Log::error('api articulo stock: ' . $e->getMessage());
            return $this->fail('No se pudo guardar el stock.', 500);
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) {
            $body = $result->getData(true);
            if (!isset($body['ok'])) {
                $body['ok'] = $result->getStatusCode() < 400;
            }
            return response()->json($body, $result->getStatusCode());
        }

        return $this->ok(['id' => (int) $id]);
    }

    public function foto($id, Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('articulos', 'edit') && !$user->tienePermiso('articulos', 'add')) {
            return $this->fail('No tiene permiso para subir fotos de artículos.', 403);
        }

        $articulo = Articulo::where('articulos_cod', $id)->first();
        if (!$articulo) {
            return $this->fail('Artículo no encontrado.', 404);
        }

        // 1. Soportar envío en Base64 JSON (foto_base64) para evitar fallos de FormData nativo en Android
        $base64 = trim((string) $request->input('foto_base64', ''));
        if ($base64 !== '') {
            if (preg_match('/^data:image\/(\w+);base64,/', $base64, $matches)) {
                $ext = strtolower($matches[1]);
                if ($ext === 'jpeg') {
                    $ext = 'jpg';
                }
                $base64 = substr($base64, strpos($base64, ',') + 1);
            } else {
                $ext = 'jpg';
            }

            $binary = base64_decode(str_replace(' ', '+', $base64), true);
            if ($binary === false || strlen($binary) < 50) {
                return $this->fail('La imagen enviada no es válida.', 422);
            }

            $filename = 'articulo_' . $id . '_' . time() . '_' . mt_rand(1000, 9999) . '.' . $ext;
            $pathUrl = null;

            if (CloudinarySettings::isEnabled()) {
                try {
                    $cloudRes = CloudinaryService::upload($binary, [
                        'folder' => CloudinarySettings::getFolder(),
                    ]);
                    if (!empty($cloudRes['success']) && !empty($cloudRes['url'])) {
                        $filename = $cloudRes['url'];
                        $pathUrl = $cloudRes['url'];
                    }
                } catch (\Throwable $e) {
                    Log::warning('Fallo Cloudinary en api articulo foto base64: ' . $e->getMessage());
                }
            }

            if ($pathUrl === null) {
                Storage::disk('public')->put('articulos/' . $filename, $binary);
                $pathUrl = asset('storage/articulos/' . $filename);
            }

            Articulo::where('articulos_cod', $id)->update([
                'foto' => $filename,
            ]);

            return $this->ok([
                'message' => 'Foto de artículo actualizada.',
                'id' => (int) $id,
                'foto' => $pathUrl,
                'filename' => $filename,
            ]);
        }

        // 2. Soportar envío multipart/form-data tradicional (foto o imagen)
        if ($request->hasFile('foto') && !$request->hasFile('imagen')) {
            $request->files->set('imagen', $request->file('foto'));
        }

        try {
            $res = app(ArticuloController::class)->subirImagen($request);
        } catch (ValidationException $e) {
            return $this->fail($e->validator->errors()->first(), 422);
        } catch (\Throwable $e) {
            Log::error('api articulo foto: ' . $e->getMessage());
            return $this->fail('No se pudo subir la imagen del artículo.', 500);
        }

        if ($res instanceof \Illuminate\Http\JsonResponse) {
            $body = $res->getData(true);
            if (empty($body['success'])) {
                return $this->fail(isset($body['message']) ? $body['message'] : 'Error al subir imagen.', $res->getStatusCode());
            }
            $filename = isset($body['filename']) ? $body['filename'] : (isset($body['path']) ? $body['path'] : '');
            $pathUrl = isset($body['path']) ? $body['path'] : $filename;

            Articulo::where('articulos_cod', $id)->update([
                'foto' => $filename,
            ]);

            return $this->ok([
                'message' => 'Foto de artículo actualizada.',
                'id' => (int) $id,
                'foto' => $pathUrl,
                'filename' => $filename,
            ]);
        }

        return $this->fail('Respuesta inesperada al subir imagen.');
    }

    private function payload(Request $request, $actual)
    {
        $valor = function ($clave, $actualValor, $defecto) use ($request, $actual) {
            if ($request->exists($clave)) {
                return $request->input($clave);
            }
            if ($actual !== null) {
                return $actualValor;
            }
            return $defecto;
        };

        $barra = $valor('codigo_barra', $actual ? $actual->producto_c_barra : null, null);
        $barra = trim((string) $barra);
        if ($barra === '') {
            $barra = null;
        }

        $planes = $this->planes($request, $actual ? $this->idDe($actual) : 0);

        $data = [
            'articulo' => [
                'descripcion' => $valor('nombre', $actual ? $actual->producto_nombre : '', ''),
                'c_barra' => $barra,
                'costo' => $valor('costo', $actual ? $actual->producto_costo_compra : 0, 0),
                'p1' => $this->precioContado($request, 1, $actual, 'pre_venta1', 'precio'),
                'p2' => $this->precioContado($request, 2, $actual, 'pre_venta2', 'p2'),
                'p3' => $this->precioContado($request, 3, $actual, 'pre_venta3', 'p3'),
                'p4' => $this->precioContado($request, 4, $actual, 'pre_venta4', 'p4'),
                'p5' => $this->precioContado($request, 5, $actual, 'pre_venta5', 'p5'),
                'm1' => $valor('m1', $actual ? $actual->pre_margen1 : 0, 0),
                'm2' => $valor('m2', $actual ? $actual->pre_margen2 : 0, 0),
                'm3' => $valor('m3', $actual ? $actual->pre_margen3 : 0, 0),
                'm4' => $valor('m4', $actual ? $actual->pre_margen4 : 0, 0),
                'm5' => $valor('m5', $actual ? $actual->pre_margen5 : 0, 0),
                'seccion' => $valor('seccion_id', $actual ? $actual->present_cod : 1, 1),
                'unidad' => $valor('unidad_id', $actual ? $actual->uni_codigo : 1, 1),
                'factor' => $valor('factor', $actual ? $actual->producto_factor : 1, 1),
                'ubicacion' => $valor('ubicacion', $actual ? $actual->producto_ubicacion : '', ''),
                'indicaciones' => $valor('indicaciones', $actual ? $actual->producto_indicaciones : '', ''),
                'modouso' => $valor('modo_uso', $actual ? $actual->producto_dosis : '', ''),
                'activo' => $request->exists('activo')
                    ? ((int) $request->input('activo') === 1 ? 1 : 0)
                    : ($actual ? (int) $actual->activo : 1),
                'existePrecios' => $planes['existe'],
            ],
            'precios' => $planes['filas'],
        ];

        if ($request->exists('foto')) {
            $data['imagen'] = (string) $request->input('foto');
        }

        if ($request->exists('stock')) {
            $data['stock'] = $this->filasStock($request->input('stock', []));
        }

        return $data;
    }

    private function precioContado(Request $request, $n, $actual, $campo, $claveSuelta)
    {
        $bloque = $request->input('precios');
        $clave = 'p' . $n;
        if (is_array($bloque) && !isset($bloque[0]) && array_key_exists($clave, $bloque)) {
            return $bloque[$clave];
        }
        if ($request->exists($claveSuelta)) {
            return $request->input($claveSuelta);
        }
        if ($actual) {
            return $actual->{$campo};
        }
        return 0;
    }

    private function planes(Request $request, $articuloId)
    {
        $filas = [];
        for ($i = 0; $i < 17; $i++) {
            $filas[] = ['p' => 0, 'm' => 0, 'c' => 0];
        }

        $existe = false;
        if ($articuloId > 0) {
            $guardados = DB::select(
                'SELECT id_precio, cant_cuota, precio, margen, monto_cuota FROM precios WHERE articulos_cod = ?',
                [$articuloId]
            );
            foreach ($guardados as $row) {
                $n = (int) $row->cant_cuota;
                if ($n < 2 || $n > 18) {
                    $n = (int) $row->id_precio;
                }
                if ($n < 2 || $n > 18) {
                    continue;
                }
                $filas[$n - 2] = [
                    'p' => $row->precio,
                    'm' => $row->margen,
                    'c' => $row->monto_cuota,
                ];
                $existe = true;
            }
        }

        $enviados = $request->input('planes', null);
        if (is_array($enviados)) {
            foreach ($enviados as $plan) {
                if (!is_array($plan)) {
                    continue;
                }
                $n = (int) (isset($plan['cuotas']) ? $plan['cuotas'] : 0);
                if ($n < 2 || $n > 18) {
                    continue;
                }
                $filas[$n - 2] = [
                    'p' => isset($plan['precio']) ? $plan['precio'] : 0,
                    'm' => isset($plan['margen']) ? $plan['margen'] : 0,
                    'c' => isset($plan['monto_cuota']) ? $plan['monto_cuota'] : 0,
                ];
            }
        }

        return ['existe' => $existe, 'filas' => $filas];
    }

    private function filasStock($filas)
    {
        $out = [];
        if (!is_array($filas)) {
            return $out;
        }
        foreach ($filas as $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $lote = isset($fila['lote']) ? (string) $fila['lote'] : 'S/N';
            $out[] = [
                'id' => isset($fila['id_stock']) ? $fila['id_stock'] : (isset($fila['id']) ? $fila['id'] : 0),
                'sucursal' => isset($fila['sucursal']) ? $fila['sucursal'] : 1,
                'cantidad' => isset($fila['cantidad']) ? $fila['cantidad'] : 0,
                'vencimiento' => isset($fila['vencimiento']) ? $fila['vencimiento'] : 'Sin vencimiento',
                'loteold' => $lote,
                'lotenew' => $lote,
            ];
        }
        return $out;
    }

    private function barraOcupada($barra, $exceptoId)
    {
        $query = Articulo::where('producto_c_barra', $barra);
        if ((int) $exceptoId > 0) {
            $query->where('articulos_cod', '!=', $exceptoId);
        }
        return $query->exists();
    }

    private function idDe($articulo)
    {
        $attrs = $articulo->getAttributes();
        if (isset($attrs['ARTICULOS_cod'])) {
            return (int) $attrs['ARTICULOS_cod'];
        }
        if (isset($attrs['articulos_cod'])) {
            return (int) $attrs['articulos_cod'];
        }
        return 0;
    }
}
