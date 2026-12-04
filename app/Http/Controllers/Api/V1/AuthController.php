<?php

namespace App\Http\Controllers\Api\V1;

use App\Ajuste;
use App\ApiToken;
use App\Empresa;
use App\User;
use Illuminate\Http\Request;

class AuthController extends ApiController
{
    public function usuarios()
    {
        $rows = User::activos()
            ->sinSuperAdmin()
            ->orderBy('nom_usuarios')
            ->get(['cod_usuarios', 'nom_usuarios', 'user_usuarios']);

        return $this->ok([
            'usuarios' => $rows->map(function ($u) {
                return [
                    'id' => (int) $u->cod_usuarios,
                    'nombre' => trim((string) $u->nom_usuarios),
                    'usuario' => trim((string) $u->user_usuarios),
                ];
            })->values(),
        ]);
    }

    public function login(Request $request)
    {
        \App\ApiToken::ensureTable();

        $usuario = trim((string) $request->input('usuario', ''));
        $clave = (string) $request->input('clave', $request->input('password', ''));

        if ($usuario === '' || $clave === '') {
            return $this->fail('Usuario y clave son obligatorios.');
        }

        $user = User::where('user_usuarios', $usuario)->first();
        if (!$user || (string) $user->clave_usuarios !== md5($clave)) {
            return $this->fail('Usuario o clave incorrectos.', 401);
        }

        if (!$user->isActivo()) {
            return $this->fail('El usuario está inactivo.', 403);
        }

        $reemplazar = filter_var($request->input('reemplazar', false), FILTER_VALIDATE_BOOLEAN);
        if ($reemplazar) {
            ApiToken::where('cod_usuarios', $user->cod_usuarios)->delete();
        }

        $plain = bin2hex(random_bytes(32));
        $dias = 30;
        ApiToken::create([
            'cod_usuarios' => $user->cod_usuarios,
            'nombre' => mb_substr(trim((string) $request->input('dispositivo', 'app')), 0, 80),
            'token_hash' => hash('sha256', $plain),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+' . $dias . ' days')),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->ok([
            'token' => $plain,
            'token_type' => 'Bearer',
            'expires_in' => $dias * 86400,
            'usuario' => $this->perfil($user),
            'ajustes' => $this->ajustes(),
        ]);
    }

    public function logout(Request $request)
    {
        $id = (int) $request->attributes->get('api_token_id');
        if ($id > 0) {
            ApiToken::where('id', $id)->delete();
        }

        return $this->ok(['message' => 'Sesión cerrada.']);
    }

    public function me()
    {
        return $this->ok([
            'usuario' => $this->perfil($this->user()),
            'ajustes' => $this->ajustes(),
        ]);
    }

    public function updateAjustes(Request $request)
    {
        $user = $this->user();
        if (!$user->esAdministrador() && !$user->tienePermiso('ajuste_sistema', 'edit')) {
            return $this->fail('No tiene permiso para modificar los ajustes del sistema.', 403);
        }

        if ($request->has('modo_caja_pack')) {
            Ajuste::updateOrCreate(
                ['name' => 'modo_caja_pack'],
                ['value' => filter_var($request->input('modo_caja_pack'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0', 'categoria' => 'pos', 'tipo_form' => 'checkbox']
            );
        }
        if ($request->has('vender_sin_stock')) {
            Ajuste::updateOrCreate(
                ['name' => 'vender_sin_stock'],
                ['value' => filter_var($request->input('vender_sin_stock'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0', 'categoria' => 'caja', 'tipo_form' => 'checkbox']
            );
        }
        if ($request->has('descontar_stock')) {
            Ajuste::updateOrCreate(
                ['name' => 'descontar_stock'],
                ['value' => filter_var($request->input('descontar_stock'), FILTER_VALIDATE_BOOLEAN) ? '1' : '0', 'categoria' => 'caja', 'tipo_form' => 'checkbox']
            );
        }

        return $this->ok([
            'message' => 'Configuración actualizada correctamente.',
            'ajustes' => $this->ajustes(),
        ]);
    }

    private function ajustes()
    {
        $empresa = Empresa::first();
        $nombreEmpresa = $empresa ? trim((string) ($empresa->emp_nombre ?? $empresa->emp_descripcion ?? '')) : '';

        return [
            'vender_sin_stock' => Ajuste::flag('vender_sin_stock', 1) === 1,
            'descontar_stock' => Ajuste::flag('descontar_stock', 1) === 1,
            'modo_caja_pack' => Ajuste::flag('modo_caja_pack', 0) === 1,
            'empresa_nombre' => $nombreEmpresa !== '' ? $nombreEmpresa : 'SOFTSYSTEM',
            'empresa_ruc' => $empresa ? trim((string) ($empresa->emp_ruc ?? '')) : '',
            'empresa_telefono' => $empresa ? trim((string) ($empresa->emp_telefono ?? $empresa->emp_cel ?? '')) : '',
            'empresa_direccion' => $empresa ? trim((string) ($empresa->emp_direccion ?? '')) : '',
        ];
    }
}
