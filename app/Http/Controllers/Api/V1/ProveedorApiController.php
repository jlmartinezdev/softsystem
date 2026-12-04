<?php

namespace App\Http\Controllers\Api\V1;

use App\Proveedor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProveedorApiController extends ApiController
{
    public function index(Request $request)
    {
        $user = $this->user();
        if (
            !$user->tienePermiso('proveedor', 'open') &&
            !$user->tienePermiso('compra', 'open') &&
            !$user->tienePermiso('finanzas', 'open') &&
            !$user->esAdministrador()
        ) {
            return $this->fail('No tiene permiso para consultar proveedores.', 403);
        }

        $q = trim((string) $request->input('q', ''));
        $limit = max(1, min(200, (int) $request->input('limit', 100)));

        $query = Proveedor::query()
            ->when($q !== '', function ($w) use ($q) {
                $upper = strtoupper($q);
                $w->where(function ($sub) use ($upper) {
                    $sub->whereRaw('UPPER(proveedor_nombre) LIKE ?', ["%{$upper}%"])
                        ->orWhereRaw('UPPER(proveedor_ruc) LIKE ?', ["%{$upper}%"])
                        ->orWhereRaw('UPPER(proveedor_telef) LIKE ?', ["%{$upper}%"]);
                });
            })
            ->orderBy('proveedor_nombre', 'ASC')
            ->limit($limit);

        return $this->ok([
            'proveedores' => $query->get()->map(function ($p) {
                return $this->mapProveedor($p);
            })->values(),
        ]);
    }

    public function show($id)
    {
        $p = Proveedor::where('PROVEEDOR_cod', $id)->first();
        if (!$p) {
            return $this->fail('Proveedor no encontrado.', 404);
        }

        return $this->ok([
            'proveedor' => $this->mapProveedor($p),
        ]);
    }

    public function store(Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('proveedor', 'add') && !$user->tienePermiso('compra', 'add') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para crear proveedores.', 403);
        }

        $nombre = trim((string) $request->input('nombre', ''));
        if ($nombre === '') {
            return $this->fail('El nombre o razón social del proveedor es obligatorio.');
        }

        $ultimo = Proveedor::orderBy('PROVEEDOR_cod', 'DESC')->first();
        $attrs = $ultimo ? $ultimo->getAttributes() : [];
        $ultimoCod = isset($attrs['PROVEEDOR_cod'])
            ? (int) $attrs['PROVEEDOR_cod']
            : (isset($attrs['proveedor_cod']) ? (int) $attrs['proveedor_cod'] : 0);

        $p = new Proveedor();
        $p->PROVEEDOR_cod = $ultimoCod + 1;
        $p->nacio_cod = (int) $request->input('nacionalidad_id', 1) ?: 1;
        $p->CIUDAD_cod = (int) $request->input('ciudad_id', 1) ?: 1;
        $p->proveedor_nombre = $nombre;
        $p->proveedor_ruc = trim((string) $request->input('ruc', 'S/R'));
        $p->proveedor_telef = trim((string) $request->input('telefono', ''));
        $p->proveedor_direc = trim((string) $request->input('direccion', ''));
        $p->save();

        return $this->ok([
            'message' => 'Proveedor registrado correctamente.',
            'id' => (int) ($ultimoCod + 1),
            'proveedor' => $this->mapProveedor($p, $ultimoCod + 1),
        ], 201);
    }

    public function update($id, Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('proveedor', 'edit') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para editar proveedores.', 403);
        }

        $p = Proveedor::where('PROVEEDOR_cod', $id)->first();
        if (!$p) {
            return $this->fail('Proveedor no encontrado.', 404);
        }

        $nombre = trim((string) $request->input('nombre', $p->proveedor_nombre));
        if ($nombre === '') {
            return $this->fail('El nombre del proveedor es obligatorio.');
        }

        Proveedor::where('PROVEEDOR_cod', $id)->update([
            'nacio_cod' => (int) $request->input('nacionalidad_id', $p->nacio_cod ?: 1) ?: 1,
            'CIUDAD_cod' => (int) $request->input('ciudad_id', $p->CIUDAD_cod ?: 1) ?: 1,
            'proveedor_nombre' => $nombre,
            'proveedor_ruc' => trim((string) $request->input('ruc', $p->proveedor_ruc)),
            'proveedor_telef' => trim((string) $request->input('telefono', $p->proveedor_telef)),
            'proveedor_direc' => trim((string) $request->input('direccion', $p->proveedor_direc)),
        ]);

        $actualizado = Proveedor::where('PROVEEDOR_cod', $id)->first();

        return $this->ok([
            'message' => 'Proveedor actualizado correctamente.',
            'id' => (int) $id,
            'proveedor' => $actualizado ? $this->mapProveedor($actualizado, (int) $id) : null,
        ]);
    }

    public function destroy($id)
    {
        $user = $this->user();
        if (!$user->tienePermiso('proveedor', 'del') && !$user->esAdministrador()) {
            return $this->fail('No tiene permiso para eliminar proveedores.', 403);
        }

        $tieneCompras = DB::table('compra')->where('PROVEEDOR_cod', $id)->exists();
        if ($tieneCompras) {
            return $this->fail(
                'No se puede eliminar el proveedor porque posee compras registradas.',
                409
            );
        }

        Proveedor::where('PROVEEDOR_cod', $id)->delete();

        return $this->ok([
            'message' => 'Proveedor eliminado correctamente.',
            'id' => (int) $id,
        ]);
    }

    private function mapProveedor($p, $fallbackId = null)
    {
        $attrs = $p->getAttributes();
        $id = $fallbackId;
        if ($id === null) {
            $id = isset($attrs['PROVEEDOR_cod'])
                ? (int) $attrs['PROVEEDOR_cod']
                : (isset($attrs['proveedor_cod']) ? (int) $attrs['proveedor_cod'] : 0);
        }

        $ciudadId = isset($attrs['CIUDAD_cod'])
            ? (int) $attrs['CIUDAD_cod']
            : (isset($attrs['ciudad_cod']) ? (int) $attrs['ciudad_cod'] : 1);

        return [
            'id' => (int) $id,
            'nombre' => $p->proveedor_nombre,
            'ruc' => $p->proveedor_ruc,
            'telefono' => $p->proveedor_telef,
            'direccion' => $p->proveedor_direc,
            'ciudad_id' => $ciudadId,
        ];
    }
}
