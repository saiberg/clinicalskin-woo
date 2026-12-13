<?php
/**
 * Métodos de envío con el formato de checkout.html del diseño estático.
 *
 * Los costos los entrega el transportista (en producción, BlueX for
 * WooCommerce); en local se usan métodos de tarifa plana para poder probar.
 * El retiro en Santiago es gratis.
 *
 * El selector no va en el resumen de la derecha: se imprime en la tarjeta
 * "Dirección de envío" y WooCommerce lo refresca con un fragmento del AJAX
 * de checkout (woocommerce_update_order_review_fragments), así que el HTML
 * es el mismo en la carga inicial y después de cada cálculo.
 *
 * @package ClinicalSkin
 */

defined( 'ABSPATH' ) || exit;

/* ---------------------------------------------------------------------
 * Texto secundario por método (visible en el checkout y editable en
 * WooCommerce > Envíos > método > Configurar).
 * ------------------------------------------------------------------ */
foreach ( array( 'flat_rate', 'local_pickup' ) as $cs_metodo_envio ) {
	add_filter( 'woocommerce_instance_form_fields_' . $cs_metodo_envio, 'cs_envio_campo_descripcion' );
}
function cs_envio_campo_descripcion( $campos ) {
	$campos['descripcion'] = array(
		'title'       => 'Texto secundario',
		'type'        => 'text',
		'description' => 'Se muestra bajo el nombre del método en el checkout (diseño).',
		'default'     => '',
		'placeholder' => '2 a 3 días hábiles',
	);
	return $campos;
}

/** Descripción guardada en una instancia concreta de un método de envío. */
function cs_envio_descripcion( $metodo_id, $instancia ) {
	static $cache = array();

	if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
		return '';
	}

	/* Método sin instancia: algunos plugins guardan la configuración en una
	   opción global en vez de por instancia; el texto va en esa opción. */
	if ( ! $instancia ) {
		if ( ! array_key_exists( $metodo_id . ':global', $cache ) ) {
			$global                = (array) get_option( 'woocommerce_' . $metodo_id . '_settings', array() );
			$cache[ $metodo_id . ':global' ] = isset( $global['descripcion'] ) ? (string) $global['descripcion'] : '';
		}
		return $cache[ $metodo_id . ':global' ];
	}

	$clave = $metodo_id . ':' . (int) $instancia;
	if ( array_key_exists( $clave, $cache ) ) {
		return $cache[ $clave ];
	}
	$cache[ $clave ] = '';

	global $wpdb;
	$zona_id = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT zone_id FROM ' . $wpdb->prefix . 'woocommerce_shipping_zone_methods WHERE instance_id = %d',
			(int) $instancia
		)
	);
	if ( ! $zona_id ) {
		return $cache[ $clave ];
	}

	$zona = new WC_Shipping_Zone( (int) $zona_id );
	foreach ( $zona->get_shipping_methods( false ) as $metodo ) {
		if ( $metodo->id === $metodo_id && (int) $metodo->get_instance_id() === (int) $instancia ) {
			$cache[ $clave ] = (string) $metodo->get_instance_option( 'descripcion' );
			break;
		}
	}
	return $cache[ $clave ];
}

/* ---------------------------------------------------------------------
 * Tarjeta "Método de despacho".
 * ------------------------------------------------------------------ */

/** HTML del selector (misma salida para la carga inicial y para el AJAX). */
function cs_metodos_envio_html() {
	ob_start();
	?>
	<div class="cs-metodos-envio" data-cs-envio>
		<h3 class="ship-subhead">Método de despacho</h3>
		<?php
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			echo '<p class="fc-sub">Los métodos de despacho aparecen al iniciar tu pedido.</p>';
		} else {
			$disponible = WC()->cart->needs_shipping() && WC()->cart->show_shipping();
			$paquetes   = $disponible ? WC()->shipping()->get_packages() : array();
			$paquetes   = array_filter( (array) $paquetes );

			if ( ! $paquetes ) {
				echo '<p class="fc-sub">Ingresa tu dirección para ver las opciones de despacho.</p>';
			} else {
				$elegidos = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();

				foreach ( $paquetes as $i => $paquete ) {
					$rates = empty( $paquete['rates'] ) ? array() : (array) $paquete['rates'];
					if ( ! $rates ) {
						continue;
					}
					$elegido = isset( $elegidos[ $i ] ) && $elegidos[ $i ] ? $elegidos[ $i ] : '';
					/* Si el método guardado en la sesión ya no se ofrece (p.
					   ej. la tarifa se recalculó o cambió de nombre) se
					   marca el primero disponible para que siempre haya uno
					   seleccionado. */
					if ( $elegido && ! isset( $rates[ $elegido ] ) ) {
						$elegido = (string) array_key_first( $rates );
					}

					echo '<ul class="woocommerce-shipping-methods ship-methods">';
					foreach ( $rates as $clave => $metodo ) {
						$id       = $metodo->get_id();
						$activo   = $elegido ? ( $clave === $elegido ) : false;
						$costo    = (float) $metodo->get_cost();
						$precio   = $costo > 0 ? wp_strip_all_tags( wc_price( $costo ) ) : __( 'Gratis', 'clinicalskin' );
						$metadesc = cs_envio_descripcion( $metodo->get_method_id(), $metodo->get_instance_id() );
						if ( '' === $metadesc ) {
							$meta_rate = $metodo->get_meta_data();
							if ( ! empty( $meta_rate['cs_servicio'] ) ) {
								$metadesc = (string) $meta_rate['cs_servicio'];
							}
						}
						$radio_id = 'shipping_method_' . (int) $i . '_' . sanitize_title( $id );
						?>
						<li class="ship-method">
							<label class="radio-card<?php echo $activo ? ' selected' : ''; ?>" for="<?php echo esc_attr( $radio_id ); ?>">
								<input type="radio" name="shipping_method[<?php echo (int) $i; ?>]" data-index="<?php echo (int) $i; ?>" id="<?php echo esc_attr( $radio_id ); ?>" value="<?php echo esc_attr( $id ); ?>" class="shipping_method"<?php checked( $activo ); ?> />
								<span class="rc-copy">
									<strong><?php echo esc_html( $metodo->get_label() ); ?></strong>
									<?php if ( '' !== $metadesc ) : ?>
										<span><?php echo esc_html( $metadesc ); ?></span>
									<?php endif; ?>
								</span>
								<span class="rc-price"><?php echo esc_html( $precio ); ?></span>
							</label>
						</li>
						<?php
					}
					echo '</ul>';
				}
			}
		}
		?>
	</div>
	<?php
	return ob_get_clean();
}

