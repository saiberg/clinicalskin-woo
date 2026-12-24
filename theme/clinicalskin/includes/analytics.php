<?php
/**
 * Eventos de Google Analytics 4 (gtag) para la tienda.
 *
 * Site Kit inserta gtag.js y emite el page_view; aquí se agregan los eventos de
 * negocio que el snippet no trae:
 *   - add_to_cart    : hook woocommerce_add_to_cart (incluye las altas por AJAX
 *                      del puente del diagnóstico). Se encola en la sesión de
 *                      WooCommerce y se imprime en el footer de la próxima página.
 *   - begin_checkout : al entrar al checkout (una vez por sesión).
 *   - purchase       : en la página de gracias (una vez por pedido).
 *
 * Se imprimen como gtag('event', ...). Sin gtag (sin Site Kit) no se imprime
 * nada y el sitio funciona igual.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Cola de eventos en memoria de la petición actual. */
function cs_ga_cola( $nombre = null, $datos = null ) {
	static $cola = array();
	if ( null !== $nombre ) {
		$cola[] = array(
			'nombre' => $nombre,
			'datos'  => (array) $datos,
		);
	}
	return $cola;
}

/** Encola un evento en la sesión de WooCommerce (para la próxima página). */
function cs_ga_encolar( $nombre, $datos ) {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		cs_ga_cola( $nombre, $datos );
		return;
	}
	$pend = WC()->session->get( 'cs_ga_pendientes', array() );
	if ( ! is_array( $pend ) ) {
		$pend = array();
	}
	$pend[] = array(
		'nombre' => $nombre,
		'datos'  => $datos,
	);
	WC()->session->set( 'cs_ga_pendientes', $pend );
}

/** Producto con el formato de item de GA4. */
function cs_ga_item( $producto, $cantidad = 1 ) {
	return array(
		'item_id'   => $producto->get_sku() ? (string) $producto->get_sku() : (string) $producto->get_id(),
		'item_name' => wp_strip_all_tags( (string) $producto->get_name() ),
		'price'     => (float) $producto->get_price(),
		'quantity'  => (int) $cantidad,
	);
}

/* ---------- add_to_cart ---------- */

add_action(
	'woocommerce_add_to_cart',
	function ( $cart_item_key, $product_id, $quantity ) {
		$producto = wc_get_product( $product_id );
		if ( ! $producto ) {
			return;
		}
		$item = cs_ga_item( $producto, $quantity );
		cs_ga_encolar(
			'add_to_cart',
			array(
				'currency' => 'CLP',
				'value'    => $item['price'] * $item['quantity'],
				'items'    => array( $item ),
			)
		);
	},
	10,
	3
);

/* ---------- begin_checkout ---------- */

add_action(
	'template_redirect',
	function () {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_order_received_page() ) {
			return;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() || ! WC()->session ) {
			return;
		}
		/* Una vez por sesión: recargar el checkout no infla el evento. */
		if ( WC()->session->get( 'cs_ga_begin_checkout' ) ) {
			return;
		}
		WC()->session->set( 'cs_ga_begin_checkout', 1 );

		$items = array();
		$valor = 0;
		foreach ( WC()->cart->get_cart() as $linea ) {
			$producto = isset( $linea['data'] ) ? $linea['data'] : null;
			if ( ! $producto instanceof WC_Product ) {
				continue;
			}
			$item    = cs_ga_item( $producto, (int) $linea['quantity'] );
			$items[] = $item;
			$valor  += $item['price'] * $item['quantity'];
		}
		if ( ! $items ) {
			return;
		}

		cs_ga_cola(
			'begin_checkout',
			array(
				'currency' => 'CLP',
				'value'    => $valor,
				'items'    => $items,
			)
		);
	},
	20
);

/* ---------- purchase ---------- */

