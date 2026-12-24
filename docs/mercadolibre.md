# Publicación del catálogo en MercadoLibre Chile

Publicación del catálogo de WooCommerce en MercadoLibre Chile (site `MLC`). La
lógica vive en el tema (`theme/clinicalskin/includes/mercadolibre*.php`) y se
opera de dos formas: con el panel **wp-admin → MercadoLibre** (lo que se usa en
producción, donde no hay WP-CLI) o con los scripts de [scripts/](../scripts/)
vía `wp eval-file` (entorno local). No es un plugin.

> No confundir con **Mercado Pago**, la pasarela de pagos registrada en el tema
> (inactiva). Esto publica **ítems en el marketplace** de MercadoLibre.

## Archivos

| Archivo | Rol |
|---|---|
| [`theme/clinicalskin/includes/mercadolibre.php`](../theme/clinicalskin/includes/mercadolibre.php) | Librería completa (credenciales, OAuth, HTTP) + sincronización en vivo: hooks de pedidos, webhook REST y WP-Cron |
| [`theme/clinicalskin/includes/mercadolibre-mapeo.php`](../theme/clinicalskin/includes/mercadolibre-mapeo.php) | Categorías ML, atributos de la API, parseo del producto y armado del payload |
| [`theme/clinicalskin/includes/mercadolibre-publicar.php`](../theme/clinicalskin/includes/mercadolibre-publicar.php) | Validar (`/items/validate`), publicar/actualizar (`POST`/`PUT /items`), reenviar la descripción y guardar el estado en los metas |
| [`theme/clinicalskin/includes/mercadolibre-admin.php`](../theme/clinicalskin/includes/mercadolibre-admin.php) | Panel **MercadoLibre** en wp-admin: credenciales, autorización, validar/publicar y estado por producto |
| [`scripts/mercadolibre-lib.php`](../scripts/mercadolibre-lib.php) | Shim: carga el include del tema para los scripts de `scripts/` |
| [`scripts/mercadolibre-mapeo.php`](../scripts/mercadolibre-mapeo.php) | Shim del mapeo (la implementación vive en el tema) |
| [`scripts/mercadolibre-oauth.php`](../scripts/mercadolibre-oauth.php) | Autorización, canje del `code`, estado y refresh manual (WP-CLI) |
| [`scripts/publicar-mercadolibre.php`](../scripts/publicar-mercadolibre.php) | Modos `mapa`, `validar` y `publicar` (WP-CLI) |
| [`scripts/sincronizar-mercadolibre.php`](../scripts/sincronizar-mercadolibre.php) | Conciliación manual/forzada de productos y pedidos ML |
| [`scripts/cargar-gtin.php`](../scripts/cargar-gtin.php) | Carga los GTIN desde [`datos/mercadolibre-gtin.csv`](../datos/mercadolibre-gtin.csv) a `_global_unique_id` |
| [`scripts/generar-csv-importacion.php`](../scripts/generar-csv-importacion.php) | Genera los CSV para crear/actualizar productos con el importador de wp-admin (producción sin WP-CLI) |
| [`datos/mercadolibre-gtin.csv`](../datos/mercadolibre-gtin.csv) | Planilla SKU → GTIN (código de barras) del catálogo |
| [`datos/productos-nuevos/`](../datos/productos-nuevos/) | Datos e imágenes de los 8 productos nuevos (ISDIN/Uriage) |
| [`datos/productos-nuevos/importar-woocommerce.csv`](../datos/productos-nuevos/importar-woocommerce.csv) | CSV listo para **Productos → Importar** en producción (8 productos, con imágenes por URL) |
| [`datos/importar-gtin-produccion.csv`](../datos/importar-gtin-produccion.csv) | CSV SKU + GTIN para actualizar los códigos de barras en producción |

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

## GTIN (código de barras)

MercadoLibre exige un `GTIN` para publicar, salvo que el ítem se asocie a un
producto de catálogo (`catalog_product_id`). El catálogo propio no traía GTIN:
se registró en [`datos/mercadolibre-gtin.csv`](../datos/mercadolibre-gtin.csv)
(columnas `SKU,Nombre,GTIN`) y se carga en WooCommerce con:

```powershell
# Ver qué haría, sin guardar
docker compose run --rm -T cli wp eval-file /tmp/cs/cargar-gtin.php seco=1

# Guardar en los productos (_global_unique_id y _gtin)
docker compose run --rm -T cli wp eval-file /tmp/cs/cargar-gtin.php
```

