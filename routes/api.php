<?php

use Illuminate\Http\Request;

/*
| API móvil v1. Autenticación por Bearer token (tabla api_tokens).
| El grupo ya lleva el prefijo /api.
*/

Route::prefix('v1')->group(function () {
    Route::get('ping', function () {
        return response()->json([
            'ok' => true,
            'servicio' => 'softsystem-api',
            'version' => 'v1',
        ]);
    });

    Route::get('auth/usuarios', 'Api\V1\AuthController@usuarios');
    Route::post('auth/login', 'Api\V1\AuthController@login')->middleware('throttle:8,1');

    Route::middleware('auth.api')->group(function () {
        Route::post('auth/logout', 'Api\V1\AuthController@logout');
        Route::get('auth/me', 'Api\V1\AuthController@me');
        Route::post('ajustes', 'Api\V1\AuthController@updateAjustes');

        Route::get('sucursales', 'Api\V1\CatalogoController@sucursales');
        Route::get('cajas', 'Api\V1\CatalogoController@cajas');
        Route::get('secciones', 'Api\V1\CatalogoController@secciones');
        Route::get('unidades', 'Api\V1\CatalogoController@unidades');
        Route::get('ciudades', 'Api\V1\CatalogoController@ciudades');
        Route::get('articulos', 'Api\V1\CatalogoController@articulos');
        Route::post('articulos', 'Api\V1\ArticuloApiController@store');
        Route::post('articulos/planes', 'Api\V1\CatalogoController@preciosPorCuota');
        Route::get('articulos/{id}', 'Api\V1\CatalogoController@articulo');
        Route::put('articulos/{id}', 'Api\V1\ArticuloApiController@update');
        Route::delete('articulos/{id}', 'Api\V1\ArticuloApiController@destroy');
        Route::post('articulos/{id}/activo', 'Api\V1\ArticuloApiController@activo');
        Route::post('articulos/{id}/stock', 'Api\V1\ArticuloApiController@stock');
        Route::post('articulos/{id}/foto', 'Api\V1\ArticuloApiController@foto');

        Route::get('combos', 'Api\V1\ComboApiController@index');
        Route::post('combos', 'Api\V1\ComboApiController@store');
        Route::get('combos/{id}', 'Api\V1\ComboApiController@show');
        Route::put('combos/{id}', 'Api\V1\ComboApiController@update');
        Route::delete('combos/{id}', 'Api\V1\ComboApiController@destroy');

        Route::get('ofertas', 'Api\V1\OfertaApiController@index');
        Route::post('ofertas', 'Api\V1\OfertaApiController@store');
        Route::get('ofertas/{id}', 'Api\V1\OfertaApiController@show');
        Route::put('ofertas/{id}', 'Api\V1\OfertaApiController@update');
        Route::delete('ofertas/{id}', 'Api\V1\OfertaApiController@destroy');

        Route::get('caja/{sucursal}', 'Api\V1\CajaApiController@estado');
        Route::post('caja/abrir', 'Api\V1\CajaApiController@abrir');
        Route::post('caja/cerrar', 'Api\V1\CajaApiController@cerrar');
        Route::get('caja/movimientos/{nro_operacion}', 'Api\V1\CajaApiController@movimientos');
        Route::post('caja/movimientos', 'Api\V1\CajaApiController@registrarMovimiento');

        Route::get('proveedores', 'Api\V1\ProveedorApiController@index');
        Route::post('proveedores', 'Api\V1\ProveedorApiController@store');
        Route::get('proveedores/{id}', 'Api\V1\ProveedorApiController@show');
        Route::put('proveedores/{id}', 'Api\V1\ProveedorApiController@update');
        Route::delete('proveedores/{id}', 'Api\V1\ProveedorApiController@destroy');

        Route::get('compras', 'Api\V1\CompraApiController@index');
        Route::post('compras', 'Api\V1\CompraApiController@store');
        Route::get('compras/{id}', 'Api\V1\CompraApiController@show');
        Route::post('compras/{id}/anular', 'Api\V1\CompraApiController@anular');

        Route::get('finanzas/categorias', 'Api\V1\FinanzasApiController@categorias');
        Route::post('finanzas/categorias', 'Api\V1\FinanzasApiController@storeCategoria');
        Route::get('finanzas/gastos', 'Api\V1\FinanzasApiController@gastos');
        Route::post('finanzas/gastos', 'Api\V1\FinanzasApiController@storeGasto');
        Route::delete('finanzas/gastos/{id}', 'Api\V1\FinanzasApiController@anularGasto');
        Route::get('finanzas/ctas-pagar', 'Api\V1\FinanzasApiController@cuentasPagar');
        Route::post('finanzas/ctas-pagar', 'Api\V1\FinanzasApiController@storeCuentaPagar');
        Route::post('finanzas/ctas-pagar/{id}/pagar', 'Api\V1\FinanzasApiController@pagarCuentaPagar');

        Route::get('clientes', 'Api\V1\ClienteApiController@index');
        Route::post('clientes', 'Api\V1\ClienteApiController@store');
        Route::get('clientes/{id}', 'Api\V1\ClienteApiController@show');
        Route::put('clientes/{id}', 'Api\V1\ClienteApiController@update');
        Route::post('clientes/{id}/foto', 'Api\V1\ClienteApiController@foto');

        Route::get('ventas', 'Api\V1\VentaApiController@index');
        Route::post('ventas', 'Api\V1\VentaApiController@store');
        Route::get('ventas/{id}', 'Api\V1\VentaApiController@show');
        Route::post('ventas/{id}/anular', 'Api\V1\VentaApiController@anular');

        Route::get('cobros/pendientes', 'Api\V1\CobroApiController@pendientes');
        Route::post('cobros', 'Api\V1\CobroApiController@store');
    });
});
