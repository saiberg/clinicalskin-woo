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
 * El id del ítem se guarda en el postmeta _cs_ml_item_id del producto.
 * Requiere autorización previa: ver mercadolibre-oauth.php y docs/mercadolibre.md.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/mercadolibre-lib.php';
require_once __DIR__ . '/mercadolibre-mapeo.php';

ini_set( 'memory_limit', '512M' );

$cs_args   = isset( $args ) && is_array( $args ) ? $args : array();
$accion    = 'mapa';
$sku_filtro = '';
$lote      = 0;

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
	$ids = wc_get_products(
		array(
			'limit'   => -1,
			'return'  => 'ids',
			'status'  => 'publish',
			'orderby' => 'ID',
			'order'   => 'ASC',
		)
	);
	$ids = array_map( 'intval', (array) $ids );
	if ( $lote > 0 ) {
		$ids = array_slice( $ids, 0, $lote );
	}
}

if ( empty( $ids ) ) {
	echo "No hay productos para procesar.\n";
	return;
}

/* ---------- modo mapa ---------- */

if ( 'mapa' === $accion ) {
	$resumen = array();
	$errores = 0;

	printf( "%-14s | %-7s | %-30s | %-5s | %s\n", 'SKU', 'MODO', 'CATEGORIA ML', 'ATTRS', 'AVISOS' );
	echo str_repeat( '-', 110 ) . "\n";

	foreach ( $ids as $pid ) {
		$producto = wc_get_product( $pid );
		if ( ! $producto ) {
			continue;
		}
		$item    = cs_ml_construir_item( $producto );
		$cat_id  = $item['categoria']['id'];
		$origen  = $item['categoria']['origen'];
		$attrs   = isset( $item['payload']['attributes'] ) ? count( $item['payload']['attributes'] ) : 0;
		$avisos  = implode( '; ', $item['avisos'] );

		if ( '' === $cat_id ) {
			$errores++;
		} else {
			if ( ! isset( $resumen[ $cat_id ] ) ) {
				$resumen[ $cat_id ] = 0;
			}
			$resumen[ $cat_id ]++;
		}

		printf(
			"%-14s | %-7s | %-30s | %-5d | %s\n",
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

/* ---------- helpers de publicación ---------- */

$cs_ml_guardar_estado = function ( $producto, $item_id, $estado, $error = '', $payload = array() ) {
	if ( $item_id ) {
		update_post_meta( $producto->get_id(), '_cs_ml_item_id', (string) $item_id );
	}
	if ( in_array( $estado, array( 'creado', 'actualizado' ), true ) && ! empty( $payload ) ) {
		update_post_meta( $producto->get_id(), '_cs_ml_synced_price', (int) $payload['price'] );
		update_post_meta( $producto->get_id(), '_cs_ml_synced_stock', (int) $payload['available_quantity'] );
		update_post_meta( $producto->get_id(), '_cs_ml_synced_at', gmdate( 'c' ) );
		if ( (int) $payload['available_quantity'] <= 0 ) {
			update_post_meta( $producto->get_id(), '_cs_ml_pausado_por_stock', '1' );
		} else {
			delete_post_meta( $producto->get_id(), '_cs_ml_pausado_por_stock' );
		}
	}
	update_post_meta( $producto->get_id(), '_cs_ml_status', (string) $estado );
	update_post_meta( $producto->get_id(), '_cs_ml_error', (string) $error );
	update_post_meta( $producto->get_id(), '_cs_ml_actualizado', gmdate( 'c' ) );
};

$cs_ml_guardar_descripcion = function ( $item_id, $descripcion, $crear ) {
	if ( '' === trim( (string) $descripcion ) ) {
		return array( 'codigo' => 200, 'datos' => null, 'error' => '' );
	}
	$ruta = '/items/' . rawurlencode( $item_id ) . '/description';
	$body = array( 'plain_text' => $descripcion );
	return cs_ml_http( $crear ? 'POST' : 'PUT', $ruta, $body );
};

/* ---------- modo validar / publicar ---------- */

$creados       = 0;
$actualizados  = 0;
$validados_ok  = 0;
$fallidos      = 0;

foreach ( $ids as $pid ) {
	$producto = wc_get_product( $pid );
	if ( ! $producto ) {
		continue;
	}

	$sku  = (string) $producto->get_sku();
	$item = cs_ml_construir_item( $producto );

	if ( empty( $item['payload'] ) ) {
		$fallidos++;
		echo "[{$sku}] SIN CATEGORIA ML: " . implode( '; ', $item['avisos'] ) . "\n";
		continue;
	}

	if ( 'validar' === $accion ) {
		$resp = cs_ml_http( 'POST', '/items/validate', $item['payload'] );
		if ( cs_ml_es_ok( $resp ) ) {
			$validados_ok++;
			echo "[{$sku}] VALIDO (" . $item['categoria']['id'] . ', ' . count( $item['payload']['attributes'] ) . " atributos)\n";
			if ( $item['avisos'] ) {
				echo '    avisos: ' . implode( '; ', $item['avisos'] ) . "\n";
			}
		} else {
			$fallidos++;
			echo "[{$sku}] INVALIDO (" . $resp['codigo'] . "): " . cs_ml_errores_texto( $resp ) . "\n";
			if ( $item['avisos'] ) {
				echo '    avisos: ' . implode( '; ', $item['avisos'] ) . "\n";
			}
		}
		continue;
	}

	/* publicar: el id de ítem de ML es alfanumérico (ej. MLC1234567890). */
	$item_id = trim( (string) get_post_meta( $producto->get_id(), '_cs_ml_item_id', true ) );

	if ( '' !== $item_id ) {
		$cuerpo = array(
			'title'              => $item['payload']['title'],
			'price'              => $item['payload']['price'],
			'available_quantity' => $item['payload']['available_quantity'],
			'attributes'         => $item['payload']['attributes'],
			'pictures'           => $item['payload']['pictures'],
		);
		$resp = cs_ml_http( 'PUT', '/items/' . $item_id, $cuerpo );
		if ( ! cs_ml_es_ok( $resp ) ) {
			$fallidos++;
			$error = cs_ml_errores_texto( $resp );
			$cs_ml_guardar_estado( $producto, $item_id, 'error', $error );
			echo "[{$sku}] ERROR actualizando item {$item_id}: {$error}\n";
			continue;
		}

		$desc = $cs_ml_guardar_descripcion( $item_id, $item['descripcion'], false );
		if ( ! cs_ml_es_ok( $desc ) ) {
			$error = cs_ml_errores_texto( $desc );
			$cs_ml_guardar_estado( $producto, $item_id, 'error_descripcion', $error );
			echo "[{$sku}] item {$item_id} actualizado, pero fallo la descripcion: {$error}\n";
			continue;
		}

		$actualizados++;
		$cs_ml_guardar_estado( $producto, $item_id, 'actualizado', '', $item['payload'] );
		echo "[{$sku}] ACTUALIZADO item {$item_id}\n";
		continue;
	}

	$resp = cs_ml_http( 'POST', '/items', $item['payload'] );
	if ( ! cs_ml_es_ok( $resp ) || empty( $resp['datos']['id'] ) ) {
		$fallidos++;
		$error = cs_ml_errores_texto( $resp );
		$cs_ml_guardar_estado( $producto, 0, 'error', $error );
		echo "[{$sku}] ERROR creando item: {$error}\n";
		if ( $item['avisos'] ) {
			echo '    avisos: ' . implode( '; ', $item['avisos'] ) . "\n";
		}
		continue;
	}

	$nuevo_id = (string) $resp['datos']['id'];
	$desc     = $cs_ml_guardar_descripcion( $nuevo_id, $item['descripcion'], true );
	if ( ! cs_ml_es_ok( $desc ) ) {
		$error = cs_ml_errores_texto( $desc );
		$cs_ml_guardar_estado( $producto, $nuevo_id, 'error_descripcion', $error );
		echo "[{$sku}] item {$nuevo_id} creado, pero fallo la descripcion: {$error}\n";
		continue;
	}

	$creados++;
	$cs_ml_guardar_estado( $producto, $nuevo_id, 'creado', '', $item['payload'] );
	echo "[{$sku}] CREADO item {$nuevo_id}\n";
}

if ( 'validar' === $accion ) {
	echo "\nVálidos: {$validados_ok} | Inválidos: {$fallidos}\n";
} else {
	echo "\nCreados: {$creados} | Actualizados: {$actualizados} | Fallidos: {$fallidos}\n";
}