- El script valida el dígito verificador (EAN/UPC) y avisa si un código está mal.
- Es idempotente: se puede repetir cuando se corrijan o agreguen códigos.
- Para cargar un CSV en otra ruta: `archivo=/ruta/archivo.csv`.
- Los GTIN viven en la base de datos de cada entorno: en producción hay que
  ejecutar el mismo script, importar
  [`datos/importar-gtin-produccion.csv`](../datos/importar-gtin-produccion.csv)
  o cargarlos a mano en la ficha del producto.
- Si un producto no tiene código y no se quiere asociar a catálogo, se puede
  fijar el `catalog_product_id` a mano en el postmeta
  `_cs_ml_catalog_product_id` (el script lo respeta y no busca).

## Alta de productos en producción sin WP-CLI

Producción no tiene WP-CLI, así que los 8 productos nuevos y los GTIN se cargan
con el **importador CSV de WooCommerce** (`Productos → Importar`). Los CSV se
generan desde el entorno local con:

```powershell
# CSV de los 8 productos nuevos (usa datos/productos-nuevos/productos-nuevos.php)
docker compose run --rm -T cli wp eval-file /tmp/cs/generar-csv-importacion.php

# CSV para cargar solo el GTIN de los productos existentes (50 SKU)
docker compose run --rm -T cli wp eval-file /tmp/cs/generar-csv-importacion.php modo=gtin
```

Archivos resultantes:

| Archivo | Para qué | Cómo se importa |
|---|---|---|
| `datos/productos-nuevos/importar-woocommerce.csv` | Crea los 8 productos (atributos, metas, precio, stock, GTIN, imagen) | `Productos → Importar`, **sin** marcar "Actualizar los productos existentes" |
| `datos/importar-gtin-produccion.csv` | Escribe el GTIN (`_global_unique_id`) de los 50 productos | `Productos → Importar`, **marcando** "Actualizar los productos existentes" |

Detalles a tener en cuenta:

- Los CSV replican los encabezados en español del export de WooCommerce
  (`datos/catalogo.csv`), así que la pantalla de mapeo sale ya resuelta.
- **Imágenes**: la columna `Imágenes` usa URLs públicas
  (`https://www.clinicalskin.cl/img/productos/<SKU>.jpg`). Las 8 fotos
  optimizadas están en `datos/productos-nuevos/` y se copiaron a
  `C:\PROYECTOS\clinicalskin\img\productos\`; hay que subirlas a esa ruta en
  producción **antes** de importar (el importador las descarga a la biblioteca
  de medios). Para usar otra carpeta:
  `base=https://www.clinicalskin.cl/otra/ruta`.
- **GTIN**: el importador de esta versión de WooCommerce **no mapea** la columna
  `GTIN, UPC, EAN o ISBN`, así que en ambos CSV el código va además en la
  columna `Meta: _global_unique_id` (donde WooCommerce lo lee igual). Dejar el
  mapeo de la columna GTIN en "No importar" no es un problema.
- Columnas que este WooCommerce tampoco mapea y que no afectan el resultado:
  `¿Existencias?` (el estado se deduce de `Inventario`), `Anchura (cm)`,
  `Marcas` y `Superior`.
- La importación es **idempotente** por SKU: si se repite, los productos que ya
  existen se omiten (o se actualizan, si se marca la casilla).
- El importador de wp-admin corre por lotes de 30 filas y ~20 s; con 50 filas
  puede pedir "continuar" una vez más.
- Las categorías (`ISDIN`, `Post solar`, etc.), los términos de atributos y el
  término nuevo `Después de la exposición solar` los crea el propio importador
  si no existen.
- Verificado en local: importando los dos CSV sobre una base vacía y sobre el
  catálogo existente, los 8 productos quedan idénticos al alta por script
  (atributos, metas `cs_*`, precio, stock, imagen, categorías y GTIN) y la
  actualización de GTIN no toca ningún otro campo.

## Producción sin WP-CLI (panel en wp-admin)

Producción no tiene WP-CLI, así que el tema trae un panel propio:
**wp-admin → MercadoLibre** (ícono de carrito en el menú lateral; sólo
administradores, `manage_options`). Usa la misma lógica que los scripts: el
mapeo y la publicación viven en `theme/clinicalskin/includes/` y los scripts de
`scripts/` son envoltorios para WP-CLI local.

