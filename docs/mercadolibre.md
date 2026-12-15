# Publicación del catálogo en MercadoLibre Chile

Scripts de WP-CLI para mapear y publicar los productos de WooCommerce en
MercadoLibre Chile (site `MLC`). No es un plugin: todo corre desde
[scripts/](../scripts/) con `wp eval-file`, igual que el resto de tareas del
stack.

> No confundir con **Mercado Pago**, la pasarela de pagos registrada en el tema
> (inactiva). Esto publica **ítems en el marketplace** de MercadoLibre.

## Archivos

| Archivo | Rol |
|---|---|
| [`theme/clinicalskin/includes/mercadolibre.php`](../theme/clinicalskin/includes/mercadolibre.php) | Librería completa (credenciales, OAuth, HTTP) + sincronización en vivo: hooks de pedidos, webhook REST y WP-Cron |
| [`scripts/mercadolibre-lib.php`](../scripts/mercadolibre-lib.php) | Shim: carga el include del tema para los scripts de `scripts/` |
| [`scripts/mercadolibre-mapeo.php`](../scripts/mercadolibre-mapeo.php) | Categorías ML, atributos de la API, parseo del producto y armado del payload |
| [`scripts/mercadolibre-oauth.php`](../scripts/mercadolibre-oauth.php) | Autorización, canje del `code`, estado y refresh manual |
| [`scripts/publicar-mercadolibre.php`](../scripts/publicar-mercadolibre.php) | Modos `mapa`, `validar` y `publicar` |
| [`scripts/sincronizar-mercadolibre.php`](../scripts/sincronizar-mercadolibre.php) | Conciliación manual/forzada de productos y pedidos ML |

## Configuración inicial (una vez)

### Dónde se obtienen las credenciales

1. Entrar a `https://developers.mercadolibre.cl` con la **cuenta vendedora** de
   MercadoLibre Chile (la que va a publicar; los ítems quedan a su nombre).
2. Ir a **Mis aplicaciones** → **Crear aplicación** y completar:
   - **Nombre**: `Clinical Skin` (visible para el usuario al autorizar).
   - **Descripción**: publicación y sincronización de catálogo.
   - **Tipo**: aplicación web / server-side (sin frontend propio).
   - **URL de redirección (redirect URI)**: `https://www.clinicalskin.cl/mercadolibre-oauth`.
     Debe ser `https` y coincidir **exactamente** con la que se use al
     autorizar. No hace falta que esa página exista: el `code` queda en la
     barra de direcciones del navegador (un 404 es inofensivo).
   - **Permisos / scopes**: `read`, `write` y **`offline_access`**. Sin
     `offline_access` MercadoLibre no entrega `refresh_token` y el acceso
     expira a las ~6 horas.
3. En la pantalla **Configuración y scopes** del portal nuevo, dejar:
   - **Redirect URLs**: `https://www.clinicalskin.cl/mercadolibre-oauth`
     (una sola; fila extra vacía).
   - **Flujos OAuth**: *Authorization Code* y *Refresh Token* marcados;
     *Client Credentials* no se usa (se puede desmarcar).
   - **Requiere PKCE**: desmarcado (el flujo es server-side con
     `client_secret`).
   - **Negocios**: *Mercado Libre* marcado; *VIS* (vehículos) no.
   - **Permisos**: *Usuarios* (lectura y escritura), *Publicación y
     sincronización* (lectura y escritura) y *Venta y envíos de un producto*
     (lectura y escritura). El resto *Sin acceso*.
   - **Tópicos**: habilitar **Orders** (para las notificaciones `orders_v2`).
   - **Notificaciones callbacks URL**: `https://www.clinicalskin.cl/wp-json/cs/v1/mercadolibre`.
   - *Orders Feedback* (opiniones de compradores): idea futura; si se habilita, el
     webhook actual responde 200 ignorando el tópico hasta implementarlo.
   - **Configuración de seguridad**: en "Mis aplicaciones → En revisión" la app
     muestra un puntaje (p. ej. 70/100) con tareas pendientes. Hay que abrirlo y
     completar lo que pida (callback de notificaciones, verificación de
     redirección, etc.). Ojo con **PKCE**: si lo exige, hay que implementarlo en
     `mercadolibre-oauth.php` (hoy el flujo es Authorization Code clásico con
     `client_secret`).
   - Aceptar los términos y **Solicitar validación**. La app queda en revisión;
     MercadoLibre avisa por correo cuando queda habilitada.
