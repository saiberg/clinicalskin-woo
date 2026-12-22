<?php
/**
 * MercadoLibre Chile (site MLC): credenciales, OAuth, HTTP y sincronización.
 *
 * Vive en el tema para que también corra en producción:
 *  - Woo → ML: hooks de stock de pedidos (woocommerce_reduce_order_stock / restore).
 *  - ML → Woo: webhook REST POST /wp-json/cs/v1/mercadolibre (tópico orders_v2).
 *  - Red de seguridad: WP-Cron cada 15 min (cs_ml_sincronizar_evento).
 *
 * Los scripts de scripts/ (mercadolibre-oauth.php, publicar-mercadolibre.php,
 * sincronizar-mercadolibre.php) cargan este archivo vía mercadolibre-lib.php.
 *
 * Credenciales (en este orden de prioridad):
 *   1. Constantes en wp-config.php: CS_ML_CLIENT_ID, CS_ML_CLIENT_SECRET, CS_ML_REDIRECT_URI
 *   2. Opciones de WordPress: cs_ml_client_id, cs_ml_client_secret, cs_ml_redirect_uri
 *
 * Los tokens se guardan en la opción cs_ml_tokens (no en el repo).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'CS_ML_API' ) ) {
	define( 'CS_ML_API', 'https://api.mercadolibre.com' );
}
if ( ! defined( 'CS_ML_SITE' ) ) {
	define( 'CS_ML_SITE', 'MLC' );
}
if ( ! defined( 'CS_ML_AUTH_URL' ) ) {
	define( 'CS_ML_AUTH_URL', 'https://auth.mercadolibre.cl/authorization' );
}
if ( ! defined( 'CS_ML_OPT_TOKEN' ) ) {
	define( 'CS_ML_OPT_TOKEN', 'cs_ml_tokens' );
}
if ( ! defined( 'CS_ML_OPT_LOCK' ) ) {
	define( 'CS_ML_OPT_LOCK', 'cs_ml_token_lock' );
}

/** Credenciales de la app de MercadoLibre. */
function cs_ml_credenciales() {
	$cliente  = defined( 'CS_ML_CLIENT_ID' ) ? (string) CS_ML_CLIENT_ID : (string) get_option( 'cs_ml_client_id', '' );
	$secreto  = defined( 'CS_ML_CLIENT_SECRET' ) ? (string) CS_ML_CLIENT_SECRET : (string) get_option( 'cs_ml_client_secret', '' );
	$redirect = defined( 'CS_ML_REDIRECT_URI' ) ? (string) CS_ML_REDIRECT_URI : (string) get_option( 'cs_ml_redirect_uri', '' );

	return array(
		'client_id'     => trim( $cliente ),
		'client_secret' => trim( $secreto ),
		'redirect_uri'  => trim( $redirect ),
	);
}

/** URL de autorización que abre el dueño de la cuenta en el navegador. */
function cs_ml_authorize_url( $state = 'clinicalskin' ) {
	$creds = cs_ml_credenciales();
	if ( '' === $creds['client_id'] || '' === $creds['redirect_uri'] ) {
		return new WP_Error( 'cs_ml_sin_credenciales', 'Faltan client_id/redirect_uri de MercadoLibre (ver docs/mercadolibre.md).' );
	}

	return add_query_arg(
		array(
			'response_type' => 'code',
			'client_id'     => $creds['client_id'],
			'redirect_uri'  => $creds['redirect_uri'],
			'state'         => $state,
		),
		CS_ML_AUTH_URL
	);
}

/** POST a /oauth/token y devuelve la respuesta decodificada o WP_Error. */
function cs_ml_pedir_token( $params ) {
	$resp = wp_remote_post(
		CS_ML_API . '/oauth/token',
		array(
			'timeout' => 45,
			'headers' => array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/x-www-form-urlencoded',
			),
			'body'    => $params,
		)
	);

	if ( is_wp_error( $resp ) ) {
		return $resp;
	}

	$codigo = (int) wp_remote_retrieve_response_code( $resp );
	$cuerpo = wp_remote_retrieve_body( $resp );
	$datos  = json_decode( $cuerpo, true );

	if ( $codigo < 200 || $codigo >= 300 || ! is_array( $datos ) || empty( $datos['access_token'] ) ) {
		$detalle = is_array( $datos ) && ! empty( $datos['message'] ) ? $datos['message'] : substr( (string) $cuerpo, 0, 300 );
		return new WP_Error( 'cs_ml_token', 'MercadoLibre rechazó el token (' . $codigo . '): ' . $detalle );
	}

	return $datos;
}