### Despliegue

Subir al hosting (además de lo que ya está publicado) estos archivos del tema:

- `theme/clinicalskin/functions.php`
- `theme/clinicalskin/includes/mercadolibre.php`
- `theme/clinicalskin/includes/mercadolibre-mapeo.php`
- `theme/clinicalskin/includes/mercadolibre-publicar.php`
- `theme/clinicalskin/includes/mercadolibre-admin.php`

### Pasos en el panel

1. **Credenciales de la app**: `client_id`, `client_secret` y `redirect_uri`
   (`https://www.clinicalskin.cl/mercadolibre-oauth`) → *Guardar credenciales*.
   El secreto no se vuelve a mostrar: dejarlo vacío al guardar no lo cambia.
   Alternativa: definir `CS_ML_CLIENT_ID`, `CS_ML_CLIENT_SECRET` y
   `CS_ML_REDIRECT_URI` en `wp-config.php` (en ese caso el formulario no aplica).
2. **Autorización de la cuenta vendedora**: botón *Autorizar con MercadoLibre*
   (se abre en otra pestaña con la cuenta vendedora). Al aceptar, MercadoLibre
   vuelve a `https://www.clinicalskin.cl/mercadolibre-oauth?...&code=...`; el
   tema intercepta esa URL en `init` (la página no necesita existir), canjea el
   `code` y guarda los tokens, redirigiendo al panel con el aviso. Si la vuelta
   no se pudiera capturar, el bloque *"pega el code a mano"* hace lo mismo.
   Los tokens son **de cada entorno**: los del local no sirven en producción, hay
   que autorizar acá una vez. El `refresh_token` renueva el acceso solo.
3. **Validar catálogo (no publica)**: recorre los productos y muestra el
   resultado de `POST /items/validate` (útil antes de publicar).
4. **Publicar / actualizar catálogo**: crea los ítems nuevos y actualiza los que
   ya tienen `_cs_ml_item_id`. Si el campo **SKU** tiene texto, publica sólo
   esos SKUs (útil para rehacer un ítem puntual sin tocar el resto).
5. **Reenviar descripción (N)**: sólo aparece activo si hay ítems con la
   descripción rechazada; reenvía únicamente la descripción de esos productos
   (`POST` si el ítem no tiene descripción, `PUT` si ya tiene), sin volver a
   tocar precio, stock, fotos ni atributos. En la salida muestra el largo del
   texto y, si MercadoLibre lo vuelve a rechazar, los caracteres fuera de lo
   común para diagnosticar. Al lado hay un campo **SKU opcional**: si escribes
   SKUs separados por coma se reenvía la descripción sólo a esos (sirve cuando
   el estado ya se perdió, p. ej. porque la sincronización de stock pisó
   `_cs_ml_status` con `sincronizado`).
   El estado de la descripción se guarda aparte en el meta
   `_cs_ml_descripcion` (`ok` / `error`), visible en la columna **Desc.** de la
   tabla; la sincronización de stock ya no borra `_cs_ml_error` cuando la
   descripción está en error.
6. **Olvidar ítem ML de esos SKU**: borra `_cs_ml_item_id` y los metas de estado
   de los SKU escritos en el campo. Se usa cuando MercadoLibre da de baja una
   publicación (p. ej. por propiedad intelectual): así la próxima publicación
   crea un ítem nuevo en vez de intentar actualizar el que ya no existe.
7. **Sincronizar stock y pedidos**: conciliación inmediata (lo mismo que hace
   WP-Cron cada 15 min).
8. **Descripción que se envía a MercadoLibre** (sección 4b): casilla para usar la
   **descripción propia** (por defecto activa). Con la casilla marcada se envía
   `cs_desc` + `Modo de uso: cs_modo_uso` + `Ingredientes: cs_ingredientes`
   (limpiando anotaciones internas tipo “por confirmar”, “Validar… ”,
   “Presentación de inventario:”), en vez de la descripción larga de WordPress
   que suele venir copiada de sitios de marca. Desmarcarla vuelve al
   comportamiento anterior (opción `cs_ml_descripcion_propia`). Después de
   cambiarla hay que reenviar las descripciones para que se aplique.
9. La tabla **Estado de los productos** muestra, por SKU, el item de ML, el
   último estado (`creado`, `actualizado`, `error`, `error_descripcion`,
   `actualizado_descripcion`, …), la fecha y el detalle del error.
