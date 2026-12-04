<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\User;
use Illuminate\Support\Facades\Auth;

class ApiController extends Controller
{
    protected function user()
    {
        return Auth::user();
    }

    protected function ok($data = [], $status = 200)
    {
        return response()->json(array_merge(['ok' => true], $data), $status);
    }

    protected function fail($message, $status = 422, $extra = [])
    {
        return response()->json(array_merge([
            'ok' => false,
            'message' => $message,
        ], $extra), $status);
    }

    /**
     * @return \Illuminate\Http\JsonResponse|null
     */
    protected function exigir(User $user, $modulo, $tipo = 'open')
    {
        if ($user->tienePermiso($modulo, $tipo)) {
            return null;
        }

        return $this->fail('No tiene permiso para esta operación.', 403, [
            'permiso' => $modulo,
            'accion' => $tipo,
        ]);
    }

    protected function perfil(User $user)
    {
        $user->load('roles');
        $rol = $user->roles;

        return [
            'id' => (int) $user->cod_usuarios,
            'nombre' => $user->nom_usuarios,
            'usuario' => $user->user_usuarios,
            'telefono' => $user->tel_usuarios,
            'activo' => (int) $user->activo === 1,
            'administrador' => $user->esAdministrador(),
            'rol' => [
                'id' => (int) $user->cod_rol,
                'nombre' => $rol ? $rol->nom_rol : null,
            ],
            'permisos' => $user->permisosApi(),
            'acciones' => array_values($user->accionesApi()),
        ];
    }
}