/** Guarda la respuesta de /oauth/token (access, refresh, expiración, user_id). */
function cs_ml_guardar_tokens( $datos, $previos = array() ) {
	$tokens = array(
		'access_token'  => (string) $datos['access_token'],
		'refresh_token' => isset( $datos['refresh_token'] ) ? (string) $datos['refresh_token'] : ( isset( $previos['refresh_token'] ) ? (string) $previos['refresh_token'] : '' ),
		'expira'        => time() + ( isset( $datos['expires_in'] ) ? (int) $datos['expires_in'] : 21600 ),
		'user_id'       => isset( $datos['user_id'] ) ? (string) $datos['user_id'] : ( isset( $previos['user_id'] ) ? (string) $previos['user_id'] : '' ),
		'actualizado'   => time(),
	);
	update_option( CS_ML_OPT_TOKEN, $tokens, false );

	return $tokens;
}

/** Canjea el code de autorización (un solo uso) por tokens. */
function cs_ml_canjear_code( $code ) {
	$creds = cs_ml_credenciales();
	if ( '' === $creds['client_id'] || '' === $creds['client_secret'] ) {
		return new WP_Error( 'cs_ml_sin_credenciales', 'Faltan client_id/client_secret de MercadoLibre (ver docs/mercadolibre.md).' );
	}

	$datos = cs_ml_pedir_token(
		array(
			'grant_type'    => 'authorization_code',
			'client_id'     => $creds['client_id'],
			'client_secret' => $creds['client_secret'],
			'code'          => trim( $code ),
			'redirect_uri'  => $creds['redirect_uri'],
		)
	);
	if ( is_wp_error( $datos ) ) {
		return $datos;
	}

	return cs_ml_guardar_tokens( $datos );
}

/**
 * Devuelve un access_token válido, refrescándolo si expira en menos de 5 minutos.
 *
 * El refresh_token de MercadoLibre es de un solo uso: dos procesos que refresquen
 * a la vez invalidan la sesión. Por eso se toma un transient como candado y se
 * vuelve a leer el token guardado después de tomarlo.
 */
function cs_ml_token( $forzar = false ) {
	$guardado = get_option( CS_ML_OPT_TOKEN, array() );
	if ( ! is_array( $guardado ) ) {
		$guardado = array();
	}

	if ( ! $forzar && ! empty( $guardado['access_token'] ) && ! empty( $guardado['expira'] ) && (int) $guardado['expira'] > time() + 300 ) {
		return (string) $guardado['access_token'];
	}

	$creds = cs_ml_credenciales();
	if ( '' === $creds['client_id'] || '' === $creds['client_secret'] ) {
		return new WP_Error( 'cs_ml_sin_credenciales', 'Faltan client_id/client_secret de MercadoLibre (ver docs/mercadolibre.md).' );
	}

	if ( empty( $guardado['refresh_token'] ) ) {
		return new WP_Error( 'cs_ml_sin_refresh', 'No hay refresh_token: autoriza la app con mercadolibre-oauth.php url.' );
	}

	/* Si otro proceso está refrescando, esperar a que termine. */
	if ( get_transient( CS_ML_OPT_LOCK ) ) {
		for ( $i = 0; $i < 20; $i++ ) {
			sleep( 1 );
			$guardado = get_option( CS_ML_OPT_TOKEN, array() );
			if ( ! get_transient( CS_ML_OPT_LOCK ) && ! empty( $guardado['access_token'] ) && ! empty( $guardado['expira'] ) && (int) $guardado['expira'] > time() + 60 ) {
				return (string) $guardado['access_token'];
			}
		}
		return new WP_Error( 'cs_ml_lock', 'Otro proceso está refrescando el token de MercadoLibre; reintenta en unos segundos.' );
	}

	set_transient( CS_ML_OPT_LOCK, 1, 90 );

	/* Releer tras tomar el candado: puede haber refrescado otro proceso justo antes. */
	$guardado = get_option( CS_ML_OPT_TOKEN, array() );
	if ( ! $forzar && ! empty( $guardado['access_token'] ) && ! empty( $guardado['expira'] ) && (int) $guardado['expira'] > time() + 60 ) {
		delete_transient( CS_ML_OPT_LOCK );
		return (string) $guardado['access_token'];
	}

	$datos = cs_ml_pedir_token(
		array(
			'grant_type'    => 'refresh_token',
			'client_id'     => $creds['client_id'],
			'client_secret' => $creds['client_secret'],
			'refresh_token' => (string) $guardado['refresh_token'],
		)
	);

	delete_transient( CS_ML_OPT_LOCK );

	if ( is_wp_error( $datos ) ) {
		return $datos;
	}

	$tokens = cs_ml_guardar_tokens( $datos, $guardado );

	return (string) $tokens['access_token'];
}