10. En **1. Estado** está **Última conciliación** (fecha, hace cuántos minutos,
   origen `wp-cron`/`panel` y cuántos productos/cambios/errores/pedidos
   revisó): si está en
   `wp-cron` cada ~15 min, WP-Cron está funcionando; si sólo dice `panel`, el
   cron no corre. Se guarda en la opción `cs_ml_ultima_conciliacion` que
   escribe `cs_ml_sincronizar_todo()`.
11. **Publicar en el catálogo de MercadoLibre** (para ítems finalizados por
   “los datos del producto no coinciden con el producto original”):
   - *Buscar catálogo ML por GTIN*: consulta
     `GET /products/search?site_id=MLC&q=<GTIN>` para los SKU del campo y
     muestra los `catalog_product_id` candidatos.
   - *Asignar catálogo*: guarda el `catalog_product_id` en el postmeta
     `_cs_ml_catalog_product_id` del (único) SKU del campo; vacío = borrarlo.
     Con catálogo asignado el payload envía `catalog_product_id`, y
     `family_name`, `category_id` y `pictures` **del propio catálogo**
     (`cs_ml_info_catalogo()`: nombre del catálogo —recortado a 60—, categoría
     vía domain_discovery y fotos oficiales), sin `attributes`: ML rechaza el
     body si faltan `family_name`/`category_id` y finaliza la publicación con
     “los datos del producto no coinciden con el producto original” si se
     envían los propios. Flujo: asignar → *Olvidar ítem ML* (si el ítem
     anterior está finalizado) → *Publicar*.
     Ojo: si el `family_name` del catálogo supera 60 caracteres se usa su
     `name`; y si el único catálogo que devuelve la búsqueda por GTIN no
     corresponde al producto, no conviene asignarlo.
12. **Publicaciones verificadas en MercadoLibre** (“Verifica el producto para
   competir”, aviso `catalog_forewarning`): la verificación se hace en ML, no
   en el panel; nuestro `PUT` de actualización no envía `catalog_product_id`,
   así que el botón *Asignar catálogo* no verifica nada (solo aplica al crear
   una publicación nueva). Al verificar, el ítem pasa a `catalog_listing = true`:
   título, atributos, fotos y descripción los define el catálogo.
   `cs_ml_item_info_catalogo()` lo detecta (`GET /items/{id}`, cache 5 min) y:
   - *Publicar / actualizar* manda **solo `price` y `available_quantity`**
     (sin `pictures`/`attributes`), no reenvía la descripción y guarda el
     `_cs_ml_catalog_product_id` en el producto;
   - *Reenviar descripción* responde `estado: catalogo` sin llamar a ML.
   La sincronización automática (`cs_ml_sincronizar_producto`) ya solo envía
   precio, stock y `status`, así que funciona igual en ítems de catálogo. El
   `_cs_ml_item_id` no cambia al verificar.

Detalles técnicos:

- Cada producto se procesa en una llamada AJAX aparte (`wp_ajax_cs_ml_procesar`,
  con nonce y `manage_options`), con 300 ms de pausa entre productos para
  respetar el límite de llamadas de MercadoLibre; hay barra de avance, salida
  línea por línea y botón **Detener**. Así no se topa con el `max_execution_time`
  del hosting. Recargar la página refresca la tabla de estado.
