<?php
/**
 * Validación y publicación de productos en MercadoLibre Chile (site MLC).
 *
 * Usado por el panel de administración del tema (producción, sin WP-CLI) y por
 * scripts/publicar-mercadolibre.php (WP-CLI local).
 *
 * Requiere mercadolibre.php y mercadolibre-mapeo.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'cs_ml_construir_item' ) ) {
	require_once __DIR__ . '/mercadolibre-mapeo.php';
}

/**
 * Guarda el resultado de una publicación/actualización en los metas del producto.
 *
 * @param int    $producto_id Producto Woo.
 * @param string $item_id     Id del ítem en MercadoLibre (vacío si falló).
 * @param string $estado      creado | actualizado | error | error_descripcion.
 * @param string $error       Mensaje de error de ML.
 * @param array  $payload     Payload publicado (para registrar precio y stock sincronizados).
 */
function cs_ml_guardar_estado( $producto_id, $item_id, $estado, $error = '', $payload = array() ) {
	$producto_id = (int) $producto_id;

	if ( $item_id ) {
		update_post_meta( $producto_id, '_cs_ml_item_id', (string) $item_id );
	}
	if ( in_array( $estado, array( 'creado', 'actualizado' ), true ) && ! empty( $payload ) ) {
		update_post_meta( $producto_id, '_cs_ml_synced_price', (int) $payload['price'] );
		update_post_meta( $producto_id, '_cs_ml_synced_stock', (int) $payload['available_quantity'] );
		update_post_meta( $producto_id, '_cs_ml_synced_at', gmdate( 'c' ) );
		if ( (int) $payload['available_quantity'] <= 0 ) {
			update_post_meta( $producto_id, '_cs_ml_pausado_por_stock', '1' );
		} else {
			delete_post_meta( $producto_id, '_cs_ml_pausado_por_stock' );
		}
	}
	update_post_meta( $producto_id, '_cs_ml_status', (string) $estado );
	update_post_meta( $producto_id, '_cs_ml_error', (string) $error );

	/*
	 * Estado propio de la descripción: la sincronización de stock/precio pisa
	 * `_cs_ml_status` con "sincronizado", así que el error de descripción se
	 * guarda aparte para que el panel sepa qué ítems hay que reenviar.
	 */
	if ( 'error_descripcion' === $estado ) {
		update_post_meta( $producto_id, '_cs_ml_descripcion', 'error' );
	} elseif ( in_array( $estado, array( 'creado', 'actualizado', 'actualizado_descripcion' ), true ) ) {
		update_post_meta( $producto_id, '_cs_ml_descripcion', 'ok' );
	}

	update_post_meta( $producto_id, '_cs_ml_actualizado', gmdate( 'c' ) );
}

/** Crea (POST) o actualiza (PUT) la descripción del ítem en MercadoLibre. */
function cs_ml_enviar_descripcion( $item_id, $descripcion, $crear ) {
	if ( '' === trim( (string) $descripcion ) ) {
		return array(
			'codigo' => 200,
			'datos'  => null,
			'error'  => '',
		);
	}
	$ruta = '/items/' . rawurlencode( $item_id ) . '/description';
	$body = array( 'plain_text' => $descripcion );

	return cs_ml_http( $crear ? 'POST' : 'PUT', $ruta, $body );
}

/**
 * Envía la descripción eligiendo el método según exista o no en el ítem:
 * PUT si ya tiene descripción, POST si el ítem se creó sin ella.
 */
function cs_ml_enviar_descripcion_auto( $item_id, $descripcion ) {
	if ( '' === trim( (string) $descripcion ) ) {
		return array(
			'codigo' => 200,
			'datos'  => null,
			'error'  => '',
		);
	}

	$actual = cs_ml_http( 'GET', '/items/' . rawurlencode( $item_id ) . '/description' );

	return cs_ml_enviar_descripcion( $item_id, $descripcion, ! cs_ml_es_ok( $actual ) );
}

/**
 * Datos para diagnosticar un rechazo de descripción (cuando ML responde
 * `item.description.type.invalid` sin más detalle).
 *
 * @param string $item_id Id del ítem en MercadoLibre.
 * @param string $texto   Texto plano que se intentó enviar.
 * @param array  $resp    Respuesta de cs_ml_http() del envío.
 * @return array
 */