4. Guardar la aplicación. En la ficha de la app (o en **Editar aplicación**)
   aparecen:
   - **App ID** → `client_id`
   - **Secret Key** → `client_secret`
5. Opcional: si el panel ofrece **Usuarios de prueba**, crearlos para probar
   sin tocar la cuenta vendedora real (se autorizan igual que la cuenta real).
6. Las credenciales no se versionan. Usar una de estas vías:

   Constantes en `wp-config.php` (prioridad, recomendado en producción):

   ```php
   define( 'CS_ML_CLIENT_ID', '...' );
   define( 'CS_ML_CLIENT_SECRET', '...' );
   define( 'CS_ML_REDIRECT_URI', 'https://www.clinicalskin.cl/mercadolibre-oauth' );
   ```

   O bien opciones de WordPress (cómodo en local):

   ```powershell
   docker compose run --rm -T cli wp option update cs_ml_client_id '...'
   docker compose run --rm -T cli wp option update cs_ml_client_secret '...'
   docker compose run --rm -T cli wp option update cs_ml_redirect_uri 'https://www.clinicalskin.cl/mercadolibre-oauth'
   ```

7. Autorizar la cuenta de MercadoLibre (cada entorno autoriza por separado;
   no copiar `cs_ml_tokens` entre local y producción):

   ```powershell
   # Imprime la URL de autorización
   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php url

   # Abrir la URL en el navegador, aceptar y copiar el ?code=... de la redirección
   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php code=TG-...

   # Comprobar el token guardado
   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php estado
   ```

   El `code` es de un solo uso y dura ~10 minutos. Los tokens quedan en la opción
   `cs_ml_tokens` (access ~6 h, refresh ~6 meses); el refresh se hace solo
   cuando expira y usa un transient como candado porque MercadoLibre invalida el
   `refresh_token` anterior en cada refresh.

   Notas para la primera prueba:
   - Si el token devuelto no trae `refresh_token`, revisar que la app tenga
     `offline_access` habilitado.
   - El navegador puede autorizar aunque se ejecute desde local: el intercambio
     del `code` lo hace el CLI con `client_secret`, así que el `redirect_uri`
     puede ser el de producción.
   - Las imágenes publicadas deben ser URLs públicas. Si se publica desde local,
     los productos apuntan a `http://localhost:8080/...` y MercadoLibre no puede
     descargarlas; la prueba de creación real conviene hacerla desde producción o
     con imágenes accesibles públicamente.

## Uso diario

```powershell
# Mapeo local de todo el catálogo (no escribe en MercadoLibre, no requiere token)
docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php mapa

# Validar contra la API sin crear nada (POST /items/validate)
docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php validar

# Publicar (crea los que no tienen _cs_ml_item_id y actualiza los existentes)
docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php publicar

# Solo un producto / un lote
docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php validar sku=CS-WEB-005
docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php publicar lote=10
```

- El id del ítem se guarda en el postmeta `_cs_ml_item_id` del producto; además
  se registran `_cs_ml_status` (`creado`, `actualizado`, `error`,
  `error_descripcion`), `_cs_ml_error` y `_cs_ml_actualizado`.
- `publicar` reutiliza `_cs_ml_item_id` para hacer `PUT /items/{id}` (precio,
  stock, título, atributos, fotos y descripción) en vez de crear duplicados.
- El tipo de publicación se configura con la opción `cs_ml_listing_type`
  (por defecto `gold_special`).
- El envío no se envía en el payload: MercadoLibre usa la configuración de
  envíos de la cuenta.

## Mapeo de categorías (verificado en la API el 2026-12-14)

| Categoría WooCommerce (tipo) | Categoría ML | Nombre ML |
|---|---|---|
| Protector solar, Protector solar corporal | `MLC392400` | Protectores y Bloqueadores |
| Tratamiento facial antiedad, Tratamiento facial intensivo, Sérum facial antiedad, Sérum hidratante facial, Bruma facial, Agua termal en spray, Gel limpiador facial | `MLC392452` | Cuidado Facial |
| Bálsamo reparador, Loción corporal | `MLC392701` | Cuidado Corporal |
| Champú, Champú anticaspa | `MLC8163` | Shampoo y Acondicionadores |

Si un producto no cae en el mapa, se consulta `domain_discovery` por título
(público, cacheado 7 días) y el modo aparece como `domain_discovery` en `mapa`.