add_action(
	'woocommerce_thankyou',
	function ( $order_id ) {
		$orden = wc_get_order( $order_id );
		if ( ! $orden ) {
			return;
		}
		/* Un pedido = un purchase, aunque se recargue la página de gracias. */
		if ( $orden->get_meta( '_cs_ga_purchase' ) ) {
			return;
		}
		$orden->update_meta_data( '_cs_ga_purchase', gmdate( 'c' ) );
		$orden->save_meta_data();

		$items = array();
		foreach ( $orden->get_items() as $linea ) {
			$producto = $linea->get_product();
			$sku      = $producto ? $producto->get_sku() : '';
			$items[]  = array(
				'item_id'   => $sku ? (string) $sku : (string) $linea->get_product_id(),
				'item_name' => wp_strip_all_tags( (string) $linea->get_name() ),
				'price'     => (float) $orden->get_item_total( $linea, false, true ),
				'quantity'  => (int) $linea->get_quantity(),
			);
		}

		cs_ga_cola(
			'purchase',
			array(
				'transaction_id' => (string) $orden->get_order_number(),
				'currency'       => $orden->get_currency() ? $orden->get_currency() : 'CLP',
				'value'          => (float) $orden->get_total(),
				'shipping'       => (float) $orden->get_shipping_total(),
				'tax'            => (float) $orden->get_total_tax(),
				'items'          => $items,
			)
		);
	}
);

/* ---------- Impresión ---------- */

/* Helper window.csGA(nombre, datos) para el JS del sitio estático. */
add_action(
	'wp_head',
	function () {
		if ( is_admin() ) {
			return;
		}
		?>
<script>
window.csGA = window.csGA || function ( nombre, datos ) {
	try {
		if ( typeof gtag === 'function' ) { gtag( 'event', nombre, datos || {} ); }
	} catch ( e ) {}
};

/* click_whatsapp: todos los enlaces a WhatsApp del sitio (resultado del test,
   contacto, portada, pie de página). Delegado en document para no depender de
   que cada enlace cargue su propio listener. */
document.addEventListener( 'click', function ( ev ) {
	var a = ev.target && ev.target.closest ? ev.target.closest( 'a[href]' ) : null;
	if ( ! a ) { return; }
	var href = a.getAttribute( 'href' ) || '';
	if ( href.indexOf( 'wa.me/' ) === -1 && href.indexOf( 'api.whatsapp.com' ) === -1 && href.indexOf( 'web.whatsapp.com' ) === -1 ) {
		return;
	}
	var origen = 'sitio';
	if ( a.hasAttribute( 'data-rp-whatsapp' ) ) {
		origen = 'resultado';
	} else if ( a.classList.contains( 'cs-contact-whatsapp' ) ) {
		origen = 'contacto';
	} else if ( a.classList.contains( 'cs-advisory-visual' ) ) {
		origen = 'portada';
	} else if ( a.closest( '.site-footer, footer' ) ) {
		origen = 'pie';
	}
	window.csGA( 'click_whatsapp', { origen: origen, pagina: location.pathname || '/' } );
}, true );
</script>
		<?php
	},
	20
);

add_action(
	'wp_footer',
	function () {
		if ( is_admin() ) {
			return;
		}

		$eventos = cs_ga_cola();

		if ( function_exists( 'WC' ) && WC()->session ) {
			$pend = WC()->session->get( 'cs_ga_pendientes', array() );
			if ( is_array( $pend ) && $pend ) {
				$eventos = array_merge( $pend, $eventos );
				WC()->session->set( 'cs_ga_pendientes', array() );
			}
		}

		if ( ! $eventos ) {
			return;
		}

		echo "<script>\n";
		foreach ( $eventos as $evento ) {
			printf(
				"window.csGA && window.csGA(%s, %s);\n",
				wp_json_encode( (string) $evento['nombre'] ),
				wp_json_encode( (array) $evento['datos'] )
			);
		}
		echo "</script>\n";
	},
	99
);