- **Descripción en texto plano**: MercadoLibre rechaza el campo `plain_text` si
  detecta HTML (`item.description.type.invalid`, "The description must be in
  plain text") y el ítem queda creado igual, marcado como `error_descripcion`.
  `cs_ml_html_a_texto()` ahora decodifica entidades **antes** de quitar las
  etiquetas y repite el proceso (para `&lt;p&gt;` → `<p>` → texto), normaliza
  CRLF, elimina caracteres de control/invisibles, quita `<`/`>` residuales y
  también enlaces (`http://`, `www.`) y correos, **normaliza ligaduras
  tipográficas** (NFKC: `ﬁ` U+FB01 → `fi`, típicas al copiar de PDF/web) y corta
  a 10.000 caracteres. Si pasa, se corrige con **Reenviar descripción** o con
  **Publicar / actualizar catálogo** (idempotente por `_cs_ml_item_id`).
- Cuando ML rechaza la descripción, la respuesta suele traer
  `"references": ["plain_text[324]"]` con la posición del problema: el panel la
  muestra (`posicion`, `caracter`, `urls`), además del estado del ítem, la
  respuesta cruda y los primeros/últimos caracteres del texto.
- El webhook sigue siendo `POST /wp-json/cs/v1/mercadolibre` y el cron de
  conciliación (`cs_ml_sincronizar_evento`, cada 15 min) se programa solo en
  `init`; ambos ya venían en el tema.
- Probado en local contra la cuenta real: validar 10 SKU seguidos (todos válidos,
  sólo advertencias no bloqueantes), publicar un producto (creó el ítem; se
  cerró el de prueba después), *Sincronizar* y el retorno del callback OAuth con
  un `code` inválido (redirige al panel con el error de MercadoLibre). El
  conversor de descripción se probó con HTML simple, entidades escapadas,
  CRLF, caracteres invisibles y `<`/`>` sueltos; el reenvío se probó con un ítem
  inexistente (devuelve el error de ML y el diagnóstico).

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

`validar` considera **válido** un producto cuando MercadoLibre responde 400 solo
con advertencias (`type: warning`), que es lo habitual (por ejemplo
`shipping.lost_me1_by_user` o `item.shipping.mandatory_free_shipping`): esas
advertencias no impiden publicar. Solo los `type: error` marcan el producto como
inválido.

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
| Post solar | `MLC392402` | Post Solar |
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
| — | `UNITS_PER_PACK` | Siempre `1` (los ítems son unidad individual) |
| SKU | `SELLER_SKU` | Además va en `seller_custom_field` |
| GTIN (`_global_unique_id` / `_gtin`) | `GTIN` | Obligatorio en la práctica: se carga con `cargar-gtin.php` |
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

El nombre para MercadoLibre se envía en `family_name` (recortado a 60
caracteres): la API dejó de aceptar `title` en la creación. La descripción se
envía en texto plano (sin HTML) vía `/items/{id}/description`.

### Publicación con catálogo de MercadoLibre (opcional)

Si el producto ya existe en el catálogo de MercadoLibre, se puede publicar
asociándolo a ese producto de catálogo en vez de mandar atributos a mano:

- Se fija el postmeta `_cs_ml_catalog_product_id` con el id de catálogo
  (`MLC…`).
- En ese caso el payload envía `catalog_product_id` y **no** envía `attributes`
  (los hereda del catálogo). Tampoco exige `GTIN`.
- El script también busca candidatos en `/products/search` y muestra el
  sugerido en los avisos, pero **no** asocia automáticamente: la coincidencia por
  nombre tiene falsos positivos (por ejemplo, un limpiador aparece como agua
  micelar). Si no hay GTIN ni catálogo confirmado, el producto no se puede
  publicar.

## Consideraciones y avisos frecuentes

- **Marca sin ID**: MercadoLibre exige `BRAND` del catálogo en varias
  categorías. Avène y Uriage no aparecen en la lista de valores de
  `MLC392400`, y Eucerin/Avène no están en la de `MLC392452`; el script los
  envía como texto y `/items/validate` confirma si se aceptan (con GTIN,
  `/items/validate` los acepta).
- **GTIN**: obligatorio para publicar. Se carga con `cargar-gtin.php` desde
  `datos/mercadolibre-gtin.csv`. Sin GTIN ni `catalog_product_id` el producto
  queda con el aviso "sin GTIN" y no se puede publicar.
- **Stock 1**: con `available_quantity` en 0 o 1 el ítem se pausa al venderse.
  `mapa` avisa cuando el stock es 0.
- **Imágenes**: deben ser URLs públicas (`https://www.clinicalskin.cl/...`). En
  local apuntan a `localhost:8080` y el script lo advierte.
- **Precio mínimo**: 1.100 CLP (todos los productos están sobre el mínimo).
- **Comisión**: publicar no tiene costo fijo; MercadoLibre cobra comisión por
  venta según el tipo de publicación (`gold_special` / `gold_pro`).
- **Envío**: la cuenta no tiene configurado el modo de envío `me1`
  (`shipping.lost_me1_by_user`) y varios productos activan
  `item.shipping.mandatory_free_shipping` (envío gratis obligatorio según
  precio). Son advertencias de configuración de la cuenta, no errores del
  producto; conviene revisar los envíos en el panel de MercadoLibre antes de
  publicar.
- **`/items/validate`**: usar siempre antes de publicar en lote; no crea nada y
  devuelve los errores exactos por atributo. El script considera válido un
  producto cuando la respuesta 400 solo trae `warning`.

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
