# API móvil Softsystem y requerimiento de la app

Base: `{APP_URL}/api/v1`

En el hosting actual la app web vive en `https://softsystemyuty.com/electrotec/`, así que la base queda `https://softsystemyuty.com/electrotec/api/v1`. En local es la URL del virtual host más `/api/v1`.

Esta API no reemplaza la API vieja de búsqueda (`/api/?buscar=`). Esa sigue sirviendo al punto de venta web. La app móvil usa solo `/api/v1`.

## Para qué es la app

App de vendedor en el local. Tiene que poder abrir la caja, vender al contado y a crédito, cobrar cuotas, buscar artículos por nombre o código de barras y registrar clientes. Usa los mismos usuarios, permisos y reglas que el sistema web: stock, descuento, crédito y movimiento de caja.

No es un segundo sistema. Si el servidor rechaza la operación, la app muestra el `message` y no guarda nada en local como si hubiera salido bien.

## Acceso

- Header en todas las rutas protegidas: `Authorization: Bearer {token}`
- Header recomendado: `Accept: application/json`
- El login devuelve el token una sola vez. Se guarda en el dispositivo (almacenamiento seguro, no en un log).
- El token dura 30 días. No hay refresh: al vencer, la app pide usuario y clave de nuevo.
- `POST /auth/login` con `"reemplazar": true` borra los tokens anteriores de ese usuario. Sirve para un celular por vendedor.
- `POST /auth/logout` invalida solo el token de ese celular.
- Respuesta de error: `{ "ok": false, "message": "..." }`. A veces incluye `errors`.
- Respuesta correcta: `{ "ok": true, ... }`.
- Códigos: 401 token o clave, 403 sin permiso, 404 no existe, 409 caja ya abierta o ya cerrada, 422 datos inválidos, 429 demasiados intentos.

Login (`POST /auth/login`), sin token:

```json
{ "usuario": "vendedor1", "clave": "secreta", "dispositivo": "Samsung A14", "reemplazar": true }
```

La clave es la misma del sistema web. El usuario inactivo no entra.

`GET /auth/me` devuelve el usuario, su rol, `permisos` (open, add, edit, del, export por módulo) y `acciones`. La app oculta pantallas con eso. El servidor vuelve a controlar cada operación: ocultar un botón no alcanza.

Ajustes que vienen en el login y en `/auth/me`:

- `vender_sin_stock`: si es false, no se puede vender más de lo que hay, salvo que el rol tenga la acción `venta_sin_stock`.
- `descontar_stock`: si es true, la venta baja el stock.

## Pantallas

1. **Ingreso.** Usuario y clave. Si falla, mostrar `message`. No guardar la clave.
2. **Caja.** Al entrar, elegir sucursal. `GET /caja/{sucursal}` dice si hay caja abierta y devuelve `nro_operacion`. Sin caja abierta no se vende ni se cobra. Abrir pide la caja física y el efectivo inicial. Cerrar pide el efectivo contado y muestra diferencia. El cierre desde la app no manda el correo de resumen; el cierre web sí.
3. **Inicio.** Accesos: vender, cobrar, clientes, artículos del día. Mostrar sucursal, número de operación y nombre del vendedor.
4. **Venta.** Buscador y cámara para código de barras. Carrito con cantidad, precio y stock. Cliente (ocasional = id 1, o uno buscado). Medio de pago y condición. En crédito, armar el plan y recién ahí confirmar.
5. **Cobranza.** Buscar por nombre, cédula, celular o número de venta. Listar cuotas con saldo. Cobrar una o varias. El monto no puede pasar el saldo; el servidor lo vuelve a controlar.
6. **Clientes.** Buscar, alta y edición. Nombre y documento obligatorios. Teléfono, dirección, ciudad, GPS y fotos de cédula (frente y dorso).
7. **Detalle de venta e historial del día.** Consulta. Anular solo si el usuario tiene permiso `anular_venta` / del. Confirmar antes de anular: repone stock.

