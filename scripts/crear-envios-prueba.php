<?php
/**
 * Métodos de envío mínimos para el entorno local.
 *
 * En producción los envíos los calcula el plugin "BlueX for WooCommerce".
 * En local no hay transportista, así que se deja una tarifa plana y retiro
 * en tienda para poder probar el checkout.
 *
 * Uso:
 *   docker exec cs-cli wp eval-file /tmp/cs/crear-envios-prueba.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
	echo "sin WooCommerce\n";
	return;
}

$zona = new WC_Shipping_Zone( 1 );
if ( ! $zona->get_id() ) {
	$zona->set_zone_name( 'Chile' );
	$zona->set_locations( array( array( 'code' => 'CL', 'type' => 'country' ) ) );
	$zona->save();
	echo "zona Chile creada\n";
}

foreach ( $zona->get_shipping_methods( false ) as $existente ) {
	$zona->delete_shipping_method( $existente->get_instance_id() );
}

$plan = array(
	array( 'flat_rate', 'Envío a domicilio', '2 a 3 días hábiles', '4990' ),
	array( 'local_pickup', 'Retiro en punto de atención', 'Santiago · listo en 24 horas', '0' ),
);

foreach ( $plan as $fila ) {
	list( $tipo, $titulo, $descripcion, $costo ) = $fila;
	$instancia = $zona->add_shipping_method( $tipo );
	if ( ! $instancia ) {
		echo "fallo al crear {$tipo}\n";
		continue;
	}
	$clase           = 'WC_Shipping_' . str_replace( ' ', '_', ucwords( str_replace( '_', ' ', $tipo ) ) );
	$metodo          = new $clase( $instancia );
	$metodo->enabled = 'yes';
	$metodo->init_instance_settings();
	$metodo->instance_settings['title']       = $titulo;
	$metodo->instance_settings['descripcion'] = $descripcion;
	if ( isset( $metodo->instance_settings['cost'] ) ) {
		$metodo->instance_settings['cost'] = $costo;
	}
	$metodo->instance_settings['tax_status'] = 'none';
	update_option( $metodo->get_instance_option_key(), $metodo->instance_settings, 'yes' );
	echo "alta {$tipo}: {$titulo}\n";
}

echo "listo\n";
