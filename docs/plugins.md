# Plugins de producción

Este archivo es la referencia para reconstruir la tienda en un entorno nuevo.
Los plugins no se versionan en el repo: se instalan desde su origen.

## Activos

| Plugin | Rol | Origen |
|---|---|---|
| **WooCommerce** | Tienda, catálogo, carrito, checkout, pedidos | wordpress.org |
| **Transbank Webpay Plus (REST)** | Pago con tarjeta en Chile | Repositorio oficial de Transbank (`transbankdevelopers`) |
| **BlueX for WooCommerce** | Cotización y despacho de envíos | Sitio del proveedor BlueX |

Versiones locales: WooCommerce 11.3.2. En producción: WordPress 7.2,
WooCommerce 11.1.3 y Transbank 1.14.0. Antes de actualizar, revisar
WooCommerce → Estado → Plantillas por si alguna plantilla del tema quedó
desactualizada.

## Instalación en un entorno nuevo

```powershell
# El entorno docker ya trae WP-CLI en el servicio `cli`
docker compose run --rm -T cli wp plugin install woocommerce --activate
docker compose run --rm -T cli wp plugin install woocommerce-transbank --activate
# BlueX: descargar el zip desde el proveedor y subirlo en Plugins > Añadir nuevo
docker compose run --rm -T cli wp plugin install woocommerce-transbank --activate
docker compose run --rm -T cli wp language plugin install woocommerce es_CL
```

El paquete de Transbank en wordpress.org se llama `woocommerce-transbank`;
si el proveedor entrega un ZIP propio, se instala igual desde el panel.

## Configuración que no está en el repo

- Credenciales de Webpay (código de comercio y API key): gestor de contraseñas.
- Credenciales de BlueX (usuario/token): gestor de contraseñas.
- Datos del remitente y tarifas: se configuran en WooCommerce → Envíos.
- App de MercadoLibre (client_id, client_secret, redirect_uri y tokens OAuth):
  gestor de contraseñas; ver [mercadolibre.md](mercadolibre.md).

## MercadoLibre (publicación de catálogo)

No es un plugin: la publicación y la sincronización de stock con MercadoLibre
Chile se hacen con scripts de WP-CLI
([scripts/mercadolibre-lib.php](../scripts/mercadolibre-lib.php),
[scripts/mercadolibre-mapeo.php](../scripts/mercadolibre-mapeo.php),
[scripts/mercadolibre-oauth.php](../scripts/mercadolibre-oauth.php),
[scripts/publicar-mercadolibre.php](../scripts/publicar-mercadolibre.php) y
[scripts/sincronizar-mercadolibre.php](../scripts/sincronizar-mercadolibre.php))
más el módulo del tema
[theme/clinicalskin/includes/mercadolibre.php](../theme/clinicalskin/includes/mercadolibre.php)
(hooks de pedidos, webhook `POST /wp-json/cs/v1/mercadolibre` y WP-Cron).
Guía completa en [mercadolibre.md](mercadolibre.md).

## Retirados

- **Chilexpress Oficial** y **Despacho vía Starken Pro**: ya no se usan. Sus
  parches y scripts de diagnóstico se eliminaron del repositorio.
- Khipu y Mercado Pago siguen registrados en el tema pero inactivos.

## Parches propios

No hay parches de plugins en este repo. Si en el futuro se modifica un plugin,
guardarlo en `parches/<plugin>/` con un README que indique el archivo, el
arreglo y cómo reaplicarlo después de cada actualización.