function cs_ml_diag_descripcion( $item_id, $texto, $resp ) {
	$cuerpo = array( 'plain_text' => $texto );
	$json   = wp_json_encode( $cuerpo );

	$item = cs_ml_http( 'GET', '/items/' . rawurlencode( $item_id ) );
	$est  = 0;
	$sub  = array();
	if ( cs_ml_es_ok( $item ) && isset( $item['datos']['status'] ) ) {
		$est = (string) $item['datos']['status'];
		$sub = isset( $item['datos']['sub_status'] ) ? (array) $item['datos']['sub_status'] : array();
	}

	$raw = isset( $resp['datos'] ) ? wp_json_encode( $resp['datos'] ) : '';

	/* ML suele indicar la posición del problema: "references": ["plain_text[324]"]. */
	$en_torno = '';
	$codigo   = '';
	if ( ! empty( $resp['datos']['cause'] ) && is_array( $resp['datos']['cause'] ) ) {
		foreach ( $resp['datos']['cause'] as $causa ) {
			if ( empty( $causa['references'] ) || ! is_array( $causa['references'] ) ) {
				continue;
			}
			foreach ( $causa['references'] as $ref ) {
				if ( ! preg_match( '/\[(\d+)\]/', (string) $ref, $mm ) ) {
					continue;
				}
				$idx      = (int) $mm[1];
				$en_torno = mb_substr( $texto, max( 0, $idx - 40 ), 90 );
				$car      = mb_substr( $texto, $idx, 1 );
				if ( '' !== $car ) {
					$codigo = 'U+' . strtoupper( str_pad( dechex( mb_ord( $car, 'UTF-8' ) ), 4, '0', STR_PAD_LEFT ) ) . ' (' . $car . ')';
				}
				break 2;
			}
		}
	}

	/* Patrones que MercadoLibre también considera "no texto plano". */
	$urls = 'no';
	if ( preg_match_all( '#(?:https?://|www\.)\S+#i', $texto, $mu ) ) {
		$urls = implode( ' ', array_slice( $mu[0], 0, 3 ) );
	}

	return array(
		'codigo'    => isset( $resp['codigo'] ) ? (int) $resp['codigo'] : 0,
		'bytes'     => strlen( $texto ),
		'utf8'      => mb_check_encoding( $texto, 'UTF-8' ) ? 'si' : 'NO',
		'json'      => false === $json ? 'ERROR ' . json_last_error_msg() : (string) strlen( $json ) . ' bytes',
		'item'      => $est ? $est . ( $sub ? ' (' . implode( ',', $sub ) . ')' : '' ) : 'sin datos',
		'posicion'  => '' !== $en_torno ? str_replace( array( "\n", "\r" ), ' / ', $en_torno ) : 'sin referencia',
		'caracter'  => $codigo,
		'urls'      => $urls,
		'muestra'   => mb_substr( $texto, 0, 90 ),
		'final'     => mb_substr( $texto, -90 ),
		'respuesta' => is_string( $raw ) ? substr( $raw, 0, 300 ) : '',
	);
}

/**
 * Estado de catálogo de un ítem de MercadoLibre (cache 5 min).
 *
 * `listing` = true cuando el vendedor verificó el ítem ("Verificar producto")
 * y es una publicación de catálogo: título, atributos, fotos y descripción los
 * define el catálogo y solo se pueden cambiar precio y stock.
 *
 * @param string $item_id Id del ítem en MercadoLibre.
 * @return array{listing:bool,catalog_id:string}
 */
function cs_ml_item_info_catalogo( $item_id ) {
	$clave = 'cs_ml_itemcat_' . md5( (string) $item_id );
	$cache = get_transient( $clave );
	if ( is_array( $cache ) ) {
		return $cache;
	}

	$r = cs_ml_http( 'GET', '/items/' . rawurlencode( (string) $item_id ) );
	if ( ! cs_ml_es_ok( $r ) || empty( $r['datos'] ) || ! is_array( $r['datos'] ) ) {
		return array( 'listing' => false, 'catalog_id' => '' );
	}

	$info = array(
		'listing'    => ! empty( $r['datos']['catalog_listing'] ),
		'catalog_id' => (string) ( $r['datos']['catalog_product_id'] ?? '' ),
	);
	set_transient( $clave, $info, 5 * MINUTE_IN_SECONDS );

	return $info;
}