## Reglas que la app debe respetar

- Toda venta y todo cobro llevan `sucursal` y `nro_operacion` de la caja abierta.
- El total lo calcula el servidor: suma de `precio * cantidad` menos `descuento`. No mandar un total distinto.
- En crédito, la suma de las cuotas tiene que coincidir con ese total (tolerancia de 1 guaraní).
- Cuota de entrega: `"tipo": "Entrega"`. Queda cobrada y entra a caja. El resto: `"tipo": "Cuota"`.
- Vencimientos en `YYYY-MM-DD`. Si el día de la venta es 29, 30 o 31, cada mes cae en el último día de ese mes (febrero 28 o 29). La app puede calcularlo para mostrarlo; el servidor guarda las fechas que la app envía, así que el cálculo tiene que hacerse antes de confirmar.
- Crédito solo si el usuario tiene la acción `venta_autorizar_credito`.
- Descuento solo si tiene `venta_descuento`.
- Documento de la app: `Ticket`. `Factura` pasa por SIFEN y exige cliente con RUC; no es parte de la primera versión.
- Formas de cobro: `1` efectivo, `2` tarjeta, `3` transferencia, `4` QR.
- Condición: `1` contado, `2` crédito.
- Cliente ocasional: `cliente_id` 1.
- Precios de crédito: `POST /articulos/planes` con los códigos del carrito y `cant_cuota`. Cada artículo puede tener un precio de plan distinto del contado. Si hay entrega inicial, la cuota que se muestra en el ticket es la del plan ya descontada esa entrega, no el precio de lista dividido por la cantidad de cuotas.
- Stock: usar `id_stock` de la sucursal activa. El listado trae la suma y el primer `id_stock`.

## Fuera de esta versión

Compras, factura electrónica, reparaciones, celulares por IMEI, comisiones, gastos, anulación de cobros, impresión fiscal y trabajo sin internet. Si no hay red, la app avisa y no encola ventas.

## Endpoints

Públicos:

| Método | Ruta | Uso |
| --- | --- | --- |
| GET | `/ping` | Comprueba que el servidor responde |
| POST | `/auth/login` | Devuelve token, usuario, permisos y ajustes |

Con token:

| Método | Ruta | Permiso |
| --- | --- | --- |
| POST | `/auth/logout` | token válido |
| GET | `/auth/me` | token válido |
| GET | `/sucursales` | token válido |
| GET | `/cajas` | token válido |
| GET | `/secciones` | token válido |
| GET | `/unidades` | token válido |
| GET | `/ciudades` | token válido |
| GET | `/articulos?q=&codigo_barra=&sucursal=&seccion=&limit=&incluir_inactivos=` | articulos o ventas, open |
| POST | `/articulos` | articulos, add |
| GET | `/articulos/{id}?sucursal=` | articulos o ventas, open |
| PUT | `/articulos/{id}` | articulos, edit |
| DELETE | `/articulos/{id}` | articulos, del |
| POST | `/articulos/{id}/activo` | articulos, edit |
| POST | `/articulos/{id}/stock` | articulos, edit |
| GET | `/combos?activos=&sucursal=` | combos o ventas, open |
| POST | `/combos` | combos, add |
| GET | `/combos/{id}?sucursal=` | combos o ventas, open |
| PUT | `/combos/{id}` | combos, edit |
| DELETE | `/combos/{id}` | combos, del |
| GET | `/ofertas?activas=&articulo=` | ofertas o ventas, open |
| POST | `/ofertas` | ofertas, add |
| GET | `/ofertas/{id}` | ofertas o ventas, open |
| PUT | `/ofertas/{id}` | ofertas, edit |
| DELETE | `/ofertas/{id}` | ofertas, del |
| POST | `/articulos/planes` | token válido |
| GET | `/caja/{sucursal}` | apert_cierres_caja, open |
| POST | `/caja/abrir` | apert_cierres_caja, add |
| POST | `/caja/cerrar` | apert_cierres_caja, edit |
| GET | `/clientes?q=&ciudad=&limit=` | clientes, open |
| POST | `/clientes` | clientes, add |
| GET | `/clientes/{id}` | clientes, open |
| PUT | `/clientes/{id}` | clientes, edit |
| POST | `/clientes/{id}/foto` | clientes, add |
| GET | `/ventas?desde=&hasta=&sucursal=&cliente=` | ventas, open |
| POST | `/ventas` | ventas, add |
| GET | `/ventas/{id}` | ventas, open |
| POST | `/ventas/{id}/anular` | anular_venta, del |
| GET | `/cobros/pendientes?q=&cliente=&venta=` | cobranzas, open |
| POST | `/cobros` | cobranzas, add |

