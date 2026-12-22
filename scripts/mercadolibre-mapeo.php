<?php
/**
 * Shim del mapeo de MercadoLibre.
 *
 * La implementación vive en el tema
 * (theme/clinicalskin/includes/mercadolibre-mapeo.php) para que también la use
 * el panel de administración en producción. Los scripts de scripts/ la cargan
 * a través de este archivo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cs_ml_mapeo = '';
if ( function_exists( 'get_theme_file_path' ) ) {
	$cs_ml_mapeo = get_theme_file_path( 'includes/mercadolibre-mapeo.php' );
}
if ( '' === $cs_ml_mapeo || ! file_exists( $cs_ml_mapeo ) ) {
	$cs_ml_mapeo = WP_CONTENT_DIR . '/themes/clinicalskin/includes/mercadolibre-mapeo.php';
}
if ( ! file_exists( $cs_ml_mapeo ) ) {
	echo "ERROR: falta theme/clinicalskin/includes/mercadolibre-mapeo.php\n";
	exit( 1 );
}

require_once __DIR__ . '/mercadolibre-lib.php';
require_once $cs_ml_mapeo;