/**
 * Reenvía solo la descripción de un producto que ya tiene ítem en MercadoLibre.
 *
 * @param WC_Product $producto Producto.
 * @return array{ok:bool,estado:string,item_id:string,mensaje:string,chars:int,sospechosos:bool,raros:string[]}
 */
function cs_ml_reenviar_descripcion( $producto ) {
	$pid     = $producto->get_id();
	$item_id = cs_ml_item_id( $pid );
	$texto   = cs_ml_descripcion( $producto );
	$chars   = mb_strlen( $texto );
	/* Restos que MercadoLibre podría leer como HTML (ya no deberían quedar). */
	$sospechosos = (bool) preg_match( '/[<>]/', $texto );

	$base = array(
		'ok'          => false,
		'estado'      => '',
		'item_id'     => $item_id,
		'mensaje'     => '',
		'chars'       => $chars,
		'sospechosos' => $sospechosos,
		'raros'       => array(),
		'diag'        => array(),
	);

	if ( '' === $item_id ) {
		return array_merge(
			$base,
			array(
				'estado'  => 'sin_item',
				'item_id' => '',
				'mensaje' => 'El producto no tiene ítem en MercadoLibre: hay que publicarlo.',
			)
		);
	}

	if ( ! empty( cs_ml_item_info_catalogo( $item_id )['listing'] ) ) {
		return array_merge(
			$base,
			array(
				'estado'  => 'catalogo',
				'mensaje' => 'Publicación de catálogo: la descripción la define MercadoLibre.',
			)
		);
	}

	if ( 0 === $chars ) {
		return array_merge(
			$base,
			array(
				'estado' => 'sin_texto',
				'mensaje' => 'El producto no tiene descripción para enviar.',
			)
		);
	}

	$resp = cs_ml_enviar_descripcion_auto( $item_id, $texto );
	if ( ! cs_ml_es_ok( $resp ) ) {
		$error = cs_ml_errores_texto( $resp );
		cs_ml_guardar_estado( $pid, $item_id, 'error_descripcion', $error );

		/* Caracteres fuera de lo común, para diagnosticar si ML sigue rechazando. */
		$raros = array();
		if ( preg_match_all( '/[^\p{L}\p{N}\s.,;:!¡?¿()\-%\/+"\'«»]/u', $texto, $m ) ) {
			$raros = array_values( array_unique( $m[0] ) );
		}
		/* Ligaduras y caracteres de compatibilidad (U+FB00.., U+2000..2BFF, ancho completo). */
		if ( preg_match_all( '/[\x{FB00}-\x{FB06}\x{2000}-\x{2BFF}\x{FF00}-\x{FFEF}]/u', $texto, $m2 ) ) {
			$raros = array_values( array_unique( array_merge( $raros, $m2[0] ) ) );
		}
		$raros = array_slice( $raros, 0, 12 );

		return array_merge(
			$base,
			array(
				'estado'  => 'error_descripcion',
				'mensaje' => $error,
				'raros'   => $raros,
				'diag'    => cs_ml_diag_descripcion( $item_id, $texto, $resp ),
			)
		);
	}

	cs_ml_guardar_estado( $pid, $item_id, 'actualizado_descripcion' );
	return array_merge(
		$base,
		array(
			'ok'     => true,
			'estado' => 'descripcion_ok',
		)
	);
}

/**
 * Olvida el ítem de MercadoLibre de un producto (borra `_cs_ml_item_id` y los
 * metas de estado). Sirve para las publicaciones dadas de baja (p. ej. por
 * propiedad intelectual): la próxima publicación crea un ítem nuevo en vez de
 * intentar actualizar el que ya no existe.
 *
 * @param WC_Product $producto Producto.
 * @return array{ok:bool,estado:string,item_id:string,mensaje:string}
 */