### Abrir y cerrar caja

```json
{ "sucursal": 1, "caja": 1, "monto": 500000 }
```

```json
{ "nro_operacion": 120, "monto": 2350000 }
```

El estado devuelve `nro_operacion`. Ese número se reutiliza en ventas y cobros del turno.

### Artículo

`GET /articulos?q=heladera&sucursal=1` o `GET /articulos?codigo_barra=7790001&sucursal=1`.

Cada fila trae `id`, `codigo_barra`, `nombre`, `precio_contado`, `precios` (`p1` a `p5`), `costo`, `stock`, `id_stock`, `unidad`, `seccion` y `foto`.

En el alta y en la edición, los cinco precios de contado van juntos:

```json
"precios": { "p1": 1950000, "p2": 1900000, "p3": 1850000, "p4": 1800000, "p5": 1750000 }
```

`p1` es el precio de contado. Si solo se manda `precio`, se guarda como `p1` y el resto queda en cero en un alta. En una edición, el precio que no se envía se conserva.

`GET /articulos/{id}` agrega además sección, unidad, lotes de stock, planes de crédito y ofertas de ese artículo. Con `incluir_inactivos=1` el listado también trae artículos ocultos.

Alta, `POST /articulos`. El nombre es obligatorio. Si no se manda código de barras, el servidor lo genera. Sección y unidad usan el id 1 cuando no se envían.

```json
{
  "nombre": "Heladera 300L",
  "codigo_barra": "",
  "costo": 1400000,
  "precio": 1950000,
  "seccion_id": 1,
  "unidad_id": 1,
  "activo": 1,
  "stock": [
    { "sucursal": 1, "cantidad": 2, "lote": "S/N" }
  ],
  "planes": [
    { "cuotas": 6, "precio": 2100000, "margen": 10, "monto_cuota": 350000 }
  ]
}
```

Edición, `PUT /articulos/{id}`. Solo hace falta mandar los campos que cambian. Si se manda `stock`, actualiza esas filas: con `id_stock` modifica la existente y sin `id_stock` crea una. `POST /articulos/{id}/stock` hace lo mismo sin tocar el resto del artículo.

`POST /articulos/{id}/activo` con `{ "activo": 0 }` lo oculta del buscador y con `1` lo vuelve a mostrar. `DELETE /articulos/{id}` borra el artículo, su stock y sus planes. Si ya tiene ventas, el servidor lo rechaza.

Planes del carrito, para la venta:

```json
{ "codigos": [15, 88], "cant_cuota": 6 }
```

### Combos

`GET /combos?activos=1&sucursal=1` es el listado para vender. Con sucursal, cada ítem trae stock y `stock_ok`. Quien no tiene el módulo de combos y sí puede vender solo ve los activos.

Alta, `POST /combos`. Hacen falta el nombre y al menos dos artículos. Si no hay código, se genera uno `CMB0001`. El precio de lista se calcula con `precio` de cada ítem por su cantidad.

```json
{
  "nombre": "Pack cocina",
  "precio": 2500000,
  "precio_credito": 2800000,
  "activo": 1,
  "items": [
    { "articulo_id": 15, "cantidad": 1, "precio": 1500000 },
    { "articulo_id": 88, "cantidad": 2, "precio": 600000 }
  ],
  "planes": [
    { "cuotas": 6, "precio": 2800000, "margen": 10, "monto_cuota": 466667 }
  ]
}
```

