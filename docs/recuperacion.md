# Recuperación del entorno

Escenario: se pierde el notebook. Con los dos repositorios y un entorno Docker
se puede volver a tener el sitio funcionando.

## Repositorios

| Repo | Contenido |
|---|---|
| `clinicalskin-woo` (este) | Tema, scripts, plantillas, `docker-compose.yml`, catálogo de referencia |
| repo del sitio estático | HTML, CSS, JS e imágenes del diseño original (`C:\PROYECTOS\clinicalskin`) |

## Pasos

1. Instalar Docker Desktop y git.
2. Clonar ambos repos en las rutas que espera `docker-compose.yml`:
   - este repo en `C:\PROYECTOS\clinicalskin-woo`
   - el sitio estático en `C:\PROYECTOS\clinicalskin`
3. Levantar el entorno:

```powershell
cd C:\PROYECTOS\clinicalskin-woo
docker compose up -d
```

4. Reconstruir WordPress, plugins, categorías, catálogo, cupón y envíos de prueba:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\instalar-entorno.ps1
```

El script es idempotente: si WordPress ya está instalado no lo reinstala, y si el
catálogo ya existe lo actualiza. Para revisar qué haría sin escribir nada:

```powershell
.\scripts\instalar-entorno.ps1 -SoloVerificar
```

5. Entrar a `http://localhost:8080` y a `http://localhost:8080/wp-admin`.

## Qué se restaura y qué no

| Elemento | Origen tras la pérdida |
|---|---|
| Tema | Repo (`theme/clinicalskin`) |
| Sitio estático | Repo del sitio |
| Catálogo (42 productos, categorías y atributos) | `scripts/importar-catalogo-real.php` + `static/woocommerce/inventarioparaweb.csv` |
| Cupón `rutina` | `scripts/crear-cupon-rutina.php` |
| Envíos de prueba | `scripts/crear-envios-prueba.php` |
| Pedidos, usuarios y contenido editado en wp-admin | **No** están en el repo: vienen del respaldo del hosting |
| Imágenes subidas a mano (uploads) | Respaldo del hosting |
| Credenciales de Webpay/BlueX | Gestor de contraseñas |

`datos/catalogo.csv` es una foto del catálogo actual exportada desde WooCommerce;
sirve como referencia o para reimportar desde el panel de WooCommerce si el CSV
fuente cambiara.

## Publicar en producción (cPanel)

Subir solo lo que cambió en el tema (`functions.php`, `index.php`, `footer.php`,
`css/woo.css`, plantillas) a `wp-content/themes/clinicalskin/`, respetando rutas,
y purgar caché. Los cambios de base de datos (por ejemplo, dejar Carrito y
Checkout con los shortcodes `[woocommerce_cart]` y `[woocommerce_checkout]`) se
hacen desde wp-admin.

### Dónde vive cada cosa (sitio estático)

| Ruta en producción | Contenido |
|---|---|
| `/css/`, `/js/`, `/img/` | Assets públicos del sitio estático (el navegador los pide desde la raíz con `<base href="/">`) |
| `/static/*.html` | Páginas HTML originales que lee el tema (`cs_piezas()`); es lo único que necesita `/static` |
| `/wp-content/themes/clinicalskin/` | Tema puente |

`exportar-hosting.ps1` ya omite las copias de `img`, `css` y `js` dentro de
`/static` en el ZIP/TAR. Si en el hosting quedaron duplicadas en `/static`, se
pueden borrar (`/static/css`, `/static/js`, `/static/img`) sin afectar al sitio.