/**
 * Llamada HTTP a la API de MercadoLibre.
 *
 * Devuelve array( 'codigo' => int, 'datos' => mixed, 'error' => string ).
 * Ante un 401 refresca el token una sola vez y reintenta.
 */
function cs_ml_http( $metodo, $ruta, $cuerpo = null, $opciones = array() ) {
	$url  = preg_match( '#^https?://#', $ruta ) ? $ruta : CS_ML_API . $ruta;
	$args = array(
		'method'  => strtoupper( $metodo ),
		'timeout' => 45,
		'headers' => array( 'Accept' => 'application/json' ),
	);

	if ( null !== $cuerpo ) {
		$args['headers']['Content-Type'] = 'application/json';
		$args['body']                    = wp_json_encode( $cuerpo );
	}

	$con_token = ! isset( $opciones['con_token'] ) || $opciones['con_token'];
	if ( $con_token ) {
		$token = cs_ml_token();
		if ( is_wp_error( $token ) ) {
			return array(
				'codigo' => 0,
				'datos'  => null,
				'error'  => $token->get_error_message(),
			);
		}
		$args['headers']['Authorization'] = 'Bearer ' . $token;
	}

	$resp = wp_remote_request( $url, $args );
	if ( is_wp_error( $resp ) ) {
		return array(
			'codigo' => 0,
			'datos'  => null,
			'error'  => $resp->get_error_message(),
		);
	}

	$codigo = (int) wp_remote_retrieve_response_code( $resp );
	$texto  = wp_remote_retrieve_body( $resp );
	$datos  = '' === $texto ? null : json_decode( $texto, true );

	if ( 401 === $codigo && $con_token && empty( $opciones['_reintento'] ) ) {
		cs_ml_token( true );
		$opciones['_reintento'] = true;
		return cs_ml_http( $metodo, $ruta, $cuerpo, $opciones );
	}

	return array(
		'codigo' => $codigo,
		'datos'  => $datos,
		'error'  => '',
	);
}

/** ¿La respuesta HTTP fue 2xx? */
function cs_ml_es_ok( $resp ) {
	return isset( $resp['codigo'] ) && $resp['codigo'] >= 200 && $resp['codigo'] < 300;
}

/** ¿La respuesta 400 de /items/validate solo trae advertencias (sin errores)? */
function cs_ml_solo_avisos( $resp ) {
	$datos = isset( $resp['datos'] ) ? $resp['datos'] : null;
	if ( ! is_array( $datos ) || empty( $datos['cause'] ) || ! is_array( $datos['cause'] ) ) {
		return false;
	}
	foreach ( $datos['cause'] as $causa ) {
		if ( is_array( $causa ) && isset( $causa['type'] ) && 'error' === $causa['type'] ) {
			return false;
		}
	}
	return true;
}

