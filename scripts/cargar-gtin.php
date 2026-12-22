<?php
/**
 * Carga los códigos de barras (GTIN/EAN/UPC) en los productos de WooCommerce.
 *
 * Lee datos/mercadolibre-gtin.csv (columnas SKU y GTIN) y guarda el código en
 * _global_unique_id (WooCommerce 8.1+) y _gtin. Es idempotente: se puede
 * ejecutar de nuevo cuando se corrijan códigos.
 *
 * MercadoLibre exige GTIN para publicar; el mapeo (mercadolibre-mapeo.php) lo
 * toma de _global_unique_id.
 *
 * Uso (desde la raíz del repo, con Docker levantado):
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/cargar-gtin.php
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/cargar-gtin.php archivo=/ruta/otro.csv
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/cargar-gtin.php seco=1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cs_args = isset( $args ) && is_array( $args ) ? $args : array();
$archivo = '/tmp/cs-datos/mercadolibre-gtin.csv';
$seco    = false;

foreach ( $cs_args as $arg ) {
	$arg = (string) $arg;
	if ( 0 === strpos( $arg, 'archivo=' ) ) {
		$archivo = substr( $arg, 8 );
	} elseif ( 'seco=1' === $arg ) {
		$seco = true;
	}
}

if ( ! is_readable( $archivo ) ) {
	echo "ERROR: no se lee {$archivo}\n";
	return;
}

$handle = fopen( $archivo, 'r' );
if ( ! $handle ) {
	echo "ERROR: no se abre {$archivo}\n";
	return;
}

$cabecera = fgetcsv( $handle );
if ( ! is_array( $cabecera ) ) {
	echo "ERROR: CSV vacío\n";
	fclose( $handle );
	return;
}
$cabecera = array_map(
	function ( $c ) {
		return strtoupper( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $c ) ) );
	},
	$cabecera
);
$col_sku  = array_search( 'SKU', $cabecera, true );
$col_gtin = array_search( 'GTIN', $cabecera, true );
if ( false === $col_sku || false === $col_gtin ) {
	echo "ERROR: el CSV debe tener las columnas SKU y GTIN\n";
	fclose( $handle );
	return;
}

/** Valida el dígito verificador de EAN/UPC (GTIN-8/12/13/14). */
function cs_gtin_valido( $gtin ) {
	$gtin = (string) $gtin;
	if ( ! preg_match( '/^\d{8,14}$/', $gtin ) ) {
		return false;
	}
	$digitos = array_map( 'intval', str_split( $gtin ) );
	$check   = array_pop( $digitos );
	$suma    = 0;
	$pos     = 1;
	for ( $i = count( $digitos ) - 1; $i >= 0; $i-- ) {
		$suma += $digitos[ $i ] * ( 1 === $pos % 2 ? 3 : 1 );
		$pos++;
	}
	return ( 10 - ( $suma % 10 ) ) % 10 === $check;
}

$asignados = 0;
$omitidos  = 0;
$errores   = 0;
$total     = 0;

while ( ( $fila = fgetcsv( $handle ) ) !== false ) {
	if ( null === $fila || ( 1 === count( $fila ) && '' === trim( (string) $fila[0] ) ) ) {
		continue;
	}
	$total++;
	$sku  = trim( (string) ( $fila[ $col_sku ] ?? '' ) );
	$gtin = preg_replace( '/\s+/', '', (string) ( $fila[ $col_gtin ] ?? '' ) );

	if ( '' === $sku || '' === $gtin ) {
		$omitidos++;
		continue;
	}

	$pid = wc_get_product_id_by_sku( $sku );
	if ( ! $pid ) {
		echo "SKU no encontrado en WooCommerce: {$sku}\n";
		$errores++;
		continue;
	}

	if ( ! cs_gtin_valido( $gtin ) ) {
		echo "GTIN inválido para {$sku}: {$gtin}\n";
		$errores++;
		continue;
	}

	if ( $seco ) {
		echo "[seco] {$sku} => {$gtin}\n";
		$asignados++;
		continue;
	}

	$producto = wc_get_product( $pid );
	if ( ! $producto ) {
		$errores++;
		continue;
	}
	if ( method_exists( $producto, 'set_global_unique_id' ) ) {
		$producto->set_global_unique_id( $gtin );
	}
	update_post_meta( $pid, '_gtin', $gtin );
	$producto->save();
	$asignados++;
}

fclose( $handle );

echo "Filas: {$total} | GTIN asignados: {$asignados} | Sin GTIN: {$omitidos} | Errores: {$errores}\n";