/* El checkout refresca el selector junto al resto de fragmentos. */
add_filter( 'woocommerce_update_order_review_fragments', 'cs_envio_fragmento' );
function cs_envio_fragmento( $fragmentos ) {
	$fragmentos['[data-cs-envio]'] = cs_metodos_envio_html();
	return $fragmentos;
}

/* Algunos transportistas no cotizan sin comuna de destino: mientras no llegue
   la de envío usamos la de facturación (el formulario de compra solo trae
   una dirección) y, si tampoco hay, la comuna de origen de la tienda. Así
   la tarjeta del diseño aparece desde el primer momento y se recalcula con
   la dirección real en cuanto el cliente la elige. */
add_filter( 'woocommerce_cart_shipping_packages', 'cs_envio_destino_inicial' );
function cs_envio_destino_inicial( $paquetes ) {
	foreach ( (array) $paquetes as $indice => $paquete ) {
		if ( ! empty( $paquete['destination']['city'] ) ) {
			continue;
		}

		$ciudad = '';
		if ( function_exists( 'WC' ) && WC()->customer ) {
			$ciudad = trim( (string) WC()->customer->get_billing_city() );
		}
		if ( '' === $ciudad ) {
			$ciudad = 'Santiago';
		}
		$paquetes[ $indice ]['destination']['city'] = $ciudad;
	}
	return $paquetes;
}

/* Se restauran las regiones nativas de WooCommerce para Chile (CL-RM, CL-AN…),
   que es el formato que esperan los transportistas al cotizar. */
add_filter( 'woocommerce_states', 'cs_regiones_chile_originales', 99 );
function cs_regiones_chile_originales( $estados ) {
	static $originales = null;
	if ( null === $originales && function_exists( 'WC' ) ) {
		$originales = include WC()->plugin_path() . '/i18n/states.php';
	}
	if ( is_array( $originales ) && ! empty( $originales['CL'] ) ) {
		$estados['CL'] = $originales['CL'];
	}
	return $estados;
}

/* ---------------------------------------------------------------------
 * Textos de la página "pedido recibido".
 * ------------------------------------------------------------------ */

/** Nombre del método elegido para la ficha de resumen. */
function cs_despacho_texto( $pedido ) {
	if ( ! $pedido || ! count( $pedido->get_shipping_methods() ) ) {
		return __( 'Retiro en punto de atención', 'clinicalskin' );
	}
	return (string) $pedido->get_shipping_method();
}

/** Rango de entrega ("Jue 3 — Sáb 5 oct") o "Listo en 24 horas" si es retiro. */
function cs_entrega_texto( $pedido ) {
	if ( ! $pedido || ! count( $pedido->get_shipping_methods() ) ) {
		return __( 'Listo en 24 horas', 'clinicalskin' );
	}
	$titulo = mb_strtolower( (string) $pedido->get_shipping_method(), 'UTF-8' );

	if ( false !== strpos( $titulo, 'retiro' ) ) {
		return __( 'Listo en 24 horas', 'clinicalskin' );
	}

	/* Días naturales desde la compra: 1 a 2 para express, 3 a 6 para estándar. */
	$inicio = 3;
	$fin    = 6;
	if ( false !== strpos( $titulo, 'blue' ) ) {
		$inicio = 2;
		$fin    = 3;
	}

	$ahora = time();
	return cs_fecha_corta( $ahora + ( $inicio * DAY_IN_SECONDS ), false ) . ' — ' . cs_fecha_corta( $ahora + ( $fin * DAY_IN_SECONDS ), true );
}

/** "Jue 3" / "Sáb 5 oct" en español, sin depender de la configuración de PHP. */
function cs_fecha_corta( $timestamp, $con_mes ) {
	$dias   = array( 'Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb' );
	$meses  = array( 'ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic' );
	$texto  = $dias[ (int) gmdate( 'w', $timestamp ) ] . ' ' . (int) gmdate( 'j', $timestamp );
	if ( $con_mes ) {
		$texto .= ' ' . $meses[ (int) gmdate( 'n', $timestamp ) - 1 ];
	}
	return $texto;
}