function cs_ml_olvidar_item( $producto ) {
	$pid     = $producto->get_id();
	$item_id = cs_ml_item_id( $pid );

	if ( '' === $item_id ) {
		return array(
			'ok'      => false,
			'estado'  => 'sin_item',
			'item_id' => '',
			'mensaje' => 'El producto no tiene ítem de MercadoLibre guardado.',
		);
	}

	foreach ( array(
		'_cs_ml_item_id',
		'_cs_ml_status',
		'_cs_ml_descripcion',
		'_cs_ml_error',
		'_cs_ml_synced_price',
		'_cs_ml_synced_stock',
		'_cs_ml_synced_at',
		'_cs_ml_pausado_por_stock',
		'_cs_ml_actualizado',
	) as $clave ) {
		delete_post_meta( $pid, $clave );
	}

	return array(
		'ok'      => true,
		'estado'  => 'olvidado',
		'item_id' => $item_id,
		'mensaje' => 'Ítem ' . $item_id . ' olvidado: la próxima publicación crea uno nuevo.',
	);
}

/**
 * Valida un producto contra POST /items/validate (no crea nada).
 *
 * @param WC_Product $producto Producto.
 * @return array{ok:bool,categoria:string,attrs:int,mensaje:string,advertencias:string,avisos:array}
 */
function cs_ml_validar_producto( $producto ) {
	$item   = cs_ml_construir_item( $producto );
	$avisos = isset( $item['avisos'] ) ? (array) $item['avisos'] : array();

	if ( empty( $item['payload'] ) ) {
		return array(
			'ok'           => false,
			'categoria'    => '',
			'attrs'        => 0,
			'mensaje'      => 'Sin categoría de MercadoLibre: ' . implode( '; ', $avisos ),
			'advertencias' => '',
			'avisos'       => $avisos,
		);
	}

	$resp  = cs_ml_http( 'POST', '/items/validate', $item['payload'] );
	$ok    = cs_ml_es_ok( $resp ) || cs_ml_solo_avisos( $resp );
	$attrs = isset( $item['payload']['attributes'] ) ? count( $item['payload']['attributes'] ) : 0;

	/* En el caso "sólo avisos" se muestran solo las advertencias, sin el encabezado genérico de ML. */
	$advertencias = '';
	if ( $ok && ! cs_ml_es_ok( $resp ) ) {
		$partes = array();
		$causas = isset( $resp['datos']['cause'] ) && is_array( $resp['datos']['cause'] ) ? $resp['datos']['cause'] : array();
		foreach ( $causas as $causa ) {
			if ( ! is_array( $causa ) || empty( $causa['message'] ) ) {
				continue;
			}
			$partes[] = ( ! empty( $causa['code'] ) ? '[' . $causa['code'] . '] ' : '' ) . $causa['message'];
		}
		$advertencias = $partes ? implode( ' | ', $partes ) : cs_ml_errores_texto( $resp );
	}

	return array(
		'ok'           => $ok,
		'categoria'    => (string) $item['categoria']['id'],
		'attrs'        => $attrs,
		'mensaje'      => $ok ? '' : cs_ml_errores_texto( $resp ),
		'advertencias' => $advertencias,
		'avisos'       => $avisos,
	);
}

/**
 * Publica un producto: crea el ítem si no tiene _cs_ml_item_id, o lo actualiza.
 *
 * @param WC_Product $producto Producto.
 * @return array{ok:bool,estado:string,item_id:string,mensaje:string,avisos:array}
 */
