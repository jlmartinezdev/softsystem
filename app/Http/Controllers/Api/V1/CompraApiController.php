<?php

namespace App\Http\Controllers\Api\V1;

use App\Apertura;
use App\Articulo;
use App\Compra;
use App\Http\Controllers\FinanzasController;
use App\MovimientoCaja;
use App\Stock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CompraApiController extends ApiController
{
    public function index(Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('compra', 'open') && !$user->tienePermiso('inf_compra', 'open') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para consultar compras.', 403);
        }

        $desde = $request->input('desde', date('Y-m-01'));
        $hasta = $request->input('hasta', date('Y-m-d'));
        $sucursal = (int) $request->input('sucursal', 0);
        $proveedor = (int) $request->input('proveedor_id', 0);
        $limit = max(1, min(100, (int) $request->input('limit', 50)));

        $query = DB::table('compra as c')
            ->leftJoin('proveedor as p', 'c.PROVEEDOR_cod', '=', 'p.PROVEEDOR_cod')
            ->leftJoin('sucursales as s', 'c.suc_cod', '=', 's.suc_cod')
            ->select(
                'c.compra_cod',
                'c.PROVEEDOR_cod',
                'c.suc_cod',
                'c.compra_fecha',
                'c.compra_factura',
                'c.compra_tipo_factura',
                'c.compra_descuento',
                'c.estado',
                'p.proveedor_nombre',
                'p.proveedor_ruc',
                's.suc_desc',
                DB::raw('(SELECT COALESCE(SUM(dc.compra_precio * dc.compra_cantidad), 0) FROM detalle_compra dc WHERE dc.compra_cod = c.compra_cod) as subtotal')
            );

        if ($desde && $hasta) {
            $query->whereBetween(DB::raw('DATE(c.compra_fecha)'), [$desde, $hasta]);
        }
        if ($sucursal > 0) {
            $query->where('c.suc_cod', $sucursal);
        }
        if ($proveedor > 0) {
            $query->where('c.PROVEEDOR_cod', $proveedor);
        }

        $rows = $query->orderBy('c.compra_cod', 'DESC')->limit($limit)->get();

        return $this->ok([
            'compras' => $rows->map(function ($r) {
                $subtotal = (float) $r->subtotal;
                $descuento = (float) ($r->compra_descuento ?: 0);
                return [
                    'id' => (int) $r->compra_cod,
                    'proveedor_id' => (int) $r->PROVEEDOR_cod,
                    'proveedor' => $r->proveedor_nombre ?: 'Proveedor',
                    'proveedor_ruc' => $r->proveedor_ruc,
                    'sucursal_id' => (int) $r->suc_cod,
                    'sucursal' => $r->suc_desc,
                    'fecha' => $r->compra_fecha,
                    'factura' => $r->compra_factura,
                    'condicion' => (string) $r->compra_tipo_factura === '2' ? 'CREDITO' : 'CONTADO',
                    'tipo_factura' => (int) $r->compra_tipo_factura,
                    'subtotal' => $subtotal,
                    'descuento' => $descuento,
                    'total' => max(0, $subtotal - $descuento),
                ];
            })->values(),
        ]);
    }

    public function show($id)
    {
        $user = $this->user();
        if (!$user->tienePermiso('compra', 'open') && !$user->tienePermiso('inf_compra', 'open') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para consultar compras.', 403);
        }

        $c = DB::table('compra as c')
            ->leftJoin('proveedor as p', 'c.PROVEEDOR_cod', '=', 'p.PROVEEDOR_cod')
            ->leftJoin('sucursales as s', 'c.suc_cod', '=', 's.suc_cod')
            ->select('c.*', 'p.proveedor_nombre', 'p.proveedor_ruc', 's.suc_desc')
            ->where('c.compra_cod', $id)
            ->first();

        if (!$c) {
            return $this->fail('Compra no encontrada.', 404);
        }

        $detalles = DB::table('detalle_compra as dc')
            ->leftJoin('articulos as a', 'dc.ARTICULOS_cod', '=', 'a.ARTICULOS_cod')
            ->select('dc.*', 'a.producto_nombre', 'a.producto_c_barra')
            ->where('dc.compra_cod', $id)
            ->get();

        $subtotal = 0;
        $items = $detalles->map(function ($d) use (&$subtotal) {
            $sub = (float) $d->compra_precio * (float) $d->compra_cantidad;
            $subtotal += $sub;
            return [
                'articulo_id' => (int) $d->ARTICULOS_cod,
                'nombre' => $d->producto_nombre ?: ('Artículo #' . $d->ARTICULOS_cod),
                'codigo_barra' => $d->producto_c_barra,
                'cantidad' => (float) $d->compra_cantidad,
                'costo' => (float) $d->compra_precio,
                'subtotal' => $sub,
            ];
        })->values();

        $descuento = (float) ($c->compra_descuento ?: 0);

        return $this->ok([
            'compra' => [
                'id' => (int) $c->compra_cod,
                'proveedor_id' => (int) $c->PROVEEDOR_cod,
                'proveedor' => $c->proveedor_nombre,
                'proveedor_ruc' => $c->proveedor_ruc,
                'sucursal_id' => (int) $c->suc_cod,
                'sucursal' => $c->suc_desc,
                'fecha' => $c->compra_fecha,
                'factura' => $c->compra_factura,
                'condicion' => (string) $c->compra_tipo_factura === '2' ? 'CREDITO' : 'CONTADO',
                'tipo_factura' => (int) $c->compra_tipo_factura,
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'total' => max(0, $subtotal - $descuento),
                'items' => $items,
            ],
        ]);
    }

    public function store(Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('compra', 'add') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para registrar compras.', 403);
        }

        $proveedorId = (int) $request->input('proveedor_id', 0);
        $sucursalId = (int) $request->input('sucursal', 1);
        $condicion = (int) $request->input('tipo_factura', 1); // 1 = Contado, 2 = Crédito
        $factura = trim((string) $request->input('factura', '001-001-0000001'));
        $descuento = max(0, (float) $request->input('descuento', 0));
        $descontarCaja = (bool) $request->input('descontar_caja', $condicion === 1);
        $fechaVenc = $request->input('fecha_vencimiento', date('Y-m-d', strtotime('+30 days')));
        $items = $request->input('items', []);

        if ($proveedorId <= 0) {
            return $this->fail('Seleccioná un proveedor.');
        }
        if (!is_array($items) || count($items) === 0) {
            return $this->fail('Agregá al menos un artículo a la compra.');
        }

        $subtotal = 0;
        foreach ($items as $item) {
            $cant = (float) ($item['cantidad'] ?? 0);
            $costo = (float) ($item['costo'] ?? 0);
            if ($cant <= 0 || $costo < 0) {
                return $this->fail('Las cantidades deben ser mayores a 0.');
            }
            $subtotal += $cant * $costo;
        }
        $totalCompra = max(0, $subtotal - $descuento);

        $apertura = null;
        if ($condicion === 1 && $descontarCaja && $totalCompra > 0) {
            $nroOpReq = (int) $request->input('nro_operacion', 0);
            if ($nroOpReq > 0) {
                $apertura = Apertura::where('nro_operacion', $nroOpReq)->where('apert_estado', '1')->first();
            } else {
                $apertura = Apertura::where('suc_cod', $sucursalId)->where('apert_estado', '1')->orderBy('nro_operacion', 'DESC')->first();
            }

            if (!$apertura) {
                return $this->fail(
                    'No hay una caja abierta en esta sucursal para descontar la compra al contado. Abrí la caja o desmarcá "Descontar de caja".',
                    409
                );
            }

            $entradas = (float) MovimientoCaja::where('nro_operacion', $apertura->nro_operacion)->where('mov_tipo', 'Entrada')->sum('mov_monto');
            $salidas = (float) MovimientoCaja::where('nro_operacion', $apertura->nro_operacion)->where('mov_tipo', 'Salida')->sum('mov_monto');
            $saldoCaja = $entradas - $salidas;
            if ($totalCompra > $saldoCaja) {
                return $this->fail(
                    'El total de la compra supera el efectivo disponible en caja (Gs. ' . number_format($saldoCaja, 0, ',', '.') . ').',
                    422
                );
            }
        }

        DB::beginTransaction();
        try {
            $compra = new Compra();
            $compra->PROVEEDOR_cod = $proveedorId;
            $compra->cod_usuarios = $user->cod_usuarios;
            $compra->ord_comp_nro = '0';
            $compra->suc_cod = $sucursalId;
            $compra->compra_fecha = date('Y-m-d H:i');
            $compra->compra_tipo_factura = (string) $condicion;
            $compra->compra_cant_cuotas = $condicion === 2 ? 1 : 0;
            $compra->compra_intervalo_venc = $condicion === 2 ? $fechaVenc : '2030-01-01';
            $compra->compra_factura = $factura !== '' ? $factura : '001-001-0000001';
            $compra->estado = '1';
            $compra->compra_formacobro = 1;
            $compra->compra_descuento = $descuento;
            $compra->save();

            foreach ($items as $item) {
                $artId = (int) ($item['articulo_id'] ?? 0);
                $factorCompra = max(1, (float) ($item['factor_compra'] ?? 1));
                $cantInput = (float) ($item['cantidad'] ?? 0);
                $costoInput = (float) ($item['costo'] ?? 0);
                $cant = $cantInput * $factorCompra;
                $costo = $factorCompra > 1 ? round($costoInput / $factorCompra) : $costoInput;
                $nuevoP1 = isset($item['p1']) && (float) $item['p1'] > 0 ? (float) $item['p1'] : null;
                $nuevoP2 = isset($item['p2']) && (float) $item['p2'] > 0 ? (float) $item['p2'] : null;

                DB::insert(
                    'INSERT INTO detalle_compra (ARTICULOS_cod, compra_cod, compra_precio, compra_cantidad, exentas, grabadas5, grabadas10) VALUES (?, ?, ?, ?, 0, 0, 0)',
                    [$artId, $compra->compra_cod, $costo, $cant]
                );

                // Sumar al stock de la sucursal (o crear registro de stock si no existe en esa sucursal)
                $stockRow = Stock::where('ARTICULOS_cod', $artId)
                    ->where('suc_cod', $sucursalId)
                    ->orderBy('id_stock', 'ASC')
                    ->first();

                if ($stockRow) {
                    DB::update(
                        'UPDATE stock SET cantidad = (cantidad + ?) WHERE id_stock = ?',
                        [$cant, $stockRow->id_stock]
                    );
                } else {
                    $maxId = (int) DB::table('stock')->max('id_stock');
                    DB::table('stock')->insert([
                        'id_stock' => $maxId + 1,
                        'ARTICULOS_cod' => $artId,
                        'suc_cod' => $sucursalId,
                        'cantidad' => $cant,
                        'stock_fecha_venc' => 'Sin vencimiento',
                        'lote_nro' => 'S/N',
                    ]);
                }

                // Actualizar costo de compra (y precio P1 / P2 si lo indicó)
                $art = Articulo::where('ARTICULOS_cod', $artId)->first();
                if ($art) {
                    $updateFields = ['producto_costo_compra' => $costo];
                    if ($nuevoP1 !== null) {
                        $updateFields['pre_venta1'] = $nuevoP1;
                    }
                    if ($nuevoP2 !== null) {
                        $updateFields['pre_venta2'] = $nuevoP2;
                    }
                    if ($factorCompra > 1 && ((int) $art->producto_factor <= 1)) {
                        $updateFields['producto_factor'] = (int) $factorCompra;
                    }
                    DB::table('articulos')->where('ARTICULOS_cod', $artId)->update($updateFields);
                }
            }

            if ($apertura && $condicion === 1 && $descontarCaja && $totalCompra > 0) {
                $mov = new MovimientoCaja();
                $mov->nro_operacion = $apertura->nro_operacion;
                $mov->mov_fecha = date('Y-m-d H:i');
                $mov->mov_concepto = 'Compra Nº: ' . $compra->compra_cod . ' (Fact. ' . $compra->compra_factura . ')';
                $mov->mov_tipo = 'Salida';
                $mov->mov_monto = $totalCompra;
                $mov->nro_fact_ventas = (string) $compra->compra_cod;
                $mov->suc_cod = $sucursalId;
                $mov->save();
            }

            if ($condicion === 2) {
                FinanzasApiController::ensureTablesExist();
                FinanzasApiController::sincronizarComprasCredito();
            }

            DB::commit();

            return $this->ok([
                'message' => 'Compra registrada y stock actualizado correctamente.',
                'id' => (int) $compra->compra_cod,
                'total' => $totalCompra,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('api compra store: ' . $e->getMessage());
            return $this->fail('No se pudo registrar la compra: ' . $e->getMessage(), 500);
        }
    }

    public function anular($id, Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('anular_compra', 'del') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para anular compras.', 403);
        }

        $compra = Compra::find($id);
        if (!$compra) {
            return $this->fail('La compra no existe o ya fue anulada.', 404);
        }

        DB::beginTransaction();
        try {
            $detalles = DB::table('detalle_compra')->where('compra_cod', $id)->get();
            foreach ($detalles as $d) {
                $stockItem = Stock::where('ARTICULOS_cod', $d->ARTICULOS_cod)
                    ->where('suc_cod', $compra->suc_cod)
                    ->first();
                if ($stockItem) {
                    $stockItem->decrement('cantidad', $d->compra_cantidad);
                }
            }

            if ((string) $compra->compra_tipo_factura === '1') {
                $totalCompra = $detalles->sum(function ($d) {
                    return (float) $d->compra_precio * (float) $d->compra_cantidad;
                }) - (float) ($compra->compra_descuento ?: 0);

                $apertura = Apertura::where('suc_cod', $compra->suc_cod)
                    ->where('apert_estado', '1')
                    ->orderBy('nro_operacion', 'DESC')
                    ->first();

                if ($apertura && $totalCompra > 0) {
                    $mov = new MovimientoCaja();
                    $mov->nro_operacion = $apertura->nro_operacion;
                    $mov->mov_fecha = date('Y-m-d H:i');
                    $mov->mov_concepto = 'Anulación Compra Nº: ' . $compra->compra_cod;
                    $mov->mov_tipo = 'Entrada';
                    $mov->mov_monto = $totalCompra;
                    $mov->nro_fact_ventas = '-';
                    $mov->suc_cod = $compra->suc_cod;
                    $mov->save();
                }
            }

            DB::table('ctas_pagar')->where('compra_cod', $id)->update(['estado' => 'ANULADO']);
            DB::table('detalle_compra')->where('compra_cod', $id)->delete();
            DB::table('compra')->where('compra_cod', $id)->delete();

            DB::commit();

            return $this->ok([
                'message' => 'Compra anulada y stock revertido correctamente.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->fail('Error al anular compra: ' . $e->getMessage(), 500);
        }
    }
}