/** Texto legible con los errores que devuelve MercadoLibre. */
function cs_ml_errores_texto( $resp ) {
	$partes = array();

	if ( ! empty( $resp['error'] ) ) {
		$partes[] = $resp['error'];
	}

	$datos = isset( $resp['datos'] ) ? $resp['datos'] : null;
	if ( is_array( $datos ) ) {
		if ( ! empty( $datos['message'] ) && is_string( $datos['message'] ) ) {
			$partes[] = $datos['message'];
		}
		if ( ! empty( $datos['error'] ) && is_string( $datos['error'] ) ) {
			$partes[] = $datos['error'];
		}
		if ( ! empty( $datos['errors'] ) && is_array( $datos['errors'] ) ) {
			foreach ( $datos['errors'] as $e ) {
				if ( ! is_array( $e ) ) {
					$partes[] = (string) $e;
					continue;
				}
				$msg = isset( $e['message'] ) ? (string) $e['message'] : '';
				if ( ! empty( $e['code'] ) ) {
					$msg = '[' . $e['code'] . '] ' . $msg;
				}
				if ( ! empty( $e['cause'] ) ) {
					if ( is_array( $e['cause'] ) ) {
						foreach ( $e['cause'] as $c ) {
							if ( is_array( $c ) && ! empty( $c['message'] ) ) {
								$msg .= ' / ' . $c['message'];
							}
						}
					} else {
						$msg .= ' / ' . $e['cause'];
					}
				}
				$partes[] = trim( $msg );
			}
		}
		if ( ! empty( $datos['cause'] ) && is_array( $datos['cause'] ) ) {
			foreach ( $datos['cause'] as $e ) {
				if ( ! is_array( $e ) ) {
					$partes[] = (string) $e;
					continue;
				}
				$msg = isset( $e['message'] ) ? (string) $e['message'] : '';
				if ( ! empty( $e['code'] ) ) {
					$msg = '[' . $e['code'] . '] ' . $msg;
				}
				if ( ! empty( $e['type'] ) && 'warning' === $e['type'] ) {
					$msg = '(warning) ' . $msg;
				}
				$partes[] = trim( $msg );
			}
		}
	}

	$partes = array_filter( array_unique( $partes ) );

	return $partes ? implode( ' | ', $partes ) : 'sin detalle';
}

/** Resumen del estado del token (sin exponer el secreto). */
function cs_ml_estado_tokens() {
	$tokens = get_option( CS_ML_OPT_TOKEN, array() );
	if ( ! is_array( $tokens ) || empty( $tokens['access_token'] ) ) {
		return array( 'autorizado' => false );
	}

	$enmascarar = function ( $valor ) {
		$valor = (string) $valor;
		if ( strlen( $valor ) <= 12 ) {
			return $valor;
		}
		return substr( $valor, 0, 6 ) . '...' . substr( $valor, -4 );
	};

	return array(
		'autorizado'    => true,
		'user_id'       => isset( $tokens['user_id'] ) ? (string) $tokens['user_id'] : '',
		'access_token'  => $enmascarar( $tokens['access_token'] ),
		'refresh_token' => isset( $tokens['refresh_token'] ) ? $enmascarar( $tokens['refresh_token'] ) : '',
		'expira'        => isset( $tokens['expira'] ) ? (int) $tokens['expira'] : 0,
		'vigente'       => isset( $tokens['expira'] ) && (int) $tokens['expira'] > time(),
		'actualizado'   => isset( $tokens['actualizado'] ) ? (int) $tokens['actualizado'] : 0,
	);
}

/* ==================== Sincronización en vivo ==================== */

/** ML item id asociado a un producto Woo (alfanumérico, ej. MLC1234567890). */
function cs_ml_item_id( $producto_id ) {
	return trim( (string) get_post_meta( (int) $producto_id, '_cs_ml_item_id', true ) );
}

/** Producto Woo cuyo postmeta _cs_ml_item_id coincide con el ítem de ML. */
function cs_ml_producto_por_ml_item_id( $ml_item_id ) {
	$q = new WP_Query(
		array(
			'post_type'      => 'product',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_cs_ml_item_id',
			'meta_value'     => (string) $ml_item_id,
			'no_found_rows'  => true,
		)
	);
	return $q->posts ? (int) $q->posts[0] : 0;
}

/** Producto Woo de un item de pedido ML (por item_id o SKU). */
function cs_ml_producto_por_item_ml( $item ) {
	$ml_item_id = isset( $item['id'] ) ? (string) $item['id'] : '';
	if ( '' !== $ml_item_id ) {
		$pid = cs_ml_producto_por_ml_item_id( $ml_item_id );
		if ( $pid ) {
			return $pid;
		}
	}

	foreach ( array( 'seller_sku', 'seller_custom_field' ) as $clave ) {
		if ( ! empty( $item[ $clave ] ) ) {
			$pid = wc_get_product_id_by_sku( (string) $item[ $clave ] );
			if ( $pid ) {
				return (int) $pid;
			}
		}
	}

	return 0;
}

