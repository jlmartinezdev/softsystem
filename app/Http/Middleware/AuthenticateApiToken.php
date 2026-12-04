<?php

namespace App\Http\Middleware;

use App\ApiToken;
use App\User;
use Closure;
use Illuminate\Support\Facades\Auth;

class AuthenticateApiToken
{
    public function handle($request, Closure $next)
    {
        \App\ApiToken::ensureTable();

        $header = (string) $request->header('Authorization', '');
        if (stripos($header, 'Bearer ') !== 0) {
            return response()->json([
                'ok' => false,
                'message' => 'Falta el token. Enviá Authorization: Bearer {token}.',
            ], 401);
        }

        $plain = trim(substr($header, 7));
        if ($plain === '') {
            return response()->json([
                'ok' => false,
                'message' => 'El token está vacío.',
            ], 401);
        }

        $row = ApiToken::where('token_hash', hash('sha256', $plain))->first();
        if (!$row) {
            return response()->json([
                'ok' => false,
                'message' => 'Token inválido.',
            ], 401);
        }

        if (!empty($row->expires_at) && strtotime($row->expires_at) < time()) {
            $row->delete();
            return response()->json([
                'ok' => false,
                'message' => 'El token venció. Volvé a iniciar sesión.',
            ], 401);
        }

        $user = User::where('cod_usuarios', $row->cod_usuarios)->first();
        if (!$user || !$user->isActivo()) {
            return response()->json([
                'ok' => false,
                'message' => 'El usuario está inactivo.',
            ], 401);
        }

        Auth::shouldUse('custom');
        Auth::guard('custom')->setUser($user);
        $request->attributes->set('api_token_id', $row->id);

        $last = $row->last_used_at ? strtotime($row->last_used_at) : 0;
        if ($last < time() - 60) {
            $row->last_used_at = date('Y-m-d H:i:s');
            $row->save();
        }

        return $next($request);
    }
}
