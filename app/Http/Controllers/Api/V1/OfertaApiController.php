<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\OfertaController;
use App\Oferta;
use App\Support\CodigoBarra;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class OfertaApiController extends ApiController
{
    public function index(Request $request)
    {
        $user = $this->user();
        $puedeModulo = $user->tienePermiso('ofertas', 'open');
        $puedeVender = $user->tienePermiso('ventas', 'open');
        if (!$puedeModulo && !$puedeVender) {
            return $this->fail('No tiene permiso para consultar ofertas.', 403);
        }

        $soloActivas = filter_var($request->input('activas', false), FILTER_VALIDATE_BOOLEAN) || !$puedeModulo;
        $articulo = (int) $request->input('articulo', 0);

        $query = Oferta::with('articulo')->orderBy('id', 'DESC');
        if ($soloActivas) {
            $query->activas();
        }
        if ($articulo > 0) {
            $query->where('articulos_cod', $articulo);
        }

        return $this->ok([
            'ofertas' => $query->get()->map(function ($oferta) {
                return $this->mapOferta($oferta);
            })->values(),
        ]);
    }

    public function show($id)
    {
        $user = $this->user();
        if (!$user->tienePermiso('ofertas', 'open') && !$user->tienePermiso('ventas', 'open')) {
            return $this->fail('No tiene permiso para consultar ofertas.', 403);
        }

        $oferta = Oferta::with('articulo')->find($id);
        if (!$oferta) {
            return $this->fail('Oferta no encontrada.', 404);
        }

        return $this->ok(['oferta' => $this->mapOferta($oferta)]);
    }

    public function store(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'ofertas', 'add')) {
            return $deny;
        }

        return $this->guardar($request, null);
    }

    public function update($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'ofertas', 'edit')) {
            return $deny;
        }

        return $this->guardar($request, $id);
    }

    public function destroy($id)
    {
        if ($deny = $this->exigir($this->user(), 'ofertas', 'del')) {
            return $deny;
        }

        try {
            return $this->traducir(app(OfertaController::class)->destroy($id));
        } catch (ModelNotFoundException $e) {
            return $this->fail('Oferta no encontrada.', 404);
        }
    }

    private function guardar(Request $request, $id)
    {
        $inner = Request::create('/oferta', $id ? 'PUT' : 'POST', $this->entrada($request, $id));
        if ($id) {
            $route = new \Illuminate\Routing\Route('PUT', '/oferta/{id}', []);
            $route->bind($inner);
            $route->setParameter('id', $id);
            $inner->setRouteResolver(function () use ($route) {
                return $route;
            });
        }

        try {
            $result = $id
                ? app(OfertaController::class)->update($inner, $id)
                : app(OfertaController::class)->store($inner);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (ModelNotFoundException $e) {
            return $this->fail('Oferta no encontrada.', 404);
        } catch (\Throwable $e) {
            Log::error('api oferta: ' . $e->getMessage());
            return $this->fail('No se pudo guardar la oferta.', 500);
        }

        return $this->traducir($result);
    }

    private function entrada(Request $request, $id)
    {
        $articulo = $request->input('articulo_id', $request->input('articulos_cod', 0));

        return [
            'nombre' => $request->input('nombre'),
            'codigo' => $this->codigo($request, $id),
            'articulos_cod' => $articulo,
            'tipo' => $request->input('tipo', 'cantidad'),
            'cantidad_min' => $request->input('cantidad_min'),
            'fecha_desde' => $request->input('desde', $request->input('fecha_desde')),
            'fecha_hasta' => $request->input('hasta', $request->input('fecha_hasta')),
            'descuento_tipo' => $request->input('descuento_tipo', 'porcentaje'),
            'descuento_valor' => $request->input('descuento_valor', 0),
            'activo' => $request->input('activo', 1),
            'observacion' => $request->input('observacion', ''),
        ];
    }

    private function codigo(Request $request, $id)
    {
        $codigo = trim((string) $request->input('codigo', ''));
        if ($codigo !== '') {
            return $codigo;
        }
        if ($id) {
            $actual = Oferta::find($id);
            if ($actual && trim((string) $actual->codigo) !== '') {
                return $actual->codigo;
            }
        }

        $n = ((int) Oferta::max('id')) + 1;
        for ($i = $n; $i < $n + 1000; $i++) {
            $candidato = 'OFR' . str_pad($i, 4, '0', STR_PAD_LEFT);
            if (CodigoBarra::check($candidato)['ok']) {
                return $candidato;
            }
        }

        return 'OFR' . date('His');
    }

    private function mapOferta($oferta)
    {
        $base = $oferta->articulo ? (float) $oferta->articulo->pre_venta1 : 0;
        $cantidad = $oferta->cantidad_min !== null ? (float) $oferta->cantidad_min : 1;

        return [
            'id' => (int) $oferta->id,
            'nombre' => $oferta->nombre,
            'codigo' => $oferta->codigo,
            'articulo_id' => (int) $oferta->articulos_cod,
            'articulo' => $oferta->articulo ? $oferta->articulo->producto_nombre : null,
            'precio_base' => $base,
            'precio_final' => (float) $oferta->precioFinal($base),
            'tipo' => $oferta->tipo,
            'cantidad_min' => $oferta->cantidad_min !== null ? (float) $oferta->cantidad_min : null,
            'desde' => $oferta->fecha_desde,
            'hasta' => $oferta->fecha_hasta,
            'descuento_tipo' => $oferta->descuento_tipo,
            'descuento_valor' => (float) $oferta->descuento_valor,
            'activo' => (int) $oferta->activo === 1,
            'vigente' => (int) $oferta->activo === 1 && $oferta->aplica($cantidad),
            'observacion' => $oferta->observacion,
        ];
    }

    private function traducir($response)
    {
        if (!$response instanceof \Illuminate\Http\JsonResponse) {
            return $this->ok(['resultado' => $response]);
        }
        $body = $response->getData(true);
        if (!isset($body['ok'])) {
            $body['ok'] = $response->getStatusCode() < 400;
        }
        if (isset($body['oferta']) && is_array($body['oferta']) && isset($body['oferta']['id'])) {
            $body['id'] = (int) $body['oferta']['id'];
            unset($body['oferta']);
        }
        return response()->json($body, $response->getStatusCode());
    }
}