/** Registra un error de sincronización del producto y lo manda al log de PHP. */
function cs_ml_registrar_error( $producto_id, $contexto, $mensaje ) {
	update_post_meta( (int) $producto_id, '_cs_ml_error', (string) $mensaje );
	error_log( '[cs-ml] ' . $contexto . ' producto ' . (int) $producto_id . ': ' . $mensaje );
}

/**
 * Empuja precio, stock y estado del producto Woo a su ítem de MercadoLibre.
 * Solo hace PUT si algo cambió respecto de _cs_ml_synced_* (o si $forzar).
 */
function cs_ml_sincronizar_producto( $producto_id, $forzar = false ) {
	$producto_id = (int) $producto_id;
	$item_id     = cs_ml_item_id( $producto_id );
	if ( '' === $item_id ) {
		return array( 'ok' => false, 'motivo' => 'sin item ML' );
	}

	$producto = wc_get_product( $producto_id );
	if ( ! $producto || ! $producto->managing_stock() ) {
		return array( 'ok' => false, 'motivo' => 'sin producto o sin gestion de stock' );
	}

	$precio  = (int) round( (float) $producto->get_price() );
	$stock   = max( 0, (int) $producto->get_stock_quantity() );
	$pausado = 1 === (int) get_post_meta( $producto_id, '_cs_ml_pausado_por_stock', true );

	$cuerpo = array();

	if ( $forzar || (int) get_post_meta( $producto_id, '_cs_ml_synced_price', true ) !== $precio ) {
		$cuerpo['price'] = $precio;
	}
	if ( $forzar || (int) get_post_meta( $producto_id, '_cs_ml_synced_stock', true ) !== $stock ) {
		$cuerpo['available_quantity'] = $stock;
	}
	if ( $stock <= 0 ) {
		$cuerpo['status'] = 'paused';
	} elseif ( $pausado || $forzar ) {
		$cuerpo['status'] = 'active';
	}

	if ( empty( $cuerpo ) ) {
		return array( 'ok' => true, 'motivo' => 'sin cambios' );
	}

	$resp = cs_ml_http( 'PUT', '/items/' . $item_id, $cuerpo );

	/* Si ML rechaza available_quantity=0, al menos dejamos el ítem pausado. */
	if ( ! cs_ml_es_ok( $resp ) && isset( $cuerpo['available_quantity'] ) && $cuerpo['available_quantity'] <= 0 ) {
		$respaldo = cs_ml_http( 'PUT', '/items/' . $item_id, array( 'status' => 'paused' ) );
		if ( cs_ml_es_ok( $respaldo ) ) {
			$resp = $respaldo;
			unset( $cuerpo['available_quantity'] );
		}
	}

	if ( ! cs_ml_es_ok( $resp ) ) {
		$error = cs_ml_errores_texto( $resp );
		cs_ml_registrar_error( $producto_id, 'sync', $error );
		return array( 'ok' => false, 'motivo' => $error );
	}

	if ( isset( $cuerpo['price'] ) ) {
		update_post_meta( $producto_id, '_cs_ml_synced_price', $precio );
	}
	if ( isset( $cuerpo['available_quantity'] ) ) {
		update_post_meta( $producto_id, '_cs_ml_synced_stock', $stock );
	}
	if ( $stock <= 0 ) {
		update_post_meta( $producto_id, '_cs_ml_pausado_por_stock', '1' );
	} else {
		delete_post_meta( $producto_id, '_cs_ml_pausado_por_stock' );
	}
	update_post_meta( $producto_id, '_cs_ml_synced_at', gmdate( 'c' ) );
	update_post_meta( $producto_id, '_cs_ml_status', 'sincronizado' );
	/* Si la descripción sigue rechazada, el error no se borra (lo resuelve el panel). */
	if ( 'error' !== (string) get_post_meta( $producto_id, '_cs_ml_descripcion', true ) ) {
		delete_post_meta( $producto_id, '_cs_ml_error' );
	}

	return array( 'ok' => true, 'motivo' => 'actualizado' );
}

