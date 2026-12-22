# Clinical Skin — WordPress + WooCommerce

Sitio de dermocosmética con tienda, diagnóstico de piel interactivo, rutina personalizada, carrito, checkout y envíos. El tema `clinicalskin` sirve como puente entre el sitio estático original (montado en `/static`) y WordPress/WooCommerce.

## Estructura principal

- `theme/clinicalskin/` — tema puente de WordPress.
- `theme/clinicalskin/css/woo.css` — estilos de tienda, ficha, carrito, checkout, confirmación y correo.
- `theme/clinicalskin/functions.php` — lógica principal, catálogo, filtros, correos, estado “Enviado”.
- `theme/clinicalskin/pagos.php` — métodos de pago (Webpay, Khipu, Mercado Pago).
- `theme/clinicalskin/envios.php` — lógica de envíos.
- `theme/clinicalskin/woocommerce/` — plantillas sobrescritas.
- `theme/clinicalskin/woocommerce/emails/` — plantillas HTML y de texto para correos transaccionales.
- `theme/clinicalskin/includes/` — clase de correo personalizada para pedidos enviados.
- `scripts/exportar-hosting.ps1` — exporta `base.sql`, `site.tar.gz` y `wordpress.zip`.
- `scripts/instalar-entorno.ps1` — reconstruye el entorno local (WordPress, WooCommerce, catálogo, cupón y envíos de prueba).
- `datos/catalogo.csv` — foto del catálogo actual exportada desde WooCommerce.
- `wp-config.example.php` — plantilla de configuración sin credenciales.
- `docs/recuperacion.md` — cómo levantar todo desde cero si se pierde el equipo.
- `docs/plugins.md` — plugins de producción y cómo instalarlos.
- `docs/diagnostico-test-piel.md` — diagnóstico y plan del Test Digital de Piel (fases 0-8).
- `docs/test-piel-funcionamiento.md` — documentación técnica y funcional del test.
- `docs/plugins-servicios-costos.md` — plugins, servicios y costos recurrentes.
- `docs/mercadolibre.md` — publicación del catálogo en MercadoLibre Chile (scripts WP-CLI, mapas y credenciales).
- `docs/logica-diagnostico.md` (en el sitio estático) — reglas del motor del test.

## Sitio estático original

El repo del sitio estático se clona en `C:\PROYECTOS\clinicalskin`. En el contenedor se monta completo en `/static` (de ahí el tema lee los `.html`) y sus carpetas `img`, `css` y `js` se montan además en la raíz, que es donde el navegador las pide. En producción los assets viven solo en la raíz y `/static` solo necesita los `.html`; ver `docs/recuperacion.md`. Contiene HTML, CSS, JS e imágenes del diseño original, además de los CSV del catálogo (`woocommerce/inventarioparaweb.csv`).

## Funciones clave

- Catálogo de 50 productos reales (42 importados + 8 nuevos ISDIN/Uriage).
- Filtros por marca y tipo, con reset visible.
- **Test Digital de Piel** (6 preguntas): 5 tipos de piel, 11 preocupaciones con
  selección múltiple, hábitos, indicadores documentados, rutinas básica y
  avanzada, catálogo en tiempo real y WhatsApp.
- Rutina completa con descuento automático al añadir 2 o más productos.
- Correos transaccionales con identidad visual de Clinical Skin.
- Estado manual de pedido **Enviado** y seguimiento en correos.
- Fondo mármol/floral en fichas, tienda, carrito, checkout, confirmación, contacto, filosofía, diagnóstico y resultado.
- Nombres de producto: se muestran en caja mixta (`Avène Agua Thermal 150 ML`) en catálogo, ficha, carrito, checkout y correos, sin modificar el nombre guardado en la base de datos (función `cs_nombre_visible()`).
- SEO técnico: meta description/Open Graph en ficha, tienda y categorías; schema Organization/WebSite, marca en Product y BreadcrumbList; noindex y exclusión de sitemap para páginas utilitarias; 301 de URLs duplicadas del sitio estático; texto introductorio único por categoría y `<title>` de ficha en caja mixta.

## Convenciones

- Los cambios de diseño se concentran en `css/woo.css` y `functions.php`.
- Las imágenes optimizadas para correo están en `img/` (`logo-email.jpg`, `email-header-clinicalskin.jpg`, `email-footer-clinicalskin.jpg`, `email-signature-clinicalskin.png`, `email-icons/`, `producto-fondo.jpg`).
- No se deben alterar el catálogo ni el stock.
- Las páginas Carrito y Checkout deben contener los shortcodes `[woocommerce_cart]` y `[woocommerce_checkout]`: así usan las plantillas clásicas de `theme/clinicalskin/woocommerce/`. Si se editan como bloques de Gutenberg, WooCommerce ignora ese diseño.
- No se deben regenerar paquetes ni la base de datos salvo que se solicite.
- Las comprobaciones deben ser focalizadas.

## Pendientes

- Configurar credenciales reales de Transbank Webpay en producción.
- Configurar las tarifas de BlueX en producción.
- SMTP y cuenta de correo real para remitente.
- Actualización manual de estados de pedido.

## Publicación

La guía de reconstrucción y publicación está en `docs/recuperacion.md`. El exportador genera los paquetes en `salida/`.