`PUT /combos/{id}` reemplaza ítems y planes. `DELETE /combos/{id}` elimina el paquete.

### Ofertas

`GET /ofertas?activas=1` trae las promociones, con `precio_final` y `vigente`. `articulo` filtra por un artículo.

`tipo`: `cantidad`, `fecha` o `ambos`. `descuento_tipo`: `porcentaje`, `monto` o `precio_fijo`. Si no se manda código, el servidor genera uno `OFR0001`.

```json
{
  "nombre": "2x descuento",
  "articulo_id": 15,
  "tipo": "cantidad",
  "cantidad_min": 2,
  "descuento_tipo": "porcentaje",
  "descuento_valor": 10,
  "activo": 1
}
```

Para una promo por fecha se usa `"tipo": "fecha"` y `desde` / `hasta` en `YYYY-MM-DD`. `PUT /ofertas/{id}` actualiza. `DELETE /ofertas/{id}` la elimina.

### Cliente

```json
{
  "nombre": "Maria Benitez",
  "documento": "4567890",
  "celular": "0981123456",
  "direccion": "Av. Principal 123",
  "ciudad_id": 1,
  "latitud": "-27.15",
  "longitud": "-55.75"
}
```

Foto: `POST /clientes/{id}/foto` multipart, campo `foto` (jpg, png o webp, hasta 10 MB) y campo `tipo` = `frente` o `dorso`.

### Venta al contado

`POST /ventas`

```json
{
  "sucursal": 1,
  "nro_operacion": 120,
  "cliente_id": 1,
  "fecha": "2026-11-25",
  "condicion": "1",
  "forma_cobro": "1",
  "documento": "Ticket",
  "descuento": 0,
  "recibido": 200000,
  "vuelto": 5000,
  "items": [
    {
      "articulo_id": 15,
      "id_stock": 40,
      "nombre": "Heladera",
      "cantidad": 1,
      "precio": 195000,
      "costo": 140000
    }
  ]
}
```

Respuesta: `nro_fact_ventas`.

### Venta a crédito

Igual, con `"condicion": "2"` y el plan. La suma de `monto` tiene que ser el total.

```json
"cuotas": [
  { "nro": 1, "tipo": "Entrega", "monto": 50000, "vencimiento": "2026-11-25", "interes": 0 },
  { "nro": 2, "tipo": "Cuota", "monto": 72500, "vencimiento": "2026-12-25", "interes": 0 },
  { "nro": 3, "tipo": "Cuota", "monto": 72500, "vencimiento": "2027-01-25", "interes": 0 }
]
```

Si no hay entrega, la primera fila también es `"tipo": "Cuota"`. Con "primera cuota hoy" y sin entrega extra, la primera vence el día de la venta y la segunda al mes siguiente, sin saltear un mes.

### Cobro

`GET /cobros/pendientes?q=4567890` devuelve cuotas con saldo, vencimiento y cliente.

```json
{
  "sucursal": 1,
  "nro_operacion": 120,
  "fecha": "2026-11-25",
  "cuotas": [
    { "nro": 2, "venta_id": 3660, "monto": 72500 }
  ]
}
```

El servidor lee el saldo actual. Si el monto es mayor, rechaza el cobro.

## Puesta en marcha

Hay que correr la migración `2026_11_25_000001_create_api_tokens_table` en el servidor. Crea `api_tokens`. Sin esa tabla el login responde error.

Archivos a publicar junto con el código Laravel habitual: `routes/api.php`, `app/Http/Kernel.php`, `app/User.php`, `app/ApiToken.php`, `app/Http/Middleware/AuthenticateApiToken.php`, `app/Http/Middleware/CorsApi.php`, `app/Http/Middleware/ForceJsonApi.php`, `app/Http/Controllers/Api/V1/` y la migración.

La app web no cambia de comportamiento. Sigue entrando por sesión.