/* ---------- Paso 1: pedidos de WooCommerce → MercadoLibre ---------- */

function cs_ml_sync_stock_por_pedido( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	foreach ( $order->get_items() as $item ) {
		$pid = (int) $item->get_product_id();
		if ( $pid > 0 && '' !== cs_ml_item_id( $pid ) ) {
			cs_ml_sincronizar_producto( $pid );
		}
	}
}
add_action( 'woocommerce_reduce_order_stock', 'cs_ml_sync_stock_por_pedido' );
add_action( 'woocommerce_restore_order_stock', 'cs_ml_sync_stock_por_pedido' );

/* ---------- Paso 2: ventas de MercadoLibre → WooCommerce ---------- */

function cs_ml_log_pedidos() {
	$log = get_option( 'cs_ml_pedidos_stock', array() );
	return is_array( $log ) ? $log : array();
}

function cs_ml_log_pedido_guardar( $log, $ml_order_id, $accion ) {
	$log[ (string) $ml_order_id ] = array(
		'accion' => (string) $accion,
		'fecha'  => gmdate( 'c' ),
	);
	if ( count( $log ) > 500 ) {
		$log = array_slice( $log, -500, 500, true );
	}
	update_option( 'cs_ml_pedidos_stock', $log, false );
}

/** Ajusta el stock de Woo con piso en 0. */
function cs_ml_ajustar_stock_woo( $producto_id, $cantidad, $operacion ) {
	$producto = wc_get_product( (int) $producto_id );
	if ( ! $producto || ! $producto->managing_stock() ) {
		return false;
	}

	$actual = (int) $producto->get_stock_quantity();
	$nuevo  = 'decrease' === $operacion ? max( 0, $actual - (int) $cantidad ) : $actual + (int) $cantidad;
	$res    = wc_update_product_stock( $producto, $nuevo, 'set' );
	if ( false === $res || is_wp_error( $res ) ) {
		return false;
	}

	/* ML ya aplicó este movimiento: igualamos el cache para no reenviarlo. */
	update_post_meta( (int) $producto_id, '_cs_ml_synced_stock', max( 0, (int) $nuevo ) );
	update_post_meta( (int) $producto_id, '_cs_ml_synced_at', gmdate( 'c' ) );
	return true;
}

/**
 * Aplica un pedido de MercadoLibre al stock de WooCommerce.
 * paid → descuenta; cancelled → devuelve (solo si antes descontó). Idempotente.
 */
