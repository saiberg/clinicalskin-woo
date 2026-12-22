<?php
/**
 * Conciliación manual/forzada de stock entre WooCommerce y MercadoLibre Chile.
 *
 * Uso (desde la raíz del repo):
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php forzar
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php productos
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/sincronizar-mercadolibre.php pedidos
 *
 * Sin argumentos: productos (solo lo que cambió) + pedidos ML de las últimas 72 h.
 * "forzar": reenvía todos los productos aunque el cache diga que no cambiaron.
 * "productos": solo revisa productos con _cs_ml_item_id.
 * "pedidos": solo concilia pedidos ML (red de seguridad del webhook).
 *
 * La lógica vive en theme/clinicalskin/includes/mercadolibre.php (vía mercadolibre-lib.php).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

ini_set( 'memory_limit', '512M' );

require_once __DIR__ . '/mercadolibre-lib.php';

$cs_args = isset( $args ) && is_array( $args ) ? $args : array();
$forzar  = in_array( 'forzar', $cs_args, true );

if ( in_array( 'pedidos', $cs_args, true ) ) {
	echo 'Pedidos ML aplicados: ' . cs_ml_reconciliar_pedidos_ml( 72 ) . "\n";
	return;
}

if ( in_array( 'productos', $cs_args, true ) ) {
	$ids = get_posts(
		array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => '_cs_ml_item_id',
			'no_found_rows'  => true,
		)
	);
	$cambios = 0;
	$errores = 0;
	foreach ( $ids as $id ) {
		$r = cs_ml_sincronizar_producto( (int) $id, $forzar );
		if ( ! empty( $r['ok'] ) ) {
			if ( 'actualizado' === $r['motivo'] ) {
				$cambios++;
				echo "[{$id}] actualizado\n";
			}
		} elseif ( 'sin item ML' !== $r['motivo'] ) {
			$errores++;
			echo "[{$id}] ERROR: {$r['motivo']}\n";
		}
	}
	echo 'Productos: ' . count( $ids ) . " | cambios: {$cambios} | errores: {$errores}\n";
	return;
}

$r = cs_ml_sincronizar_todo( $forzar, 'cli' );
echo wp_json_encode( $r ) . "\n";