Los atributos de cada categoría se leen de `GET /categories/{id}/attributes`
(cache 12 h). Si un atributo no existe en la categoría o un `value_id` no está
permitido, se omite y se muestra como aviso; nunca se envía un atributo inválido.

## Atributos que arma el script

| Dato de origen | Atributo ML | Notas |
|---|---|---|
| Marca (término de categoría) | `BRAND` | Con `value_id` si la marca está en el catálogo de la categoría (Eucerin `902988`, Isdin `1134713`, La Roche-Posay `1515703`, Vichy `428939`); si no, `value_name` |
| Nombre del producto | `NAME` | Obligatorio en Cuidado Facial / Corporal / Shampoo |
| — | `SALE_FORMAT` | Siempre `Unidad` (`1359391`) |
| GTIN (`_global_unique_id` / `_gtin`) | `GTIN` o `EMPTY_GTIN_REASON` | Catálogo sin GTIN → `17055160` (no tiene código registrado) |
| Nombre / "Contenido Neto" | `NET_VOLUME`/`NET_WEIGHT` (Protectores), `UNIT_VOLUME`/`UNIT_WEIGHT` (Facial/Corporal), `TOTAL_CONTENT_VOLUME`/`TOTAL_CONTENT_WEIGHT` (Shampoo) | El nombre de la categoría decide cuál existe |
| Texto (FPS, SPF, F50+) | `SUN_PROTECTION_FACTOR` (Protectores) o `SPF` (Facial) | Solo se avisa si falta en protectores |
| Nombre (Fluido, Stick/Barra, Gel crema…) | `SUNSCREEN_FORMAT` | Protectores |
| Nombre (Invisible, Claro, Medio…) | `SUNSCREEN_TONE` | Protectores |
| Atributo `pa_tipo-de-piel` | `SKIN_TYPE` | Traduce término Woo → value_id ML |
| Texto (rostro, cuerpo, labios…) | `APPLICATION_ZONES` | Multivaluado; se valida contra los valores de la categoría |
| "Registro ISP 172C-1975" | `ISP_PRODUCT_INSCRIPTION_NUMBER` | Chile; se extrae de la descripción |
| Nombre (Crema, Gel, Sérum…) | `PRODUCT_FORMAT` | Facial / Corporal |
| Texto (hipoalergénico, cruelty free, resistente al agua…) | `IS_*` booleanos | Solo si el atributo existe en la categoría |
| Categoría del producto | `category_id` | Según la tabla anterior |
| SKU | `seller_custom_field` | Clave de idempotencia |
| Imágenes del producto | `pictures[].source` | Máx. 12 |

El título se recorta a 60 caracteres y la descripción se envía en texto plano
(sin HTML) vía `/items/{id}/description`.

## Consideraciones y avisos frecuentes

- **Marca sin ID**: MercadoLibre exige `BRAND` del catálogo en varias
  categorías. Avène y Uriage no aparecen en la lista de valores de
  `MLC392400`, y Eucerin/Avène no están en la de `MLC392452`; el script los
  envía como texto y `/items/validate` confirma si se aceptan. Si se rechazan,
  hay que vincular el producto al catálogo de ML (`/products/search`).
- **GTIN vacío**: el catálogo no trae GTIN; se usa `EMPTY_GTIN_REASON`
  `17055160`. Si el proveedor entrega GTIN, cargarlo en el producto y se usará.
- **Stock 1**: con `available_quantity` en 0 o 1 el ítem se pausa al venderse.
  `mapa` avisa cuando el stock es 0.
- **Imágenes**: deben ser URLs públicas (`https://www.clinicalskin.cl/...`). En
  local apuntan a `localhost:8080` y el script lo advierte.
- **Precio mínimo**: 1.100 CLP (todos los productos están sobre el mínimo).
- **Comisión**: publicar no tiene costo fijo; MercadoLibre cobra comisión por
  venta según el tipo de publicación (`gold_special` / `gold_pro`).
- **`/items/validate`**: usar siempre antes de publicar en lote; no crea nada y
  devuelve los errores exactos por atributo.

## Sincronización en vivo del stock

