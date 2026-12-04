<?php

namespace App\Http\Controllers\Api\V1;

use App\Articulo;
use App\Sucursal;
use App\Support\ArticuloLibre;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CatalogoController extends ApiController
{
    public function sucursales()
    {
        $rows = Sucursal::orderBy('suc_desc')->get();

        return $this->ok([
            'sucursales' => $rows->map(function ($s) {
                return [
                    'id' => (int) $s->suc_cod,
                    'nombre' => trim((string) $s->suc_desc),
                ];
            })->values(),
        ]);
    }

    public function cajas()
    {
        $rows = DB::table('caja')->orderBy('caja_descrip')->get();

        return $this->ok([
            'cajas' => $rows->map(function ($c) {
                return [
                    'id' => (int) $c->caja_cod,
                    'nombre' => trim((string) $c->caja_descrip),
                ];
            })->values(),
        ]);
    }

    public function secciones()
    {
        $rows = DB::table('presentacion')->orderBy('present_descripcion')->get();

        return $this->ok([
            'secciones' => $rows->map(function ($s) {
                return [
                    'id' => (int) $s->present_cod,
                    'nombre' => trim((string) $s->present_descripcion),
                ];
            })->values(),
        ]);
    }

    public function ciudades()
    {
        $rows = DB::table('ciudad')->orderBy('ciudad_nombre')->get(['CIUDAD_cod', 'ciudad_nombre']);

        return $this->ok([
            'ciudades' => collect($rows)->map(function ($c) {
                return [
                    'id' => (int) $c->CIUDAD_cod,
                    'nombre' => trim((string) $c->ciudad_nombre),
                ];
            })->values(),
        ]);
    }

    public function unidades()
    {
        $rows = DB::table('unidad')->orderBy('uni_nombre')->get();

        return $this->ok([
            'unidades' => $rows->map(function ($u) {
                return [
                    'id' => (int) $u->uni_codigo,
                    'nombre' => trim((string) $u->uni_nombre),
                    'abreviatura' => trim((string) $u->uni_abreviatura),
                ];
            })->values(),
        ]);
    }

    public function articulos(Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('articulos', 'open') && !$user->tienePermiso('ventas', 'open')) {
            return $this->fail('No tiene permiso para consultar artículos.', 403);
        }

        $q = trim((string) $request->input('q', ''));
        $barra = trim((string) $request->input('codigo_barra', ''));
        $sucursal = (int) $request->input('sucursal', 0);
        $seccion = (int) $request->input('seccion', 0);
        $limit = (int) $request->input('limit', 30);
        if ($limit < 1) {
            $limit = 30;
        }
        if ($limit > 100) {
            $limit = 100;
        }

        $query = Articulo::join('stock', 'articulos.articulos_cod', '=', 'stock.articulos_cod')
            ->leftJoin('presentacion', 'articulos.present_cod', '=', 'presentacion.present_cod')
            ->leftJoin('unidad', 'articulos.uni_codigo', '=', 'unidad.uni_codigo')
            ->select(
                'articulos.articulos_cod',
                'articulos.producto_c_barra',
                'articulos.producto_nombre',
                'articulos.producto_costo_compra',
                'articulos.pre_venta1',
                'articulos.pre_venta2',
                'articulos.pre_venta3',
                'articulos.pre_venta4',
                'articulos.pre_venta5',
                'articulos.producto_factor',
                'articulos.foto',
                'articulos.activo',
                'presentacion.present_descripcion',
                'unidad.uni_abreviatura',
                DB::raw('SUM(stock.cantidad) AS cantidad'),
                DB::raw('MIN(stock.id_stock) AS id_stock')
            )
            ->where('articulos.producto_c_barra', '!=', ArticuloLibre::CODIGO_BARRA)
            ->when(!filter_var($request->input('incluir_inactivos', false), FILTER_VALIDATE_BOOLEAN), function ($builder) {
                $builder->where('articulos.activo', 1);
            })
            ->when($sucursal > 0, function ($builder) use ($sucursal) {
                $builder->where('stock.suc_cod', $sucursal);
            })
            ->when($seccion > 0, function ($builder) use ($seccion) {
                $builder->where('articulos.present_cod', $seccion);
            })
            ->when($barra !== '', function ($builder) use ($barra) {
                $builder->where('articulos.producto_c_barra', $barra);
            })
            ->when($q !== '' && $barra === '', function ($builder) use ($q) {
                $builder->where(function ($inner) use ($q) {
                    $inner->where('articulos.producto_nombre', 'LIKE', '%' . $q . '%')
                        ->orWhere('articulos.producto_c_barra', 'LIKE', '%' . $q . '%');
                });
            })
            ->groupBy('articulos.articulos_cod')
            ->orderBy('articulos.producto_nombre')
            ->limit($limit);

        return $this->ok([
            'articulos' => $query->get()->map(function ($row) {
                return $this->articuloResumen($row);
            })->values(),
        ]);
    }

    public function articulo($id, Request $request)
    {
        $user = $this->user();
        if (!$user->tienePermiso('articulos', 'open') && !$user->tienePermiso('ventas', 'open')) {
            return $this->fail('No tiene permiso para consultar artículos.', 403);
        }

        $articulo = Articulo::where('articulos_cod', $id)->first();
        if (!$articulo) {
            return $this->fail('Artículo no encontrado.', 404);
        }

        $sucursal = (int) $request->input('sucursal', 0);
        $stock = DB::table('stock')
            ->where('ARTICULOS_cod', $id)
            ->when($sucursal > 0, function ($builder) use ($sucursal) {
                $builder->where('suc_cod', $sucursal);
            })
            ->orderBy('id_stock')
            ->get(['id_stock', 'suc_cod', 'cantidad', 'lote_nro', 'stock_fech_venc']);

        $precios = DB::select(
            'SELECT id_precio, cant_cuota, TRUNCATE(precio, 0) AS precio, TRUNCATE(monto_cuota, 0) AS monto_cuota, TRUNCATE(margen, 0) AS margen FROM precios WHERE articulos_cod = ? ORDER BY cant_cuota ASC, id_precio ASC',
            [$id]
        );

        $ofertas = DB::table('ofertas')
            ->where('articulos_cod', $id)
            ->where('activo', 1)
            ->get();

        return $this->ok([
            'articulo' => [
                'id' => $this->articuloId($articulo, $id),
                'codigo_barra' => $articulo->producto_c_barra,
                'nombre' => $articulo->producto_nombre,
                'costo' => (float) $articulo->producto_costo_compra,
                'precio_contado' => (float) $articulo->pre_venta1,
                'precios' => [
                    'p1' => (float) $articulo->pre_venta1,
                    'p2' => (float) $articulo->pre_venta2,
                    'p3' => (float) $articulo->pre_venta3,
                    'p4' => (float) $articulo->pre_venta4,
                    'p5' => (float) $articulo->pre_venta5,
                ],
                'margenes' => [
                    'm1' => (float) $articulo->pre_margen1,
                    'm2' => (float) $articulo->pre_margen2,
                    'm3' => (float) $articulo->pre_margen3,
                    'm4' => (float) $articulo->pre_margen4,
                    'm5' => (float) $articulo->pre_margen5,
                ],
                'seccion_id' => (int) $articulo->present_cod,
                'unidad_id' => (int) $articulo->uni_codigo,
                'factor' => (float) $articulo->producto_factor,
                'ubicacion' => $articulo->producto_ubicacion,
                'indicaciones' => $articulo->producto_indicaciones,
                'modo_uso' => $articulo->producto_dosis,
                'foto' => $this->fotoUrl($articulo->foto),
                'activo' => (int) $articulo->activo === 1,
                'stock' => collect($stock)->map(function ($s) {
                    return [
                        'id_stock' => (int) $s->id_stock,
                        'sucursal' => (int) $s->suc_cod,
                        'cantidad' => (float) $s->cantidad,
                        'lote' => $s->lote_nro,
                        'vencimiento' => $s->stock_fech_venc,
                    ];
                })->values(),
                'planes' => collect($precios)->map(function ($p) {
                    return [
                        'id' => (int) $p->id_precio,
                        'cuotas' => (int) $p->cant_cuota,
                        'precio' => (float) $p->precio,
                        'monto_cuota' => (float) $p->monto_cuota,
                        'margen' => (float) $p->margen,
                    ];
                })->values(),
                'ofertas' => collect($ofertas)->map(function ($o) {
                    return [
                        'id' => (int) $o->id,
                        'nombre' => $o->nombre,
                        'codigo' => isset($o->codigo) ? $o->codigo : null,
                        'tipo' => $o->tipo,
                        'descuento_tipo' => $o->descuento_tipo,
                        'descuento_valor' => (float) $o->descuento_valor,
                        'cantidad_min' => $o->cantidad_min !== null ? (float) $o->cantidad_min : null,
                        'desde' => $o->fecha_desde,
                        'hasta' => $o->fecha_hasta,
                    ];
                })->values(),
            ],
        ]);
    }

    public function preciosPorCuota(Request $request)
    {
        $codigos = $request->input('codigos', []);
        $cant = (int) $request->input('cant_cuota', 0);
        if (!is_array($codigos) || $cant < 1) {
            return $this->fail('Indicá codigos y cant_cuota.');
        }

        $ids = [];
        foreach ($codigos as $codigo) {
            $codigo = (int) $codigo;
            if ($codigo > 0) {
                $ids[] = $codigo;
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) === 0) {
            return $this->ok(['planes' => []]);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = $ids;
        $params[] = $cant;
        $rows = DB::select(
            "SELECT articulos_cod, id_precio, TRUNCATE(precio, 0) AS precio, TRUNCATE(monto_cuota, 0) AS monto_cuota, cant_cuota FROM precios WHERE articulos_cod IN ($placeholders) AND cant_cuota = ? AND precio > 0",
            $params
        );

        return $this->ok([
            'planes' => collect($rows)->map(function ($p) {
                return [
                    'articulo_id' => (int) $p->articulos_cod,
                    'cuotas' => (int) $p->cant_cuota,
                    'precio' => (float) $p->precio,
                    'monto_cuota' => (float) $p->monto_cuota,
                ];
            })->values(),
        ]);
    }

    private function articuloId($articulo, $fallback)
    {
        $attrs = $articulo->getAttributes();
        if (isset($attrs['ARTICULOS_cod'])) {
            return (int) $attrs['ARTICULOS_cod'];
        }
        if (isset($attrs['articulos_cod'])) {
            return (int) $attrs['articulos_cod'];
        }
        return (int) $fallback;
    }

    private function articuloResumen($row)
    {
        return [
            'id' => (int) $row->articulos_cod,
            'codigo_barra' => trim((string) $row->producto_c_barra),
            'nombre' => trim((string) $row->producto_nombre),
            'precio_contado' => (float) $row->pre_venta1,
            'precios' => [
                'p1' => (float) $row->pre_venta1,
                'p2' => (float) $row->pre_venta2,
                'p3' => (float) $row->pre_venta3,
                'p4' => (float) $row->pre_venta4,
                'p5' => (float) $row->pre_venta5,
            ],
            'costo' => (float) $row->producto_costo_compra,
            'factor' => max(1, (int) ($row->producto_factor ?: 1)),
            'stock' => (float) $row->cantidad,
            'id_stock' => (int) $row->id_stock,
            'unidad' => trim((string) $row->uni_abreviatura),
            'seccion' => trim((string) $row->present_descripcion),
            'foto' => $this->fotoUrl($row->foto),
            'activo' => (int) $row->activo === 1,
        ];
    }

    private function fotoUrl($foto)
    {
        $f = trim((string) $foto);
        if ($f === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $f)) {
            return $f;
        }
        if (strpos($f, 'storage/') === 0 || strpos($f, '/storage/') === 0) {
            return asset(ltrim($f, '/'));
        }
        return asset('storage/articulos/' . ltrim($f, '/'));
    }
}
