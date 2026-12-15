<?php
/**
 * Plantilla de wp-config.php para el entorno Docker.
 *
 * El wp-config.php real vive dentro del volumen `wp_data` (no se versiona)
 * porque contiene credenciales. Las de producción (Webpay, BlueX, correo)
 * están en el gestor de contraseñas del proyecto, no en este repo.
 *
 * Copiar como wp-config.php solo si se reconstruye el volumen desde cero:
 *   docker compose cp wp-config.example.php wordpress:/var/www/html/wp-config.php
 */

define( 'DB_NAME', 'wordpress' );
define( 'DB_USER', 'wp' );
define( 'DB_PASSWORD', 'wp_clinical' );
define( 'DB_HOST', 'db:3306' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'AUTH_KEY',         'cambiar-por-cadena-aleatoria' );
define( 'SECURE_AUTH_KEY',  'cambiar-por-cadena-aleatoria' );
define( 'LOGGED_IN_KEY',    'cambiar-por-cadena-aleatoria' );
define( 'NONCE_KEY',        'cambiar-por-cadena-aleatoria' );
define( 'AUTH_SALT',        'cambiar-por-cadena-aleatoria' );
define( 'SECURE_AUTH_SALT', 'cambiar-por-cadena-aleatoria' );
define( 'LOGGED_IN_SALT',   'cambiar-por-cadena-aleatoria' );
define( 'NONCE_SALT',       'cambiar-por-cadena-aleatoria' );

$table_prefix = 'wp_';

define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );

/* MercadoLibre (opcional): si se definen aquí tienen prioridad sobre wp_options.
 * Ver docs/mercadolibre.md. No versionar valores reales.
 * define( 'CS_ML_CLIENT_ID', '' );
 * define( 'CS_ML_CLIENT_SECRET', '' );
 * define( 'CS_ML_REDIRECT_URI', '' );
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __FILE__ ) . '/' );
}

require_once ABSPATH . 'wp-settings.php';
