<?php
/**
 * Mapeo y publicación del catálogo de WooCommerce en MercadoLibre Chile (site MLC).
 *
 * Uso (desde la raíz del repo):
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php mapa
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php validar
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/publicar-mercadolibre.php publicar
 *
 * Opcionales (argumentos posicionales):
 *   sku=CS-WEB-005   procesa solo ese SKU
 *   lote=10          procesa como máximo N productos
 *
 * Modos:
 *   mapa      (por defecto) solo muestra el mapeo local, sin llamar a la API de escritura.
 *   validar   llama a POST /items/validate con cada producto (no crea nada).
 *   publicar  crea ítems nuevos (POST /items) y actualiza los ya creados (PUT /items/{id}).
 *
 * La lógica vive en el tema (includes/mercadolibre-publicar.php) para compartirla
 * con el panel de administración, que es la vía de producción (allá no hay WP-CLI).
 *
 * El id del ítem se guarda en el postmeta _cs_ml_item_id del producto.
 * Requiere autorización previa: ver mercadolibre-oauth.php y docs/mercadolibre.md.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/mercadolibre-lib.php';
require_once __DIR__ . '/mercadolibre-mapeo.php';

$cs_ml_publicar = get_theme_file_path( 'includes/mercadolibre-publicar.php' );
if ( ! is_readable( $cs_ml_publicar ) ) {
	echo "ERROR: falta theme/clinicalskin/includes/mercadolibre-publicar.php\n";
	return;
}
require_once $cs_ml_publicar;

ini_set( 'memory_limit', '512M' );

$cs_args    = isset( $args ) && is_array( $args ) ? $args : array();
$accion     = 'mapa';
$sku_filtro = '';
$lote       = 0;

foreach ( $cs_args as $arg ) {
	$arg = (string) $arg;
	if ( in_array( $arg, array( 'mapa', 'validar', 'publicar' ), true ) ) {
		$accion = $arg;
	} elseif ( 0 === strpos( $arg, 'sku=' ) ) {
		$sku_filtro = trim( substr( $arg, 4 ) );
	} elseif ( 0 === strpos( $arg, 'lote=' ) ) {
		$lote = max( 0, (int) substr( $arg, 5 ) );
	}
}

/* ---------- productos a procesar (por ID para no cargar todo en memoria) ---------- */

if ( '' !== $sku_filtro ) {
	$pid = wc_get_product_id_by_sku( $sku_filtro );
	if ( ! $pid ) {
		echo 'ERROR: no existe un producto con SKU ' . $sku_filtro . "\n";
		return;
	}
	$ids = array( (int) $pid );
} else {
	$ids = cs_ml_productos_publicados( $lote );
}

if ( empty( $ids ) ) {
	echo "No hay productos para procesar.\n";
	return;
}

/* ---------- modo mapa ---------- */

if ( 'mapa' === $accion ) {
	$resumen = array();
	$errores = 0;

	printf( "%-14s | %-7s | %-34s | %-5s | %s\n", 'SKU', 'MODO', 'CATEGORIA ML', 'ATTRS', 'AVISOS' );
	echo str_repeat( '-', 110 ) . "\n";

	foreach ( $ids as $pid ) {
		$producto = wc_get_product( $pid );
		if ( ! $producto ) {
			continue;
		}
		$item   = cs_ml_construir_item( $producto );
		$cat_id = $item['categoria']['id'];
		$origen = $item['categoria']['origen'];
		$attrs  = isset( $item['payload']['attributes'] ) ? count( $item['payload']['attributes'] ) : 0;
		$avisos = implode( '; ', $item['avisos'] );

		if ( '' === $cat_id ) {
			$errores++;
		} else {
			if ( ! isset( $resumen[ $cat_id ] ) ) {
				$resumen[ $cat_id ] = 0;
			}
			$resumen[ $cat_id ]++;
		}

		printf(
			"%-14s | %-7s | %-34s | %-5d | %s\n",
			(string) $producto->get_sku(),
			$origen,
			$cat_id ? $cat_id . ' ' . cs_ml_categoria_nombre( $cat_id ) : '(sin categoría)',
			$attrs,
			$avisos
		);
	}

	echo "\nResumen por categoría ML:\n";
	foreach ( $resumen as $cat_id => $n ) {
		echo '  ' . $cat_id . ' ' . cs_ml_categoria_nombre( $cat_id ) . ': ' . $n . "\n";
	}
	echo 'Productos sin categoría: ' . $errores . "\n";
	return;
}

/* ---------- modo validar / publicar ---------- */

$creados      = 0;
$actualizados = 0;
$validados_ok = 0;
$fallidos     = 0;

foreach ( $ids as $pid ) {
	$producto = wc_get_product( $pid );
	if ( ! $producto ) {
		continue;
	}

	$sku = (string) $producto->get_sku();

	if ( 'validar' === $accion ) {
		$r = cs_ml_validar_producto( $producto );
		if ( $r['ok'] ) {
			$validados_ok++;
			echo "[{$sku}] VALIDO (" . $r['categoria'] . ', ' . $r['attrs'] . " atributos)\n";
			if ( '' !== $r['advertencias'] ) {
				echo '    advertencias ML: ' . $r['advertencias'] . "\n";
			}
		} else {
			$fallidos++;
			echo "[{$sku}] INVALIDO: " . $r['mensaje'] . "\n";
		}
		if ( $r['avisos'] ) {
			echo '    avisos: ' . implode( '; ', $r['avisos'] ) . "\n";
		}
		continue;
	}

	$r = cs_ml_publicar_producto( $producto );
	switch ( $r['estado'] ) {
		case 'creado':
			$creados++;
			echo "[{$sku}] CREADO item {$r['item_id']}\n";
			break;
		case 'actualizado':
			$actualizados++;
			echo "[{$sku}] ACTUALIZADO item {$r['item_id']}\n";
			break;
		default:
			$fallidos++;
			echo "[{$sku}] ERROR ({$r['estado']}): {$r['mensaje']}\n";
	}
	if ( ! $r['ok'] && $r['avisos'] ) {
		echo '    avisos: ' . implode( '; ', $r['avisos'] ) . "\n";
	}
}

if ( 'validar' === $accion ) {
	echo "\nVálidos: {$validados_ok} | Inválidos: {$fallidos}\n";
} else {
	echo "\nCreados: {$creados} | Actualizados: {$actualizados} | Fallidos: {$fallidos}\n";
}
