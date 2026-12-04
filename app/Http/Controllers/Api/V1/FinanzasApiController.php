<?php

namespace App\Http\Controllers\Api\V1;

use App\Apertura;
use App\CtaPagar;
use App\CtaPagarPago;
use App\GastoCategoria;
use App\GastoOperativo;
use App\MovimientoCaja;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FinanzasApiController extends ApiController
{
    public function __construct()
    {
        self::ensureTablesExist();
    }

    public static function ensureTablesExist()
    {
        try {
            if (!Schema::hasTable('gasto_categorias')) {
                Schema::create('gasto_categorias', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->string('nombre', 100);
                    $table->string('tipo', 30)->default('FIJO');
                    $table->string('icono', 60)->default('fas fa-receipt');
                    $table->string('color', 25)->default('#0a4d36');
                    $table->boolean('activo')->default(true);
                    $table->timestamps();
                });

                $now = now();
                $cats = [
                    ['nombre' => 'Alquiler del Local', 'tipo' => 'FIJO', 'color' => '#0a4d36'],
                    ['nombre' => 'ANDE / Energía Eléctrica', 'tipo' => 'FIJO', 'color' => '#d97706'],
                    ['nombre' => 'Agua / ESSAP', 'tipo' => 'FIJO', 'color' => '#0284c7'],
                    ['nombre' => 'Internet y Telefonía', 'tipo' => 'FIJO', 'color' => '#4f46e5'],
                    ['nombre' => 'Salarios y Personal', 'tipo' => 'PERSONAL', 'color' => '#059669'],
                    ['nombre' => 'Fletes, Encomiendas y Delivery', 'tipo' => 'VARIABLE', 'color' => '#0891b2'],
                    ['nombre' => 'Insumos y Gastos Varios', 'tipo' => 'VARIABLE', 'color' => '#64748b'],
                ];
                foreach ($cats as $c) {
                    DB::table('gasto_categorias')->insert([
                        'nombre' => $c['nombre'],
                        'tipo' => $c['tipo'],
                        'icono' => 'fas fa-receipt',
                        'color' => $c['color'],
                        'activo' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            if (!Schema::hasTable('gastos_operativos')) {
                Schema::create('gastos_operativos', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->string('codigo_gasto', 30)->unique();
                    $table->unsignedBigInteger('categoria_id')->index();
                    $table->integer('suc_cod')->default(1)->index();
                    $table->integer('PROVEEDOR_cod')->nullable()->index();
                    $table->dateTime('fecha_gasto')->index();
                    $table->string('nro_comprobante', 60)->nullable();
                    $table->string('concepto', 255);
                    $table->decimal('monto', 14, 2)->default(0);
                    $table->integer('iva_incluido')->default(10);
                    $table->integer('forma_pago')->default(1);
                    $table->boolean('registrar_caja')->default(false);
                    $table->integer('nro_operacion_caja')->nullable();
                    $table->string('estado', 20)->default('ACTIVO')->index();
                    $table->text('observaciones')->nullable();
                    $table->integer('cod_usuarios')->nullable();
                    $table->timestamps();
                });
            }

            if (!Schema::hasTable('ctas_pagar')) {
                Schema::create('ctas_pagar', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->string('codigo_cta', 30)->unique();
                    $table->integer('compra_cod')->nullable()->index();
                    $table->integer('PROVEEDOR_cod')->index();
                    $table->integer('suc_cod')->default(1)->index();
                    $table->string('nro_factura_proveedor', 60)->nullable();
                    $table->string('concepto', 255);
                    $table->date('fecha_emision');
                    $table->date('fecha_vencimiento')->index();
                    $table->integer('nro_cuota')->default(1);
                    $table->integer('total_cuotas')->default(1);
                    $table->decimal('monto_original', 14, 2)->default(0);
                    $table->decimal('monto_pagado', 14, 2)->default(0);
                    $table->decimal('monto_saldo', 14, 2)->default(0);
                    $table->string('estado', 20)->default('PENDIENTE')->index();
                    $table->text('observaciones')->nullable();
                    $table->integer('cod_usuarios')->nullable();
                    $table->timestamps();
                });
            }

            if (!Schema::hasTable('ctas_pagar_pagos')) {
                Schema::create('ctas_pagar_pagos', function (Blueprint $table) {
                    $table->bigIncrements('id');
                    $table->unsignedBigInteger('cta_pagar_id')->index();
                    $table->integer('PROVEEDOR_cod')->index();
                    $table->integer('suc_cod')->default(1);
                    $table->dateTime('fecha_pago');
                    $table->decimal('monto', 14, 2)->default(0);
                    $table->integer('forma_pago')->default(1);
                    $table->string('nro_recibo_comprobante', 60)->nullable();
                    $table->boolean('registrar_caja')->default(false);
                    $table->integer('nro_operacion_caja')->nullable();
                    $table->string('observacion', 255)->nullable();
                    $table->integer('cod_usuarios')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    public static function sincronizarComprasCredito()
    {
        try {
            $comprasCredito = DB::table('compra as c')
                ->where('c.compra_tipo_factura', '2')
                ->where('c.estado', '!=', '0')
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))
                        ->from('ctas_pagar as cp')
                        ->whereRaw('cp.compra_cod = c.compra_cod');
                })
                ->get();

            foreach ($comprasCredito as $c) {
                $subtotal = (float) DB::table('detalle_compra')
                    ->where('compra_cod', $c->compra_cod)
                    ->sum(DB::raw('compra_precio * compra_cantidad'));

                $total = max(0, $subtotal - (float) ($c->compra_descuento ?? 0));
                if ($total <= 0) {
                    continue;
                }

                $fechaEmision = !empty($c->compra_fecha) ? substr($c->compra_fecha, 0, 10) : date('Y-m-d');
                $venc = (!empty($c->compra_intervalo_venc) && $c->compra_intervalo_venc !== '2030-01-01')
                    ? $c->compra_intervalo_venc
                    : date('Y-m-d', strtotime('+30 days', strtotime($fechaEmision)));

                $nextId = (int) (CtaPagar::max('id') ?: 0) + 1;
                $codCta = 'CP-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);
                while (CtaPagar::where('codigo_cta', $codCta)->exists()) {
                    $nextId++;
                    $codCta = 'CP-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);
                }

                CtaPagar::create([
                    'codigo_cta' => $codCta,
                    'compra_cod' => $c->compra_cod,
                    'PROVEEDOR_cod' => $c->PROVEEDOR_cod,
                    'suc_cod' => $c->suc_cod ?: 1,
                    'nro_factura_proveedor' => $c->compra_factura ?: ('Compra #' . $c->compra_cod),
                    'concepto' => 'Compra a Crédito #' . $c->compra_cod . ' (Fact. ' . ($c->compra_factura ?: 'S/N') . ')',
                    'fecha_emision' => $fechaEmision,
                    'fecha_vencimiento' => $venc,
                    'nro_cuota' => 1,
                    'total_cuotas' => 1,
                    'monto_original' => $total,
                    'monto_pagado' => 0,
                    'monto_saldo' => $total,
                    'estado' => 'PENDIENTE',
                    'cod_usuarios' => $c->cod_usuarios ?? null,
                ]);
            }
        } catch (\Throwable $e) {
            // ignore
        }
    }

    public function categorias()
    {
        $cats = GastoCategoria::where('activo', 1)->orderBy('nombre', 'ASC')->get();
        return $this->ok([
            'categorias' => $cats->map(function ($c) {
                return [
                    'id' => (int) $c->id,
                    'nombre' => $c->nombre,
                    'tipo' => $c->tipo,
                    'color' => $c->color,
                ];
            })->values(),
        ]);
    }

    public function storeCategoria(Request $request)
    {
        $nombre = trim((string) $request->input('nombre', ''));
        if ($nombre === '') {
            return $this->fail('El nombre de la categoría es obligatorio.');
        }

        $cat = GastoCategoria::create([
            'nombre' => $nombre,
            'tipo' => $request->input('tipo', 'VARIABLE'),
            'icono' => 'fas fa-receipt',
            'color' => '#0a4d36',
            'activo' => true,
        ]);

        return $this->ok([
            'message' => 'Categoría creada.',
            'categoria' => [
                'id' => (int) $cat->id,
                'nombre' => $cat->nombre,
                'tipo' => $cat->tipo,
                'color' => $cat->color,
            ],
        ], 201);
    }

    public function gastos(Request $request)
    {
        $desde = $request->input('desde', date('Y-m-01'));
        $hasta = $request->input('hasta', date('Y-m-d'));
        $sucursal = (int) $request->input('sucursal', 0);
        $categoriaId = (int) $request->input('categoria_id', 0);

        $query = GastoOperativo::with(['categoria', 'proveedor', 'sucursal'])
            ->where('estado', 'ACTIVO');

        if ($desde && $hasta) {
            $query->whereBetween(DB::raw('DATE(fecha_gasto)'), [$desde, $hasta]);
        }
        if ($sucursal > 0) {
            $query->where('suc_cod', $sucursal);
        }
        if ($categoriaId > 0) {
            $query->where('categoria_id', $categoriaId);
        }

        $rows = $query->orderBy('fecha_gasto', 'DESC')->orderBy('id', 'DESC')->limit(100)->get();

        return $this->ok([
            'total' => (float) $rows->sum('monto'),
            'gastos' => $rows->map(function ($g) {
                return [
                    'id' => (int) $g->id,
                    'codigo' => $g->codigo_gasto,
                    'categoria_id' => (int) $g->categoria_id,
                    'categoria' => $g->categoria ? $g->categoria->nombre : 'General',
                    'categoria_tipo' => $g->categoria ? $g->categoria->tipo : 'VARIABLE',
                    'sucursal_id' => (int) $g->suc_cod,
                    'sucursal' => $g->sucursal ? $g->sucursal->suc_desc : null,
                    'proveedor_id' => $g->PROVEEDOR_cod ? (int) $g->PROVEEDOR_cod : null,
                    'proveedor' => $g->proveedor ? $g->proveedor->proveedor_nombre : null,
                    'fecha' => $g->fecha_gasto,
                    'comprobante' => $g->nro_comprobante,
                    'concepto' => $g->concepto,
                    'monto' => (float) $g->monto,
                    'registrar_caja' => (bool) $g->registrar_caja,
                    'nro_operacion_caja' => $g->nro_operacion_caja ? (int) $g->nro_operacion_caja : null,
                    'observaciones' => $g->observaciones,
                ];
            })->values(),
        ]);
    }

    public function storeGasto(Request $request)
    {
        $user = $this->user();
        $categoriaId = (int) $request->input('categoria_id', 0);
        $concepto = trim((string) $request->input('concepto', ''));
        $monto = (float) $request->input('monto', 0);
        $sucCod = (int) $request->input('sucursal', 1) ?: 1;
        $registrarCaja = (bool) $request->input('registrar_caja', true);

        if ($categoriaId <= 0) {
            return $this->fail('Seleccioná la categoría del gasto.');
        }
        if ($concepto === '') {
            return $this->fail('Ingresá el concepto o descripción del gasto.');
        }
        if ($monto <= 0) {
            return $this->fail('El monto del gasto debe ser mayor a 0.');
        }

        $apertura = null;
        if ($registrarCaja) {
            $apertura = Apertura::where('suc_cod', $sucCod)
                ->where('apert_estado', '1')
                ->orderBy('nro_operacion', 'DESC')
                ->first();

            if (!$apertura) {
                return $this->fail(
                    'No hay una caja abierta en esta sucursal para descontar el gasto. Abrí la caja o desmarcá "Descontar de caja".',
                    409
                );
            }

            $entradas = (float) MovimientoCaja::where('nro_operacion', $apertura->nro_operacion)->where('mov_tipo', 'Entrada')->sum('mov_monto');
            $salidas = (float) MovimientoCaja::where('nro_operacion', $apertura->nro_operacion)->where('mov_tipo', 'Salida')->sum('mov_monto');
            $saldo = $entradas - $salidas;
            if ($monto > $saldo) {
                return $this->fail(
                    'El monto del gasto supera el efectivo disponible en caja (Gs. ' . number_format($saldo, 0, ',', '.') . ').',
                    422
                );
            }
        }

        DB::beginTransaction();
        try {
            $nextId = (int) (GastoOperativo::max('id') ?: 0) + 1;
            $codGasto = 'GS-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);
            while (GastoOperativo::where('codigo_gasto', $codGasto)->exists()) {
                $nextId++;
                $codGasto = 'GS-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);
            }

            $nroOpCaja = null;
            if ($apertura && $registrarCaja) {
                $mov = new MovimientoCaja();
                $mov->nro_operacion = $apertura->nro_operacion;
                $mov->mov_fecha = date('Y-m-d H:i');
                $mov->mov_concepto = mb_substr("Gasto {$codGasto}: {$concepto}", 0, 250);
                $mov->mov_tipo = 'Salida';
                $mov->mov_monto = $monto;
                $mov->nro_fact_ventas = '-';
                $mov->suc_cod = $sucCod;
                $mov->save();
                $nroOpCaja = (int) $apertura->nro_operacion;
            }

            $gasto = GastoOperativo::create([
                'codigo_gasto' => $codGasto,
                'categoria_id' => $categoriaId,
                'suc_cod' => $sucCod,
                'PROVEEDOR_cod' => $request->filled('proveedor_id') ? (int) $request->input('proveedor_id') : null,
                'fecha_gasto' => date('Y-m-d H:i:s'),
                'nro_comprobante' => trim((string) $request->input('comprobante', '')),
                'concepto' => $concepto,
                'monto' => $monto,
                'iva_incluido' => 10,
                'forma_pago' => 1,
                'registrar_caja' => $nroOpCaja !== null,
                'nro_operacion_caja' => $nroOpCaja,
                'estado' => 'ACTIVO',
                'observaciones' => trim((string) $request->input('observaciones', '')),
                'cod_usuarios' => $user->cod_usuarios,
            ]);

            DB::commit();

            return $this->ok([
                'message' => "Gasto {$gasto->codigo_gasto} registrado correctamente.",
                'id' => (int) $gasto->id,
                'codigo' => $gasto->codigo_gasto,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->fail('No se pudo registrar el gasto: ' . $e->getMessage(), 500);
        }
    }

    public function anularGasto($id)
    {
        $gasto = GastoOperativo::find($id);
        if (!$gasto) {
            return $this->fail('Gasto no encontrado.', 404);
        }

        $gasto->estado = 'ANULADO';
        $gasto->save();

        return $this->ok([
            'message' => "Gasto {$gasto->codigo_gasto} anulado.",
        ]);
    }

    public function cuentasPagar(Request $request)
    {
        self::sincronizarComprasCredito();

        $estado = $request->input('estado', 'PENDIENTES');
        $sucursal = (int) $request->input('sucursal', 0);
        $proveedorId = (int) $request->input('proveedor_id', 0);

        $query = CtaPagar::with(['proveedor', 'sucursal'])
            ->where('estado', '!=', 'ANULADO');

        if ($estado === 'PENDIENTES') {
            $query->whereIn('estado', ['PENDIENTE', 'PARCIAL']);
        } elseif ($estado !== 'TODOS') {
            $query->where('estado', $estado);
        }
        if ($sucursal > 0) {
            $query->where('suc_cod', $sucursal);
        }
        if ($proveedorId > 0) {
            $query->where('PROVEEDOR_cod', $proveedorId);
        }

        $rows = $query->orderBy('fecha_vencimiento', 'ASC')->limit(100)->get();

        return $this->ok([
            'deuda_total' => (float) $rows->sum('monto_saldo'),
            'cuentas' => $rows->map(function ($c) {
                return [
                    'id' => (int) $c->id,
                    'codigo' => $c->codigo_cta,
                    'compra_id' => $c->compra_cod ? (int) $c->compra_cod : null,
                    'proveedor_id' => (int) $c->PROVEEDOR_cod,
                    'proveedor' => $c->proveedor ? $c->proveedor->proveedor_nombre : 'Proveedor',
                    'proveedor_ruc' => $c->proveedor ? $c->proveedor->proveedor_ruc : null,
                    'sucursal_id' => (int) $c->suc_cod,
                    'factura' => $c->nro_factura_proveedor,
                    'concepto' => $c->concepto,
                    'fecha_emision' => $c->fecha_emision,
                    'fecha_vencimiento' => $c->fecha_vencimiento,
                    'nro_cuota' => (int) $c->nro_cuota,
                    'total_cuotas' => (int) $c->total_cuotas,
                    'monto_original' => (float) $c->monto_original,
                    'monto_pagado' => (float) $c->monto_pagado,
                    'monto_saldo' => (float) $c->monto_saldo,
                    'estado' => $c->estado,
                ];
            })->values(),
        ]);
    }

    public function storeCuentaPagar(Request $request)
    {
        $user = $this->user();
        $provCod = (int) $request->input('proveedor_id', 0);
        $concepto = trim((string) $request->input('concepto', ''));
        $montoTotal = (float) $request->input('monto_total', 0);
        $sucCod = (int) $request->input('sucursal', 1) ?: 1;
        $nroFact = trim((string) $request->input('factura', 'S/N'));
        $cantCuotas = max(1, min(36, (int) $request->input('cant_cuotas', 1)));
        $primerVenc = $request->input('fecha_vencimiento', date('Y-m-d', strtotime('+30 days')));

        if ($provCod <= 0) {
            return $this->fail('Seleccioná el proveedor acreedor.');
        }
        if ($concepto === '') {
            return $this->fail('Ingresá el concepto o factura a pagar.');
        }
        if ($montoTotal <= 0) {
            return $this->fail('El monto total debe ser mayor a 0.');
        }

        DB::beginTransaction();
        try {
            $montoPorCuota = round($montoTotal / $cantCuotas);
            $acumulado = 0;

            for ($i = 1; $i <= $cantCuotas; $i++) {
                $montoCuota = ($i === $cantCuotas) ? ($montoTotal - $acumulado) : $montoPorCuota;
                $acumulado += $montoCuota;

                $diasSumar = ($i - 1) * 30;
                $vencCuota = ($i === 1)
                    ? $primerVenc
                    : date('Y-m-d', strtotime("+{$diasSumar} days", strtotime($primerVenc)));

                $nextId = (int) (CtaPagar::max('id') ?: 0) + 1;
                $codCta = 'CP-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);
                while (CtaPagar::where('codigo_cta', $codCta)->exists()) {
                    $nextId++;
                    $codCta = 'CP-' . str_pad($nextId, 6, '0', STR_PAD_LEFT);
                }

                $conceptoCuota = $cantCuotas > 1
                    ? "{$concepto} (Cuota {$i}/{$cantCuotas})"
                    : $concepto;

                CtaPagar::create([
                    'codigo_cta' => $codCta,
                    'PROVEEDOR_cod' => $provCod,
                    'suc_cod' => $sucCod,
                    'nro_factura_proveedor' => $nroFact,
                    'concepto' => $conceptoCuota,
                    'fecha_emision' => date('Y-m-d'),
                    'fecha_vencimiento' => $vencCuota,
                    'nro_cuota' => $i,
                    'total_cuotas' => $cantCuotas,
                    'monto_original' => $montoCuota,
                    'monto_pagado' => 0,
                    'monto_saldo' => $montoCuota,
                    'estado' => 'PENDIENTE',
                    'cod_usuarios' => $user->cod_usuarios,
                ]);
            }

            DB::commit();

            return $this->ok([
                'message' => 'Cuenta a pagar registrada correctamente.',
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->fail('No se pudo registrar la cuenta a pagar: ' . $e->getMessage(), 500);
        }
    }

    public function pagarCuentaPagar($id, Request $request)
    {
        $user = $this->user();
        $cta = CtaPagar::with('proveedor')->find($id);
        if (!$cta) {
            return $this->fail('Cuenta a pagar no encontrada.', 404);
        }

        $monto = (float) $request->input('monto', 0);
        $registrarCaja = (bool) $request->input('registrar_caja', true);
        if ($monto <= 0) {
            return $this->fail('El monto a pagar debe ser mayor a 0.');
        }
        if ($monto > ((float) $cta->monto_saldo + 1)) {
            return $this->fail(
                'El monto supera el saldo pendiente (Gs. ' . number_format($cta->monto_saldo, 0, ',', '.') . ').',
                422
            );
        }

        $apertura = null;
        if ($registrarCaja) {
            $apertura = Apertura::where('suc_cod', $cta->suc_cod)
                ->where('apert_estado', '1')
                ->orderBy('nro_operacion', 'DESC')
                ->first();

            if (!$apertura) {
                return $this->fail(
                    'No hay una caja abierta en la sucursal para descontar el pago al proveedor. Abrí la caja o desmarcá "Descontar de caja".',
                    409
                );
            }

            $entradas = (float) MovimientoCaja::where('nro_operacion', $apertura->nro_operacion)->where('mov_tipo', 'Entrada')->sum('mov_monto');
            $salidas = (float) MovimientoCaja::where('nro_operacion', $apertura->nro_operacion)->where('mov_tipo', 'Salida')->sum('mov_monto');
            $saldo = $entradas - $salidas;
            if ($monto > $saldo) {
                return $this->fail(
                    'El pago supera el efectivo disponible en caja (Gs. ' . number_format($saldo, 0, ',', '.') . ').',
                    422
                );
            }
        }

        DB::beginTransaction();
        try {
            $nroOpCaja = null;
            $provNom = $cta->proveedor ? $cta->proveedor->proveedor_nombre : 'Proveedor';

            if ($apertura && $registrarCaja) {
                $mov = new MovimientoCaja();
                $mov->nro_operacion = $apertura->nro_operacion;
                $mov->mov_fecha = date('Y-m-d H:i');
                $mov->mov_concepto = mb_substr("Pago a Proveedor {$provNom} ({$cta->codigo_cta})", 0, 250);
                $mov->mov_tipo = 'Salida';
                $mov->mov_monto = $monto;
                $mov->nro_fact_ventas = '-';
                $mov->suc_cod = $cta->suc_cod;
                $mov->save();
                $nroOpCaja = (int) $apertura->nro_operacion;
            }

            $pago = CtaPagarPago::create([
                'cta_pagar_id' => $cta->id,
                'PROVEEDOR_cod' => $cta->PROVEEDOR_cod,
                'suc_cod' => $cta->suc_cod,
                'fecha_pago' => date('Y-m-d H:i:s'),
                'monto' => $monto,
                'forma_pago' => 1,
                'nro_recibo_comprobante' => trim((string) $request->input('comprobante', '')),
                'registrar_caja' => $nroOpCaja !== null,
                'nro_operacion_caja' => $nroOpCaja,
                'observacion' => trim((string) $request->input('observacion', 'Pago a proveedor desde app')),
                'cod_usuarios' => $user->cod_usuarios,
            ]);

            $cta->recalcularSaldo();
            DB::commit();

            return $this->ok([
                'message' => 'Pago a proveedor registrado correctamente.',
                'pago_id' => (int) $pago->id,
                'nuevo_saldo' => (float) $cta->monto_saldo,
                'estado' => $cta->estado,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return $this->fail('Error al registrar pago: ' . $e->getMessage(), 500);
        }
    }
}
