<?php

namespace App\Http\Controllers\Api\V1;

use App\Combo;
use App\Http\Controllers\ComboController;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ComboApiController extends ApiController
{
    public function index(Request $request)
    {
        $user = $this->user();
        $puedeModulo = $user->tienePermiso('combos', 'open');
        $puedeVender = $user->tienePermiso('ventas', 'open');
        if (!$puedeModulo && !$puedeVender) {
            return $this->fail('No tiene permiso para consultar combos.', 403);
        }

        $soloActivos = filter_var($request->input('activos', false), FILTER_VALIDATE_BOOLEAN) || !$puedeModulo;
        $sucursal = (int) $request->input('sucursal', 0);

        $query = Combo::with(['items.articulo', 'precios'])->orderBy('nombre');
        if ($soloActivos) {
            $query->activos();
        }

        return $this->ok([
            'combos' => $query->get()->map(function ($combo) use ($sucursal) {
                return $this->mapCombo($combo, $sucursal);
            })->values(),
        ]);
    }

    public function show($id, Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('combos', 'open') && !$user->tienePermiso('ventas', 'open')) {
            return $this->fail('No tiene permiso para consultar combos.', 403);
        }

        $combo = Combo::with(['items.articulo', 'precios'])->find($id);
        if (!$combo) {
            return $this->fail('Combo no encontrado.', 404);
        }

        return $this->ok([
            'combo' => $this->mapCombo($combo, (int) $request->input('sucursal', 0)),
        ]);
    }

    public function store(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'combos', 'add')) {
            return $deny;
        }

        return $this->guardar($request, null);
    }

    public function update($id, Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'combos', 'edit')) {
            return $deny;
        }

        return $this->guardar($request, $id);
    }

    public function destroy($id)
    {
        if ($deny = $this->exigir($this->user(), 'combos', 'del')) {
            return $deny;
        }

        try {
            return $this->traducir(app(ComboController::class)->destroy($id));
        } catch (ModelNotFoundException $e) {
            return $this->fail('Combo no encontrado.', 404);
        }
    }

    private function guardar(Request $request, $id)
    {
        $inner = Request::create('/combo', $id ? 'PUT' : 'POST', $this->entrada($request));
        if ($id) {
            $route = new \Illuminate\Routing\Route('PUT', '/combo/{id}', []);
            $route->bind($inner);
            $route->setParameter('id', $id);
            $inner->setRouteResolver(function () use ($route) {
                return $route;
            });
        }

        try {
            $result = $id
                ? app(ComboController::class)->update($inner, $id)
                : app(ComboController::class)->store($inner);
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (ModelNotFoundException $e) {
            return $this->fail('Combo no encontrado.', 404);
        } catch (\Throwable $e) {
            Log::error('api combo: ' . $e->getMessage());
            return $this->fail('No se pudo guardar el combo.', 500);
        }

        return $this->traducir($result);
    }

    private function entrada(Request $request)
    {
        $items = [];
        foreach ((array) $request->input('items', []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $items[] = [
                'articulos_cod' => isset($item['articulo_id']) ? $item['articulo_id'] : (isset($item['articulos_cod']) ? $item['articulos_cod'] : 0),
                'cantidad' => isset($item['cantidad']) ? $item['cantidad'] : 0,
                'precio_ref' => isset($item['precio']) ? $item['precio'] : (isset($item['precio_ref']) ? $item['precio_ref'] : 0),
            ];
        }

        $planes = $request->input('planes', []);
        $precios = [];
        if (is_array($planes)) {
            foreach ($planes as $plan) {
                if (!is_array($plan)) {
                    continue;
                }
                $precios[] = [
                    'cant_cuota' => isset($plan['cuotas']) ? $plan['cuotas'] : (isset($plan['cant_cuota']) ? $plan['cant_cuota'] : 0),
                    'precio' => isset($plan['precio']) ? $plan['precio'] : (isset($plan['p']) ? $plan['p'] : 0),
                    'margen' => isset($plan['margen']) ? $plan['margen'] : (isset($plan['m']) ? $plan['m'] : 0),
                    'monto_cuota' => isset($plan['monto_cuota']) ? $plan['monto_cuota'] : (isset($plan['c']) ? $plan['c'] : 0),
                ];
            }
        }

        return [
            'nombre' => $request->input('nombre'),
            'codigo' => $request->input('codigo', ''),
            'precio' => $request->input('precio', 0),
            'precio_credito' => $request->input('precio_credito', 0),
            'activo' => $request->input('activo', 1),
            'observacion' => $request->input('observacion', ''),
            'items' => $items,
            'precios' => $precios,
        ];
    }

    private function mapCombo($combo, $sucursal)
    {
        $items = [];
        $stockOk = true;
        foreach ($combo->items as $item) {
            $art = $item->articulo;
            $disponible = null;
            $idStock = null;
            if ($sucursal > 0) {
                $stock = DB::table('stock')
                    ->where('ARTICULOS_cod', $item->articulos_cod)
                    ->where('suc_cod', $sucursal)
                    ->orderBy('cantidad', 'DESC')
                    ->first();
                $disponible = $stock ? (float) $stock->cantidad : 0;
                $idStock = $stock ? (int) $stock->id_stock : null;
                if ($disponible < (float) $item->cantidad) {
                    $stockOk = false;
                }
            }
            $items[] = [
                'articulo_id' => (int) $item->articulos_cod,
                'nombre' => $art ? $art->producto_nombre : null,
                'cantidad' => (float) $item->cantidad,
                'precio' => (float) $item->precio_ref,
                'id_stock' => $idStock,
                'stock' => $disponible,
            ];
        }

        return [
            'id' => (int) $combo->id,
            'nombre' => $combo->nombre,
            'codigo' => $combo->codigo,
            'precio' => (float) $combo->precio,
            'precio_credito' => (float) ($combo->precio_credito ?: 0),
            'precio_lista' => (float) $combo->precio_lista,
            'activo' => (int) $combo->activo === 1,
            'observacion' => $combo->observacion,
            'stock_ok' => $sucursal > 0 ? $stockOk : null,
            'items' => $items,
            'planes' => $combo->precios->map(function ($p) {
                return [
                    'cuotas' => (int) $p->cant_cuota,
                    'precio' => (float) $p->precio,
                    'margen' => (float) $p->margen,
                    'monto_cuota' => (float) $p->monto_cuota,
                ];
            })->values(),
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
        if (isset($body['combo']) && is_array($body['combo']) && isset($body['combo']['id'])) {
            $body['id'] = (int) $body['combo']['id'];
            unset($body['combo']);
        }
        return response()->json($body, $response->getStatusCode());
    }
}