function cs_ml_procesar_pedido_ml( $ml_order_id, $pedido = null ) {
	$ml_order_id = (int) $ml_order_id;
	if ( $ml_order_id <= 0 ) {
		return new WP_Error( 'cs_ml_invalido', 'Pedido ML invalido' );
	}

	if ( null === $pedido ) {
		$resp = cs_ml_http( 'GET', '/orders/' . $ml_order_id );
		if ( ! cs_ml_es_ok( $resp ) ) {
			$codigo = isset( $resp['codigo'] ) ? (int) $resp['codigo'] : 0;
			$msg    = cs_ml_errores_texto( $resp );
			if ( 0 === $codigo || $codigo >= 500 || 429 === $codigo ) {
				return new WP_Error( 'cs_ml_reintentar', 'ML no respondio al pedido ' . $ml_order_id . ': ' . $msg );
			}
			return new WP_Error( 'cs_ml_pedido', 'No se pudo leer el pedido ' . $ml_order_id . ': ' . $msg );
		}
		$pedido = $resp['datos'];
	}

	if ( ! is_array( $pedido ) ) {
		return new WP_Error( 'cs_ml_pedido', 'Pedido ML sin datos' );
	}

	$estado = cs_ml_estado_tokens();
	$dueno  = isset( $pedido['seller']['id'] ) ? (string) $pedido['seller']['id'] : '';
	if ( ! empty( $estado['user_id'] ) && '' !== $dueno && $dueno !== (string) $estado['user_id'] ) {
		return new WP_Error( 'cs_ml_ajeno', 'Pedido de otro vendedor' );
	}

	$estatus = isset( $pedido['status'] ) ? (string) $pedido['status'] : '';
	$items   = isset( $pedido['order_items'] ) && is_array( $pedido['order_items'] ) ? $pedido['order_items'] : array();
	if ( empty( $items ) ) {
		return new WP_Error( 'cs_ml_pedido', 'Pedido ML sin items' );
	}

	$log   = cs_ml_log_pedidos();
	$clave = (string) $ml_order_id;
	$hecho = isset( $log[ $clave ]['accion'] ) ? (string) $log[ $clave ]['accion'] : '';

	if ( 'paid' === $estatus ) {
		if ( 'descontado' === $hecho ) {
			return true;
		}
		foreach ( $items as $oi ) {
			$cantidad = isset( $oi['quantity'] ) ? (int) $oi['quantity'] : 0;
			if ( $cantidad <= 0 ) {
				continue;
			}
			$item = isset( $oi['item'] ) && is_array( $oi['item'] ) ? $oi['item'] : array();
			$pid  = cs_ml_producto_por_item_ml( $item );
			if ( $pid <= 0 ) {
				error_log( '[cs-ml] pedido ' . $ml_order_id . ': item ML sin producto Woo (' . ( isset( $item['id'] ) ? $item['id'] : '?' ) . ')' );
				continue;
			}
			cs_ml_ajustar_stock_woo( $pid, $cantidad, 'decrease' );
		}
		cs_ml_log_pedido_guardar( $log, $ml_order_id, 'descontado' );
		return true;
	}

	if ( 'cancelled' === $estatus ) {
		if ( 'descontado' !== $hecho ) {
			return true;
		}
		foreach ( $items as $oi ) {
			$cantidad = isset( $oi['quantity'] ) ? (int) $oi['quantity'] : 0;
			if ( $cantidad <= 0 ) {
				continue;
			}
			$item = isset( $oi['item'] ) && is_array( $oi['item'] ) ? $oi['item'] : array();
			$pid  = cs_ml_producto_por_item_ml( $item );
			if ( $pid <= 0 ) {
				continue;
			}
			cs_ml_ajustar_stock_woo( $pid, $cantidad, 'increase' );
		}
		cs_ml_log_pedido_guardar( $log, $ml_order_id, 'restaurado' );
		return true;
	}

	return true; /* confirmed / payment_in_process / etc.: no mueven stock. */
}

/** Webhook: POST /wp-json/cs/v1/mercadolibre */
function cs_ml_registrar_webhook() {
	register_rest_route(
		'cs/v1',
		'/mercadolibre',
		array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => 'cs_ml_webhook_handler',
		)
	);
}
add_action( 'rest_api_init', 'cs_ml_registrar_webhook' );

function cs_ml_webhook_handler( WP_REST_Request $request ) {
	$datos = $request->get_json_params();
	if ( ! is_array( $datos ) || empty( $datos ) ) {
		$datos = $request->get_params();
	}

	$topic    = isset( $datos['topic'] ) ? (string) $datos['topic'] : '';
	$resource = isset( $datos['resource'] ) ? (string) $datos['resource'] : '';
	$user_id  = isset( $datos['user_id'] ) ? (string) $datos['user_id'] : '';

	if ( ! in_array( $topic, array( 'orders_v2', 'orders_v1' ), true ) ) {
		return new WP_REST_Response( array( 'ok' => true, 'ignorado' => 'topic' ), 200 );
	}

	$estado = cs_ml_estado_tokens();
	if ( ! empty( $estado['user_id'] ) && '' !== $user_id && $user_id !== (string) $estado['user_id'] ) {
		return new WP_REST_Response( array( 'ok' => true, 'ignorado' => 'user' ), 200 );
	}

	if ( ! preg_match( '#/orders/(\d+)#', $resource, $m ) ) {
		return new WP_REST_Response( array( 'ok' => true, 'ignorado' => 'resource' ), 200 );
	}

	$ml_order_id = (int) $m[1];

	/* Candado atómico por pedido: evita doble descuento por reintentos simultáneos. */
	$lock = 'cs_ml_lock_pedido_' . $ml_order_id;
	if ( ! add_option( $lock, time(), '', false ) ) {
		$inicio = (int) get_option( $lock );
		if ( time() - $inicio < 120 ) {
			return new WP_REST_Response( array( 'ok' => false, 'procesando' => true ), 500 );
		}
		update_option( $lock, time(), false );
	}

	$res    = cs_ml_procesar_pedido_ml( $ml_order_id );
	$codigo = 200;
	$cuerpo = array( 'ok' => true );
	if ( is_wp_error( $res ) ) {
		$cuerpo['error'] = $res->get_error_message();
		if ( 'cs_ml_reintentar' === $res->get_error_code() ) {
			$codigo = 500; /* ML reintenta */
		}
	}
	delete_option( $lock );

	return new WP_REST_Response( $cuerpo, $codigo );
}

