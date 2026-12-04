<?php

namespace App;

use Illuminate\Notifications\Notifiable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use Notifiable;

    protected $table = 'usuarios';
    protected $primaryKey = 'cod_usuarios';
    public $timestamps = false;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'nom_usuarios',
        'user_usuarios',
        'clave_usuarios',
        'tel_usuarios',
        'direcc_usuarios',
        'cod_rol',
        'cod_cargo',
        'activo',
    ];

    /* protected $hidden = [
        'clave_usuarios'//, 'remember_token',
    ];*/

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'activo' => 'integer',
    ];

    public function isActivo()
    {
        return (int) $this->activo === 1;
    }

    public function scopeActivos($query)
    {
        return $query->where('activo', 1);
    }

    /**
     * Excluye al Superadministrador oculto de las listas de cajeros/usuarios.
     */
    public function scopeSinSuperAdmin($query)
    {
        return $query->whereRaw("LOWER(TRIM(usuarios.user_usuarios)) != 'superadmin'")
            ->whereNotExists(function ($q) {
                $q->select(\DB::raw(1))
                  ->from('roles')
                  ->whereRaw('roles.cod_rol = usuarios.cod_rol')
                  ->whereRaw("LOWER(TRIM(roles.nom_rol)) IN ('superadministrador', 'super administrador', 'superadmin')");
            });
    }

    public function getAuthPassword()
    {
        return $this->clave_usuarios;
    }

    public function roles()
    {
        return $this->belongsTo(Roles::class, 'cod_rol');
    }

    /**
     * Cache en memoria para permisos del usuario durante el ciclo de vida del request
     */
    protected $permisosCache = null;
    protected $accionesCache = null;

    /**
     * Verifica si el usuario es el Superadministrador oculto del sistema.
     */
    public function esSuperAdministrador()
    {
        if (strtolower(trim((string) $this->user_usuarios)) === 'superadmin') {
            return true;
        }

        if ($this->roles && in_array(strtolower(trim((string) $this->roles->nom_rol)), ['superadministrador', 'super administrador', 'superadmin'])) {
            return true;
        }

        return false;
    }

    public function esAdministrador()
    {
        if ($this->esSuperAdministrador()) {
            return true;
        }

        if ((int) $this->cod_rol === 4) {
            return true;
        }

        if ($this->roles && strtolower(trim($this->roles->nom_rol)) === 'administrador') {
            return true;
        }

        return false;
    }

    /**
     * Cargar todos los permisos del rol en memoria para evitar queries repetidas
     */
    public function cargarPermisosEnMemoria()
    {
        if ($this->permisosCache !== null) {
            return;
        }

        $this->permisosCache = [];

        if (!$this->cod_rol) {
            return;
        }

        $rows = \DB::table('permiso')
            ->join('formularios', 'permiso.for_codigo', '=', 'formularios.for_codigo')
            ->where('permiso.cod_rol', $this->cod_rol)
            ->select('formularios.for_nombre', 'permiso.per_open', 'permiso.per_add', 'permiso.per_edit', 'permiso.per_del', 'permiso.per_export')
            ->get();

        foreach ($rows as $r) {
            $this->permisosCache[$r->for_nombre] = [
                'open'   => (string)$r->per_open === '1',
                'add'    => (string)$r->per_add === '1',
                'edit'   => (string)$r->per_edit === '1',
                'del'    => (string)$r->per_del === '1',
                'export' => (string)$r->per_export === '1',
            ];
        }
    }

    /**
     * Cargar todas las acciones permitidas del rol en memoria
     */
    public function cargarAccionesEnMemoria()
    {
        if ($this->accionesCache !== null) {
            return;
        }

        $this->accionesCache = [];

        if (!$this->cod_rol) {
            return;
        }

        $rows = \DB::table('accion_rol')
            ->join('accion', 'accion_rol.cod_per', '=', 'accion.cod_per')
            ->where('accion_rol.cod_rol', $this->cod_rol)
            ->where('accion_rol.permitido', 1)
            ->pluck('accion.clave_accion')
            ->toArray();

        foreach ($rows as $clave) {
            $this->accionesCache[$clave] = true;
        }
    }

    public function tienePermiso($formularioNombre, $tipo = 'open')
    {
        if ($this->esAdministrador()) {
            return true;
        }

        $tipo = strtolower(trim($tipo));
        if (substr($tipo, 0, 4) === 'per_') {
            $tipo = substr($tipo, 4);
        }

        if (!in_array($tipo, ['open', 'add', 'edit', 'del', 'export'])) {
            $tipo = 'open';
        }

        $this->cargarPermisosEnMemoria();

        if (isset($this->permisosCache[$formularioNombre])) {
            return !empty($this->permisosCache[$formularioNombre][$tipo]);
        }

        return false;
    }

    public function tieneAccion($claveAccion)
    {
        if ($this->esAdministrador()) {
            return true;
        }

        $this->cargarAccionesEnMemoria();

        return !empty($this->accionesCache[$claveAccion]);
    }

    /**
     * Permisos del rol para la API móvil. El administrador recibe todos en true.
     */
    public function permisosApi()
    {
        if ($this->esAdministrador()) {
            $permisos = [];
            foreach (\DB::table('formularios')->pluck('for_nombre') as $nombre) {
                $permisos[$nombre] = [
                    'open' => true,
                    'add' => true,
                    'edit' => true,
                    'del' => true,
                    'export' => true,
                ];
            }
            return $permisos;
        }

        $this->cargarPermisosEnMemoria();
        return $this->permisosCache ?: [];
    }

    /**
     * Claves de acción habilitadas. El administrador recibe todas.
     */
    public function accionesApi()
    {
        if ($this->esAdministrador()) {
            return \DB::table('accion')->pluck('clave_accion')->all();
        }

        $this->cargarAccionesEnMemoria();
        return array_keys($this->accionesCache ?: []);
    }
}
