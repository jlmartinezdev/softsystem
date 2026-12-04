<?php

namespace App\Http\Controllers\Api\V1;

use App\CtaCobrar;
use App\Http\Controllers\CtaCobrarController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CobroApiController extends ApiController
{
    public function pendientes(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'cobranzas', 'open')) {
            return $deny;
        }

        $q = trim((string) $request->input('q', ''));
        $cliente = (int) $request->input('cliente', 0);
        $venta = (int) $request->input('venta', 0);
        $limit = (int) $request->input('limit', 80);
        if ($limit < 1) {
            $limit = 80;
        }
        if ($limit > 200) {
            $limit = 200;
        }

        $query = DB::table('ctas_cobrar as cc')
            ->join('ventas as v', 'cc.nro_fact_ventas', '=', 'v.nro_fact_ventas')
            ->join('clientes as c', 'v.clientes_cod', '=', 'c.CLIENTES_cod')
            ->select(
                'cc.nro_cuotas',
                'cc.nro_fact_ventas',
                'cc.monto_cuota',
                'cc.monto_cobrado',
                'cc.monto_saldo',
                'cc.fecha_venc',
                'cc.estado',
                'cc.interes',
                'c.CLIENTES_cod',
                'c.cliente_nombre',
                'c.cliente_ci',
                'c.cliente_cel',
                'c.cliente_direccion'
            )
            ->where('cc.estado', '1')
            ->where('cc.monto_saldo', '>', 0)
            ->when($cliente > 0, function ($builder) use ($cliente) {
                $builder->where('c.CLIENTES_cod', $cliente);
            })
            ->when($venta > 0, function ($builder) use ($venta) {
                $builder->where('cc.nro_fact_ventas', $venta);
            })
            ->when($q !== '', function ($builder) use ($q) {
                $builder->where(function ($inner) use ($q) {
                    $inner->where('c.cliente_nombre', 'LIKE', '%' . $q . '%')
                        ->orWhere('c.cliente_ci', 'LIKE', '%' . $q . '%')
                        ->orWhere('c.cliente_cel', 'LIKE', '%' . $q . '%')
                        ->orWhere('cc.nro_fact_ventas', $q);
                });
            })
            ->orderBy('cc.fecha_venc')
            ->limit($limit);

        return $this->ok([
            'cuotas' => $query->get()->map(function ($c) {
                return [
                    'nro' => (int) $c->nro_cuotas,
                    'venta_id' => (int) $c->nro_fact_ventas,
                    'monto' => (float) $c->monto_cuota,
                    'cobrado' => (float) $c->monto_cobrado,
                    'saldo' => (float) $c->monto_saldo,
                    'vencimiento' => $c->fecha_venc,
                    'interes' => (float) $c->interes,
                    'cliente_id' => (int) $c->CLIENTES_cod,
                    'cliente' => $c->cliente_nombre,
                    'documento' => $c->cliente_ci,
                    'celular' => $c->cliente_cel,
                    'direccion' => $c->cliente_direccion,
                ];
            })->values(),
        ]);
    }

    public function store(Request $request)
    {
        if ($deny = $this->exigir($this->user(), 'cobranzas', 'add')) {
            return $deny;
        }

        $sucursal = (int) $request->input('sucursal', 0);
        $operacion = (int) $request->input('nro_operacion', 0);
        $lineas = $request->input('cuotas', []);
        if ($sucursal < 1 || $operacion < 1 || !is_array($lineas) || count($lineas) === 0) {
            return $this->fail('Indicá sucursal, nro_operacion y al menos una cuota.');
        }

        $cuotas = [];
        $total = 0;
        foreach ($lineas as $linea) {
            if (!is_array($linea)) {
                continue;
            }
            $nro = (int) (isset($linea['nro']) ? $linea['nro'] : (isset($linea['nro_cuotas']) ? $linea['nro_cuotas'] : 0));
            $venta = (int) (isset($linea['venta_id']) ? $linea['venta_id'] : (isset($linea['nro_fact_ventas']) ? $linea['nro_fact_ventas'] : 0));
            $monto = (float) (isset($linea['monto']) ? $linea['monto'] : 0);
            if ($nro < 1 || $venta < 1 || $monto <= 0) {
                return $this->fail('Cada cuota necesita nro, venta_id y monto.');
            }

            $cta = CtaCobrar::where('nro_cuotas', $nro)->where('nro_fact_ventas', $venta)->first();
            if (!$cta) {
                return $this->fail('No existe la cuota ' . $nro . ' de la venta ' . $venta . '.', 404);
            }
            $saldo = (float) $cta->monto_saldo;
            if ($monto - $saldo > 1) {
                return $this->fail('El monto supera el saldo de la cuota ' . $nro . ' (Gs. ' . $saldo . ').');
            }

            $total += $monto;
            $cuotas[] = [
                'nro_cuotas' => $nro,
                'nro_fact_ventas' => $venta,
                'monto_saldo' => $saldo,
                'monto_cobrado' => (float) $cta->monto_cobrado,
                'acobrar' => $monto,
                'interes' => isset($linea['interes']) ? $linea['interes'] : (float) $cta->interes,
            ];
        }

        $payload = [
            'onlyInteres' => false,
            'cobro' => [
                'nro_operacion' => $operacion,
                'idSucursal' => $sucursal,
                'fecha' => $request->input('fecha', date('Y-m-d')),
                'total' => $total,
            ],
            'cuotas' => $cuotas,
        ];

        try {
            $result = app(CtaCobrarController::class)->store(Request::create('/cobro', 'POST', $payload));
        } catch (ValidationException $e) {
            return $this->fail($e->validator->errors()->first(), 422);
        } catch (\Throwable $e) {
            Log::error('api cobro: ' . $e->getMessage());
            return $this->fail('No se pudo registrar el cobro.', 500);
        }

        return $this->ok([
            'message' => 'Cobro registrado.',
            'cobro_id' => (int) $result,
            'total' => $total,
        ], 201);
    }
}