function cs_ml_publicar_producto( $producto ) {
	$item   = cs_ml_construir_item( $producto );
	$avisos = isset( $item['avisos'] ) ? (array) $item['avisos'] : array();
	$pid    = $producto->get_id();

	if ( empty( $item['payload'] ) ) {
		cs_ml_guardar_estado( $pid, '', 'error', 'Sin categoría de MercadoLibre' );
		return array(
			'ok'      => false,
			'estado'  => 'sin_categoria',
			'item_id' => '',
			'mensaje' => 'Sin categoría de MercadoLibre: ' . implode( '; ', $avisos ),
			'avisos'  => $avisos,
		);
	}

	/* El id de ítem de ML es alfanumérico (ej. MLC1234567890). */
	$item_id = trim( (string) get_post_meta( $pid, '_cs_ml_item_id', true ) );

	if ( '' !== $item_id ) {
		$cat_info    = cs_ml_item_info_catalogo( $item_id );
		$es_catalogo = ! empty( $cat_info['listing'] );

		/*
		 * Si el vendedor verificó el ítem en MercadoLibre, es publicación de
		 * catálogo: título, atributos, fotos y descripción los define el
		 * catálogo; solo precio y stock se pueden editar.
		 */
		if ( $es_catalogo && '' !== $cat_info['catalog_id'] ) {
			update_post_meta( $pid, '_cs_ml_catalog_product_id', $cat_info['catalog_id'] );
		}

		$cuerpo = array(
			'price'              => $item['payload']['price'],
			'available_quantity' => $item['payload']['available_quantity'],
		);
		if ( ! $es_catalogo ) {
			$cuerpo['pictures'] = $item['payload']['pictures'];
			if ( isset( $item['payload']['attributes'] ) ) {
				$cuerpo['attributes'] = $item['payload']['attributes'];
			}
		}

		$resp = cs_ml_http( 'PUT', '/items/' . $item_id, $cuerpo );
		if ( ! cs_ml_es_ok( $resp ) ) {
			$error = cs_ml_errores_texto( $resp );
			cs_ml_guardar_estado( $pid, $item_id, 'error', $error );
			return array(
				'ok'      => false,
				'estado'  => 'error',
				'item_id' => $item_id,
				'mensaje' => $error,
				'avisos'  => $avisos,
			);
		}

		if ( ! $es_catalogo ) {
			$desc = cs_ml_enviar_descripcion_auto( $item_id, $item['descripcion'] );
			if ( ! cs_ml_es_ok( $desc ) ) {
				$error = cs_ml_errores_texto( $desc );
				cs_ml_guardar_estado( $pid, $item_id, 'error_descripcion', $error );
				return array(
					'ok'      => false,
					'estado'  => 'error_descripcion',
					'item_id' => $item_id,
					'mensaje' => 'Ítem actualizado, pero falló la descripción: ' . $error,
					'avisos'  => $avisos,
				);
			}
		}

		cs_ml_guardar_estado( $pid, $item_id, 'actualizado', '', $item['payload'] );
		return array(
			'ok'      => true,
			'estado'  => 'actualizado',
			'item_id' => $item_id,
			'mensaje' => $es_catalogo ? 'Ítem de catálogo: solo se actualizaron precio y stock.' : '',
			'avisos'  => $avisos,
		);
	}

	$resp = cs_ml_http( 'POST', '/items', $item['payload'] );
	if ( ! cs_ml_es_ok( $resp ) || empty( $resp['datos']['id'] ) ) {
		$error = cs_ml_errores_texto( $resp );
		cs_ml_guardar_estado( $pid, '', 'error', $error );
		return array(
			'ok'      => false,
			'estado'  => 'error',
			'item_id' => '',
			'mensaje' => $error,
			'avisos'  => $avisos,
		);
	}

	$nuevo_id = (string) $resp['datos']['id'];
	$desc     = cs_ml_enviar_descripcion( $nuevo_id, $item['descripcion'], true );
	if ( ! cs_ml_es_ok( $desc ) ) {
		$error = cs_ml_errores_texto( $desc );
		cs_ml_guardar_estado( $pid, $nuevo_id, 'error_descripcion', $error );
		return array(
			'ok'      => false,
			'estado'  => 'error_descripcion',
			'item_id' => $nuevo_id,
			'mensaje' => 'Ítem creado, pero falló la descripción: ' . $error,
			'avisos'  => $avisos,
		);
	}

	cs_ml_guardar_estado( $pid, $nuevo_id, 'creado', '', $item['payload'] );
	return array(
		'ok'      => true,
		'estado'  => 'creado',
		'item_id' => $nuevo_id,
		'mensaje' => '',
		'avisos'  => $avisos,
	);
}

/** Productos publicados de WooCommerce, en orden de ID. */
function cs_ml_productos_publicados( $limite = 0 ) {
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

	return $limite > 0 ? array_slice( $ids, 0, (int) $limite ) : $ids;
}
