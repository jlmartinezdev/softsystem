<?php

namespace App\Http\Controllers\Api\V1;

use App\Apertura;
use App\Http\Controllers\AperturaController;
use App\MovimientoCaja;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CajaApiController extends ApiController
{
    public function estado($sucursal)
    {
        if ($deny = $this->exigir($this->user(), 'apert_cierres_caja', 'open')) {
            return $deny;
        }

        $abierta = app(AperturaController::class)->getStatu($sucursal);

        return $this->ok([
            'abierta' => (bool) $abierta,
            'caja' => $abierta ? $this->resumen($abierta) : null,
        ]);
    }

    public function abrir(Request $request)
    {
        $user = $this->user();
        if ($deny = $this->exigir($user, 'apert_cierres_caja', 'add')) {
            return $deny;
        }

        $sucursal = (int) $request->input('sucursal', 0);
        $caja = (int) $request->input('caja', 0);
        $monto = $request->input('monto', null);
        if ($sucursal < 1 || $caja < 1 || $monto === null || !is_numeric($monto) || (float) $monto < 0) {
            return $this->fail('Indicá sucursal, caja y monto inicial.');
        }

        if (app(AperturaController::class)->getStatu($sucursal)) {
            return $this->fail('Ya existe una caja abierta en esa sucursal.', 409);
        }

        $apertura = new Apertura();
        $apertura->cod_usuarios = $user->cod_usuarios;
        $apertura->caja_cod = $caja;
        $apertura->apert_fecha = date('Y-m-d');
        $apertura->apert_hora = date('H:i:s');
        $apertura->apert_monto = $monto;
        $apertura->apert_estado = 1;
        $apertura->suc_cod = $sucursal;
        $apertura->save();

        $movimiento = new MovimientoCaja();
        $movimiento->nro_operacion = $apertura->nro_operacion;
        $movimiento->mov_fecha = date('Y-m-d H:i');
        $movimiento->mov_concepto = 'Monto Inicial';
        $movimiento->mov_tipo = 'Entrada';
        $movimiento->mov_monto = $monto;
        $movimiento->nro_fact_ventas = '-';
        $movimiento->suc_cod = $sucursal;
        $movimiento->save();

        $abierta = app(AperturaController::class)->getStatu($sucursal);

        return $this->ok([
            'message' => 'Caja abierta.',
            'caja' => $abierta ? $this->resumen($abierta) : [
                'nro_operacion' => (int) $apertura->nro_operacion,
                'sucursal_id' => $sucursal,
            ],
        ], 201);
    }

    public function cerrar(Request $request)
    {
        $user = $this->user();
        if ($deny = $this->exigir($user, 'apert_cierres_caja', 'edit')) {
            return $deny;
        }

        $nro = (int) $request->input('nro_operacion', 0);
        $monto = $request->input('monto', null);
        if ($nro < 1 || $monto === null || !is_numeric($monto) || (float) $monto < 0) {
            return $this->fail('Indicá nro_operacion y el efectivo contado.');
        }

        $apertura = Apertura::find($nro);
        if (!$apertura) {
            return $this->fail('Operación de caja no encontrada.', 404);
        }
        if ((string) $apertura->apert_estado !== '1') {
            return $this->fail('La caja ya está cerrada.', 409);
        }
        if ((int) $apertura->cod_usuarios !== (int) Auth::user()->cod_usuarios && !$user->esAdministrador()) {
            return $this->fail('Solo podés cerrar tu propia caja.', 403);
        }

        $entradas = (float) MovimientoCaja::where('nro_operacion', $nro)->where('mov_tipo', 'Entrada')->sum('mov_monto');
        $salidas = (float) MovimientoCaja::where('nro_operacion', $nro)->where('mov_tipo', 'Salida')->sum('mov_monto');
        $esperado = $entradas - $salidas;
        $contado = (float) $monto;

        $apertura->update([
            'cierre_fecha' => date('Y-m-d'),
            'cierre_hora' => date('H:i:s'),
            'cierre_monto' => $contado,
            'apert_estado' => '0',
        ]);

        return $this->ok([
            'message' => 'Caja cerrada. El correo de resumen se envía solo desde el cierre web.',
            'nro_operacion' => $nro,
            'entradas' => $entradas,
            'salidas' => $salidas,
            'esperado' => $esperado,
            'contado' => $contado,
            'diferencia' => $contado - $esperado,
        ]);
    }

    public function movimientos($nro_operacion)
    {
        $user = $this->user();
        if (!$user->tienePermiso('apert_cierres_caja', 'open') && !$user->tienePermiso('movimiento_caja', 'open')) {
            return $this->fail('No tiene permiso para consultar movimientos de caja.', 403);
        }

        $nro = (int) $nro_operacion;
        $apertura = Apertura::find($nro);
        if (!$apertura) {
            return $this->fail('Operación de caja no encontrada.', 404);
        }

        $rows = MovimientoCaja::where('nro_operacion', $nro)
            ->orderBy('mov_cod', 'DESC')
            ->get();

        $entradas = (float) $rows->where('mov_tipo', 'Entrada')->sum('mov_monto');
        $salidas = (float) $rows->where('mov_tipo', 'Salida')->sum('mov_monto');

        return $this->ok([
            'nro_operacion' => $nro,
            'entradas' => $entradas,
            'salidas' => $salidas,
            'saldo' => $entradas - $salidas,
            'movimientos' => $rows->map(function ($m) {
                return [
                    'id' => (int) $m->mov_cod,
                    'nro_operacion' => (int) $m->nro_operacion,
                    'fecha' => $m->mov_fecha,
                    'concepto' => $m->mov_concepto,
                    'tipo' => $m->mov_tipo,
                    'monto' => (float) $m->mov_monto,
                    'referencia' => $m->nro_fact_ventas,
                ];
            })->values(),
        ]);
    }

    public function registrarMovimiento(Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('movimiento_caja', 'add') && !$user->tienePermiso('apert_cierres_caja', 'add') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para registrar movimientos de caja.', 403);
        }

        $nro = (int) $request->input('nro_operacion', 0);
        $sucursal = (int) $request->input('sucursal', 0);
        $tipo = trim((string) $request->input('tipo', 'Salida'));
        $concepto = trim((string) $request->input('concepto', $request->input('descripcion', '')));
        $monto = (float) $request->input('monto', 0);

        if (!in_array($tipo, ['Entrada', 'Salida'], true)) {
            return $this->fail('El tipo de movimiento debe ser Entrada o Salida.');
        }
        if ($concepto === '' || mb_strlen($concepto) < 2) {
            return $this->fail('Ingresá el concepto o motivo del movimiento.');
        }
        if ($monto <= 0) {
            return $this->fail('El monto del movimiento debe ser mayor a 0.');
        }

        $apertura = null;
        if ($nro > 0) {
            $apertura = Apertura::where('nro_operacion', $nro)->where('apert_estado', '1')->first();
        } elseif ($sucursal > 0) {
            $apertura = Apertura::where('suc_cod', $sucursal)->where('apert_estado', '1')->orderBy('nro_operacion', 'DESC')->first();
        }

        if (!$apertura) {
            return $this->fail('La caja no está abierta. Abrí la caja antes de registrar movimientos.', 409);
        }

        $nro = (int) $apertura->nro_operacion;
        $sucCod = (int) $apertura->suc_cod;

        $entradas = (float) MovimientoCaja::where('nro_operacion', $nro)->where('mov_tipo', 'Entrada')->sum('mov_monto');
        $salidas = (float) MovimientoCaja::where('nro_operacion', $nro)->where('mov_tipo', 'Salida')->sum('mov_monto');
        $saldoActual = $entradas - $salidas;

        if ($tipo === 'Salida' && $monto > $saldoActual) {
            return $this->fail(
                'El monto de salida supera el saldo disponible en caja (Gs. ' . number_format($saldoActual, 0, ',', '.') . ').',
                422
            );
        }

        $mov = new MovimientoCaja();
        $mov->nro_operacion = $nro;
        $mov->mov_fecha = date('Y-m-d H:i');
        $mov->mov_concepto = mb_substr($concepto, 0, 250);
        $mov->mov_tipo = $tipo;
        $mov->mov_monto = $monto;
        $mov->nro_fact_ventas = '-';
        $mov->suc_cod = $sucCod;
        $mov->save();

        $nuevoSaldo = $tipo === 'Entrada' ? ($saldoActual + $monto) : ($saldoActual - $monto);

        return $this->ok([
            'message' => $tipo === 'Entrada'
                ? 'Entrada de efectivo registrada correctamente.'
                : 'Salida de efectivo registrada correctamente.',
            'movimiento' => [
                'id' => (int) $mov->mov_cod,
                'nro_operacion' => $nro,
                'fecha' => $mov->mov_fecha,
                'concepto' => $mov->mov_concepto,
                'tipo' => $mov->mov_tipo,
                'monto' => (float) $mov->mov_monto,
            ],
            'saldo' => $nuevoSaldo,
        ], 201);
    }

    private function resumen($caja)
    {
        $nro = (int) $caja->nro_operacion;
        $entradas = (float) MovimientoCaja::where('nro_operacion', $nro)->where('mov_tipo', 'Entrada')->sum('mov_monto');
        $salidas = (float) MovimientoCaja::where('nro_operacion', $nro)->where('mov_tipo', 'Salida')->sum('mov_monto');

        return [
            'nro_operacion' => $nro,
            'sucursal_id' => (int) $caja->suc_cod,
            'sucursal' => isset($caja->suc_desc) ? $caja->suc_desc : null,
            'caja_id' => (int) $caja->caja_cod,
            'caja' => isset($caja->caja_descrip) ? $caja->caja_descrip : null,
            'usuario_id' => (int) $caja->cod_usuarios,
            'usuario' => isset($caja->nom_usuarios) ? $caja->nom_usuarios : null,
            'fecha' => $caja->apert_fecha,
            'hora' => $caja->apert_hora,
            'monto_inicial' => (float) $caja->apert_monto,
            'entradas' => $entradas,
            'salidas' => $salidas,
            'saldo_actual' => $entradas - $salidas,
        ];
    }
}
