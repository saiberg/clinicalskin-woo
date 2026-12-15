<?php
/**
 * Shim de la librería de MercadoLibre.
 *
 * La implementación vive en el tema (theme/clinicalskin/includes/mercadolibre.php)
 * para que los hooks, el webhook y el cron también corran en producción.
 * Los scripts de scripts/ la cargan a través de este archivo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cs_ml_include = '';
if ( function_exists( 'get_theme_file_path' ) ) {
	$cs_ml_include = get_theme_file_path( 'includes/mercadolibre.php' );
}
if ( '' === $cs_ml_include || ! file_exists( $cs_ml_include ) ) {
	$cs_ml_include = WP_CONTENT_DIR . '/themes/clinicalskin/includes/mercadolibre.php';
}
if ( ! file_exists( $cs_ml_include ) ) {
	echo "ERROR: falta theme/clinicalskin/includes/mercadolibre.php\n";
	exit( 1 );
}

require_once $cs_ml_include;