/* ---------- Paso 3: conciliación periódica (red de seguridad) ---------- */

/** Aplica pedidos de ML de las últimas horas que no llegaron por webhook. Idempotente. */
function cs_ml_reconciliar_pedidos_ml( $horas = 72 ) {
	$estado = cs_ml_estado_tokens();
	if ( empty( $estado['user_id'] ) ) {
		return 0;
	}

	$desde = gmdate( 'Y-m-d\TH:i:s\Z', time() - (int) $horas * 3600 );
	$ruta  = '/orders/search?seller=' . rawurlencode( (string) $estado['user_id'] )
		. '&order.date_created.from=' . rawurlencode( $desde )
		. '&sort=date_desc&limit=50';

	$resp = cs_ml_http( 'GET', $ruta );
	if ( ! cs_ml_es_ok( $resp ) ) {
		error_log( '[cs-ml] conciliacion de pedidos: ' . cs_ml_errores_texto( $resp ) );
		return 0;
	}

	$resultados = isset( $resp['datos']['results'] ) && is_array( $resp['datos']['results'] ) ? $resp['datos']['results'] : array();
	$aplicados  = 0;

	foreach ( $resultados as $pedido ) {
		if ( empty( $pedido['id'] ) ) {
			continue;
		}
		$datos = ( ! empty( $pedido['order_items'] ) && is_array( $pedido['order_items'] ) ) ? $pedido : null;
		$r     = cs_ml_procesar_pedido_ml( (int) $pedido['id'], $datos );
		if ( ! is_wp_error( $r ) ) {
			$aplicados++;
		}
	}

	return $aplicados;
}

/**
 * Sincroniza todos los productos con ítem ML y reconcilia pedidos.
 *
 * @param bool   $forzar Fuerza el PUT aunque precio/stock no hayan cambiado.
 * @param string $origen Quién lo ejecuta: wp-cron | panel | cli | manual.
 */
function cs_ml_sincronizar_todo( $forzar = false, $origen = 'manual' ) {
	if ( get_transient( 'cs_ml_sync_lock' ) ) {
		return array( 'omitido' => 'bloqueado' );
	}
	set_transient( 'cs_ml_sync_lock', 1, 10 * MINUTE_IN_SECONDS );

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
		if ( ! empty( $r['ok'] ) && 'actualizado' === $r['motivo'] ) {
			$cambios++;
		} elseif ( empty( $r['ok'] ) && 'sin item ML' !== $r['motivo'] ) {
			$errores++;
		}
	}

	$pedidos = cs_ml_reconciliar_pedidos_ml( 72 );

	delete_transient( 'cs_ml_sync_lock' );

	$resumen = array(
		'productos'  => count( $ids ),
		'cambios'    => $cambios,
		'errores'    => $errores,
		'pedidos_ml' => $pedidos,
	);

	/* Registro de la última conciliación: permite ver en el panel si el cron corre. */
	update_option(
		'cs_ml_ultima_conciliacion',
		array_merge(
			$resumen,
			array(
				'cuando' => time(),
				'origen' => (string) $origen,
			)
		),
		false
	);

	return $resumen;
}

/* WP-Cron cada 15 minutos (con tráfico). Alternativa: cron real con wp eval. */
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		if ( ! isset( $schedules['cs_ml_15min'] ) ) {
			$schedules['cs_ml_15min'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => 'Cada 15 minutos (MercadoLibre)',
			);
		}
		return $schedules;
	}
);

add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( 'cs_ml_sincronizar_evento' ) ) {
			wp_schedule_event( time() + 60, 'cs_ml_15min', 'cs_ml_sincronizar_evento' );
		}
	}
);

add_action(
	'cs_ml_sincronizar_evento',
	function () {
		cs_ml_sincronizar_todo( false, 'wp-cron' );
	}
);