| Dirección | Mecanismo | Dónde vive |
|---|---|---|
| Woo → ML | Hooks `woocommerce_reduce_order_stock` / `woocommerce_restore_order_stock` → `PUT /items/{id}` con precio, stock y estado | `theme/clinicalskin/includes/mercadolibre.php` |
| ML → Woo | Webhook REST `POST /wp-json/cs/v1/mercadolibre` (tópico `orders_v2`) + conciliación de pedidos | mismo archivo |
| Red de seguridad | WP-Cron cada 15 min (`cs_ml_sincronizar_evento`) o cron real | mismo archivo + `scripts/sincronizar-mercadolibre.php` |

### Webhook de MercadoLibre

1. En el panel de la app (`developers.mercadolibre.cl` → Notificaciones/Webhooks)
   configurar la URL de callback y el tópico **`orders_v2`**:

   ```
   https://www.clinicalskin.cl/wp-json/cs/v1/mercadolibre
   ```

2. ML envía un POST con `{ "topic": "orders_v2", "resource": "https://api.mercadolibre.com/orders/<id>", "user_id": ..., "application_id": ... }`.
   El aviso **no trae el pedido**: el endpoint valida `user_id`, extrae el id del
   `resource` y hace `GET /orders/{id}` con nuestro token. Además verifica que
   `seller.id` del pedido sea nuestra cuenta.
3. Responde 200; si ML recibe un 5xx, reintenta. Los pedidos se procesan de forma
   **idempotente** con el log `cs_ml_pedidos_stock` (opción de WordPress) y un
   candado atómico por id de pedido (`cs_ml_lock_pedido_<id>`).
4. Estados: `paid` descuenta stock en Woo; `cancelled` lo devuelve (solo si antes
   descontó). `confirmed`, `payment_in_process`, etc. no mueven stock.
   `partially_refunded` todavía no se procesa.
5. El producto se ubica por `_cs_ml_item_id` (match del `item.id` de ML) y, si no,
   por SKU (`seller_sku` / `seller_custom_field`).

### Hooks de Woo → ML y candados

- Al reducir o devolver stock por un pedido de Woo, se llama
  `cs_ml_sincronizar_producto()` para cada línea con `_cs_ml_item_id`.
- Solo hace `PUT /items/{id}` si cambió `price`, `available_quantity` o el estado
  respecto de `_cs_ml_synced_price` / `_cs_ml_synced_stock`.
- Con stock en 0 el ítem se pausa (`status: paused`, meta
  `_cs_ml_pausado_por_stock`) y se reactiva al volver a tener stock. Si ML no
  acepta `available_quantity: 0`, el código reintenta solo con `status: paused`.
- No hay loop: el webhook ajusta stock con `wc_update_product_stock()` directo
  (sin pedido de Woo), así que no dispara los hooks de pedido.

### WP-Cron y conciliación

- Evento `cs_ml_sincronizar_evento` cada 15 minutos (schedule `cs_ml_15min`):
  empuja productos cambiados y reconcilia pedidos ML de las últimas 72 h vía
  `GET /orders/search?seller=<user_id>&order.date_created.from=...` (idempotente).
- Alternativa con cron real del hosting (no requiere desplegar scripts):

  ```cron
  */15 * * * * /usr/local/bin/wp eval 'cs_ml_sincronizar_todo();' --path=/home/USUARIO/public_html
  ```

- Ejecución manual:

  ```powershell
  docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php
  docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php forzar
  docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php productos
  docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php pedidos
  docker compose run --rm -T cli wp cron event run cs_ml_sincronizar_evento
  ```

### Metas y opciones asociadas

| Clave | Tipo | Uso |
|---|---|---|
| `_cs_ml_item_id` | postmeta | Id del ítem en ML |
| `_cs_ml_synced_price` / `_cs_ml_synced_stock` | postmeta | Último valor enviado a ML (evita PUT innecesarios) |
| `_cs_ml_pausado_por_stock` | postmeta | El ítem fue pausado por stock 0 |
| `_cs_ml_synced_at` | postmeta | Última sincronización |
| `_cs_ml_pedidos_stock` | opción | Log de pedidos ML aplicados (máx. 500) |
| `cs_ml_sync_lock` | transient | Candado de la conciliación |

## Diagnóstico

- `mercadolibre-oauth.php estado` muestra si hay token y cuánto falta para que
  expire (sin imprimir el secreto completo).
- Si el refresh falla con `invalid_grant`, el `refresh_token` quedó consumido o
  venció: repetir el flujo `url` → `code=...`.
- Los errores de la API quedan en `_cs_ml_error` del producto y en la salida
  del comando con formato `[código] mensaje / causa`.
