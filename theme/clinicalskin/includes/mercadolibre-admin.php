<?php
/**
 * Panel de administración de MercadoLibre (producción sin WP-CLI).
 *
 * Agrega el menú "MercadoLibre" en wp-admin con:
 *  - credenciales de la app (client_id, client_secret, redirect_uri);
 *  - autorización OAuth: enlace para autorizar y captura automática del "code"
 *    en la URL de retorno (https://www.clinicalskin.cl/mercadolibre-oauth),
 *    con formulario de respaldo para pegar el code a mano;
 *  - acciones "Validar catálogo" y "Publicar catálogo" (una llamada AJAX por
 *    producto con barra de avance) y "Sincronizar stock y pedidos";
 *  - tabla con el estado de MercadoLibre de cada producto.
 *
 * Requiere mercadolibre.php, mercadolibre-mapeo.php y mercadolibre-publicar.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'cs_ml_publicar_producto' ) ) {
	$cs_ml_publicar = __DIR__ . '/mercadolibre-publicar.php';
	if ( is_readable( $cs_ml_publicar ) ) {
		require_once $cs_ml_publicar;
	}
}

define( 'CS_ML_ADMIN_PAGINA', 'cs-mercadolibre' );
define( 'CS_ML_ADMIN_CAP', 'manage_options' );

/* ==================== Captura del retorno de OAuth ==================== */

/**
 * Intercepta la URL de retorno configurada (p. ej. /mercadolibre-oauth?code=...)
 * y canjea el code por tokens. Corre en `init`, antes del ruteo de WordPress,
 * así que la página no necesita existir.
 */
function cs_ml_admin_capturar_oauth() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- retorno OAuth de MercadoLibre.
	$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$desc = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';

	if ( '' === $code && '' === $error ) {
		return;
	}

	$creds    = cs_ml_credenciales();
	$ruta     = (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
	$esperada = $creds['redirect_uri'] ? (string) wp_parse_url( $creds['redirect_uri'], PHP_URL_PATH ) : '';

	if ( '/mercadolibre-oauth' !== $ruta && ( '' === $esperada || $esperada !== $ruta ) ) {
		return;
	}

	$destino = admin_url( 'admin.php?page=' . CS_ML_ADMIN_PAGINA );

	if ( '' !== $error ) {
		wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'error:' . rawurlencode( $error . ( $desc ? ' - ' . $desc : '' ) ), $destino ) );
		exit;
	}

	$tokens = cs_ml_canjear_code( $code );
	if ( is_wp_error( $tokens ) ) {
		wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'error:' . rawurlencode( $tokens->get_error_message() ), $destino ) );
		exit;
	}

	wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'ok:autorizado', $destino ) );
	exit;
}
add_action( 'init', 'cs_ml_admin_capturar_oauth', 1 );

/* ==================== Menú ==================== */

function cs_ml_admin_menu() {
	add_menu_page(
		'MercadoLibre',
		'MercadoLibre',
		CS_ML_ADMIN_CAP,
		CS_ML_ADMIN_PAGINA,
		'cs_ml_admin_pagina',
		'dashicons-cart',
		56
	);
}
add_action( 'admin_menu', 'cs_ml_admin_menu' );

/* ==================== Acciones (admin-post) ==================== */

/** Guarda las credenciales de la app en opciones de WordPress. */
function cs_ml_admin_guardar_credenciales() {
	if ( ! current_user_can( CS_ML_ADMIN_CAP ) ) {
		wp_die( 'Sin permisos.' );
	}
	check_admin_referer( 'cs_ml_credenciales' );

	$campos = array(
		'cs_ml_client_id'     => 'client_id',
		'cs_ml_client_secret' => 'client_secret',
		'cs_ml_redirect_uri'  => 'redirect_uri',
	);
	foreach ( $campos as $opcion => $post ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado arriba.
		if ( ! isset( $_POST[ $post ] ) ) {
			continue;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$valor = trim( sanitize_text_field( wp_unslash( $_POST[ $post ] ) ) );

		// El secreto no se muestra en el formulario: vacío significa "no cambiar".
		if ( 'cs_ml_client_secret' === $opcion && '' === $valor ) {
			continue;
		}

		if ( '' === $valor ) {
			delete_option( $opcion );
		} else {
			update_option( $opcion, $valor, false );
		}
	}

	wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'ok:credenciales', admin_url( 'admin.php?page=' . CS_ML_ADMIN_PAGINA ) ) );
	exit;
}
add_action( 'admin_post_cs_ml_guardar_credenciales', 'cs_ml_admin_guardar_credenciales' );

/** Canjea un code pegado a mano (respaldo por si la URL de retorno no se puede capturar). */
function cs_ml_admin_code_manual() {
	if ( ! current_user_can( CS_ML_ADMIN_CAP ) ) {
		wp_die( 'Sin permisos.' );
	}
	check_admin_referer( 'cs_ml_code_manual' );

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado arriba.
	$code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
	$destino = admin_url( 'admin.php?page=' . CS_ML_ADMIN_PAGINA );

	if ( '' === trim( $code ) ) {
		wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'error:' . rawurlencode( 'Falta el code.' ), $destino ) );
		exit;
	}

	$tokens = cs_ml_canjear_code( $code );
	if ( is_wp_error( $tokens ) ) {
		wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'error:' . rawurlencode( $tokens->get_error_message() ), $destino ) );
		exit;
	}

	wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'ok:autorizado', $destino ) );
	exit;
}
add_action( 'admin_post_cs_ml_code_manual', 'cs_ml_admin_code_manual' );

/** Borra los tokens guardados (para volver a autorizar con otra cuenta). */
function cs_ml_admin_desautorizar() {
	if ( ! current_user_can( CS_ML_ADMIN_CAP ) ) {
		wp_die( 'Sin permisos.' );
	}
	check_admin_referer( 'cs_ml_desautorizar' );

	delete_option( CS_ML_OPT_TOKEN );

	wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'ok:desautorizado', admin_url( 'admin.php?page=' . CS_ML_ADMIN_PAGINA ) ) );
	exit;
}
add_action( 'admin_post_cs_ml_desautorizar', 'cs_ml_admin_desautorizar' );

/** Activa o desactiva el uso de la descripción propia en MercadoLibre. */
function cs_ml_admin_guardar_opciones() {
	if ( ! current_user_can( CS_ML_ADMIN_CAP ) ) {
		wp_die( 'Sin permisos.' );
	}
	check_admin_referer( 'cs_ml_opciones' );

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado arriba.
	$propia = ! empty( $_POST['descripcion_propia'] ) ? '1' : '0';
	update_option( 'cs_ml_descripcion_propia', $propia, false );

	wp_safe_redirect( add_query_arg( 'cs_ml_aviso', 'ok:opciones', admin_url( 'admin.php?page=' . CS_ML_ADMIN_PAGINA ) ) );
	exit;
}
add_action( 'admin_post_cs_ml_guardar_opciones', 'cs_ml_admin_guardar_opciones' );

/* ==================== AJAX: un producto por vez ==================== */

/**
 * Procesa un producto (validar | publicar) o la sincronización completa.
 * Se llama una vez por producto desde el panel para no exceder el tiempo de
 * ejecución del hosting ni el límite de llamadas de MercadoLibre.
 */
function cs_ml_admin_ajax_procesar() {
	if ( ! current_user_can( CS_ML_ADMIN_CAP ) ) {
		wp_send_json_error( array( 'mensaje' => 'Sin permisos.' ), 403 );
	}
	check_ajax_referer( 'cs_ml_panel', 'nonce' );

	$modo = isset( $_POST['modo'] ) ? sanitize_key( wp_unslash( $_POST['modo'] ) ) : '';

	if ( 'sincronizar' === $modo ) {
		$r = cs_ml_sincronizar_todo( true, 'panel' );
		wp_send_json_success(
			array(
				'ok'      => true,
				'estado'  => 'sincronizado',
				'mensaje' => sprintf(
					'Productos: %d | cambios: %d | errores: %d | pedidos ML: %d',
					isset( $r['productos'] ) ? (int) $r['productos'] : 0,
					isset( $r['cambios'] ) ? (int) $r['cambios'] : 0,
					isset( $r['errores'] ) ? (int) $r['errores'] : 0,
					isset( $r['pedidos_ml'] ) ? (int) $r['pedidos_ml'] : 0
				),
			)
		);
	}

	$sku = isset( $_POST['sku'] ) ? sanitize_text_field( wp_unslash( $_POST['sku'] ) ) : '';
	$id  = $sku ? wc_get_product_id_by_sku( $sku ) : 0;
	if ( ! $id ) {
		wp_send_json_error( array( 'sku' => $sku, 'mensaje' => 'No existe un producto con ese SKU.' ) );
	}

	$producto = wc_get_product( $id );
	if ( ! $producto ) {
		wp_send_json_error( array( 'sku' => $sku, 'mensaje' => 'No se pudo cargar el producto.' ) );
	}

	if ( 'validar' === $modo ) {
		$r = cs_ml_validar_producto( $producto );
		wp_send_json_success(
			array(
				'sku'       => $sku,
				'ok'        => (bool) $r['ok'],
				'estado'    => $r['ok'] ? 'validado' : 'invalido',
				'item_id'   => cs_ml_item_id( $id ),
				'mensaje'   => $r['ok'] ? ( '' !== $r['advertencias'] ? $r['advertencias'] : '' ) : $r['mensaje'],
				'avisos'    => $r['avisos'],
			)
		);
	}

	if ( 'publicar' === $modo ) {
		$r = cs_ml_publicar_producto( $producto );
		wp_send_json_success(
			array(
				'sku'     => $sku,
				'ok'      => (bool) $r['ok'],
				'estado'  => $r['estado'],
				'item_id' => $r['item_id'],
				'mensaje' => $r['mensaje'],
				'avisos'  => $r['avisos'],
			)
		);
	}

	/* Publicar en el catálogo de ML: se guarda (o borra) el catalog_product_id del producto. */
	if ( 'catalogo' === $modo ) {
		$cat = isset( $_POST['catalogo'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['catalogo'] ) ) ) ) : '';
		if ( '' !== $cat && ! preg_match( '/^MLC\d+$/', $cat ) ) {
			wp_send_json_error( array( 'sku' => $sku, 'mensaje' => 'El catalog_product_id debe tener la forma MLC12345678.' ) );
		}

		if ( '' === $cat ) {
			delete_post_meta( $id, '_cs_ml_catalog_product_id' );
			wp_send_json_success(
				array(
					'sku'     => $sku,
					'ok'      => true,
					'estado'  => 'catalogo_borrado',
					'item_id' => cs_ml_item_id( $id ),
					'mensaje' => 'Se quitó el catálogo de ML: se publicará como ítem propio.',
					'avisos'  => array(),
				)
			);
		}

		update_post_meta( $id, '_cs_ml_catalog_product_id', $cat );
		wp_send_json_success(
			array(
				'sku'     => $sku,
				'ok'      => true,
				'estado'  => 'catalogo_asignado',
				'item_id' => cs_ml_item_id( $id ),
				'mensaje' => "Catálogo {$cat} asignado (se publica con los datos oficiales de ML).",
				'avisos'  => array(),
			)
		);
	}

	/* Buscar el producto de catálogo de ML por GTIN (para publicar en catálogo). */
	if ( 'buscar_catalogo' === $modo ) {
		$gtin = cs_ml_gtin( $producto );
		if ( '' === $gtin ) {
			wp_send_json_error( array( 'sku' => $sku, 'mensaje' => 'El producto no tiene GTIN cargado.' ) );
		}

		$datos = null;
		for ( $intento = 0; $intento < 5; $intento++ ) {
			$r = cs_ml_http( 'GET', '/products/search?site_id=' . CS_ML_SITE . '&q=' . rawurlencode( $gtin ) . '&limit=3' );
			if ( cs_ml_es_ok( $r ) ) {
				$datos = (array) ( $r['datos']['results'] ?? array() );
				break;
			}
			$msg = is_array( $r['datos'] ) && isset( $r['datos']['message'] ) ? (string) $r['datos']['message'] : '';
			if ( 429 === (int) $r['codigo'] || 'local_rate_limited' === $msg ) {
				sleep( 2 );
				continue;
			}
			break;
		}

		if ( ! is_array( $datos ) ) {
			wp_send_json_success(
				array(
					'sku'        => $sku,
					'ok'         => false,
					'estado'     => 'catalogo_sin_respuesta',
					'mensaje'    => 'MercadoLibre no respondió la búsqueda por GTIN; reintenta.',
					'avisos'     => array(),
					'candidatos' => array(),
				)
			);
		}

		$candidatos = array();
		foreach ( $datos as $p ) {
			if ( empty( $p['id'] ) ) {
				continue;
			}
			$candidatos[] = array(
				'id'     => (string) $p['id'],
				'nombre' => (string) ( $p['name'] ?? '' ),
			);
		}

		wp_send_json_success(
			array(
				'sku'        => $sku,
				'ok'         => ! empty( $candidatos ),
				'estado'     => $candidatos ? 'catalogo_encontrado' : 'catalogo_no_encontrado',
				'mensaje'    => $candidatos ? '' : ( 'Sin catálogo para el GTIN ' . $gtin . ' (se publica como ítem propio).' ),
				'avisos'     => array(),
				'candidatos' => $candidatos,
			)
		);
	}

	if ( 'descripcion' === $modo ) {
		$r = cs_ml_reenviar_descripcion( $producto );
		wp_send_json_success(
			array(
				'sku'         => $sku,
				'ok'          => (bool) $r['ok'],
				'estado'      => $r['estado'],
				'item_id'     => $r['item_id'],
				'mensaje'     => $r['mensaje'],
				'avisos'      => array(),
				'chars'       => (int) $r['chars'],
				'sospechosos' => (bool) $r['sospechosos'],
				'raros'       => isset( $r['raros'] ) ? (array) $r['raros'] : array(),
				'diag'        => isset( $r['diag'] ) ? (array) $r['diag'] : array(),
			)
		);
	}

	if ( 'olvidar' === $modo ) {
		$r = cs_ml_olvidar_item( $producto );
		wp_send_json_success(
			array(
				'sku'     => $sku,
				'ok'      => (bool) $r['ok'],
				'estado'  => $r['estado'],
				'item_id' => $r['item_id'],
				'mensaje' => $r['mensaje'],
				'avisos'  => array(),
			)
		);
	}

	wp_send_json_error( array( 'sku' => $sku, 'mensaje' => 'Modo desconocido.' ) );
}
add_action( 'wp_ajax_cs_ml_procesar', 'cs_ml_admin_ajax_procesar' );

/* ==================== Página ==================== */

function cs_ml_admin_pagina() {
	if ( ! current_user_can( CS_ML_ADMIN_CAP ) ) {
		return;
	}

	$creds  = cs_ml_credenciales();
	$estado = cs_ml_estado_tokens();
	$url    = cs_ml_authorize_url();

	$productos = wc_get_products(
		array(
			'limit'   => -1,
			'status'  => 'publish',
			'orderby' => 'ID',
			'order'   => 'ASC',
		)
	);
	$skus = array();
	$skus_descripcion = array();
	foreach ( $productos as $p ) {
		if ( ! $p->get_sku() ) {
			continue;
		}
		$skus[] = $p->get_sku();
		/* Ítems a los que MercadoLibre les rechazó la descripción (o quedó pendiente). */
		$pid = $p->get_id();
		if ( cs_ml_item_id( $pid ) && ( 'error' === (string) get_post_meta( $pid, '_cs_ml_descripcion', true ) || 'error_descripcion' === (string) get_post_meta( $pid, '_cs_ml_status', true ) ) ) {
			$skus_descripcion[] = $p->get_sku();
		}
	}

	$aviso = isset( $_GET['cs_ml_aviso'] ) ? sanitize_text_field( wp_unslash( $_GET['cs_ml_aviso'] ) ) : '';
	?>
	<div class="wrap">
		<h1>MercadoLibre Chile</h1>

		<?php if ( '' !== $aviso ) : ?>
			<?php
			$es_ok = 0 === strpos( $aviso, 'ok:' );
			$texto = substr( $aviso, strpos( $aviso, ':' ) + 1 );
			$mapa  = array(
				'autorizado'    => 'App autorizada y tokens guardados.',
				'credenciales'  => 'Credenciales guardadas.',
				'desautorizado' => 'Tokens borrados. Hay que volver a autorizar.',
				'opciones'      => 'Opciones guardadas.',
			);
			$texto = isset( $mapa[ $texto ] ) ? $mapa[ $texto ] : $texto;
			?>
			<div class="notice <?php echo $es_ok ? 'notice-success' : 'notice-error'; ?> is-dismissible">
				<p><?php echo esc_html( $texto ); ?></p>
			</div>
		<?php endif; ?>

		<h2>1. Estado</h2>
		<table class="widefat striped" style="max-width:820px">
			<tbody>
				<tr>
					<th style="width:240px">Credenciales</th>
					<td>
						<?php if ( defined( 'CS_ML_CLIENT_ID' ) ) : ?>
							Definidas como constantes en <code>wp-config.php</code>.
						<?php else : ?>
							client_id: <code><?php echo esc_html( $creds['client_id'] ? $creds['client_id'] : '—' ); ?></code> ·
							client_secret: <code><?php echo $creds['client_secret'] ? '••••••••' : '—'; ?></code><br>
							redirect_uri: <code><?php echo esc_html( $creds['redirect_uri'] ? $creds['redirect_uri'] : '—' ); ?></code>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>Autorización</th>
					<td>
						<?php if ( empty( $estado['autorizado'] ) ) : ?>
							<strong>Sin autorizar.</strong> Usa el paso 3.
						<?php else : ?>
							Autorizada · cuenta (user_id) <code><?php echo esc_html( $estado['user_id'] ); ?></code><br>
							access_token: <code><?php echo esc_html( $estado['access_token'] ); ?></code> ·
							<?php if ( ! empty( $estado['vigente'] ) ) : ?>
								vence en <?php echo (int) max( 0, ( (int) $estado['expira'] - time() ) / 60 ); ?> min (se renueva solo).
							<?php else : ?>
								vencido (se renueva solo al usarlo).
							<?php endif; ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th>Webhook (pedidos)</th>
					<td><code><?php echo esc_html( rest_url( 'cs/v1/mercadolibre' ) ); ?></code></td>
				</tr>
				<tr>
					<th>Próxima conciliación (WP-Cron)</th>
					<td>
						<?php
						$prox = wp_next_scheduled( 'cs_ml_sincronizar_evento' );
						echo $prox ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $prox ), 'Y-m-d H:i:s' ) ) : 'no programada';
						?>
					</td>
				</tr>
				<tr>
					<th>Última conciliación</th>
					<td>
						<?php
						$ult = get_option( 'cs_ml_ultima_conciliacion', array() );
						if ( ! is_array( $ult ) || empty( $ult['cuando'] ) ) {
							echo 'nunca (el cron no ha corrido o no se sincronizó a mano)';
						} else {
							printf(
								'%s · hace %s min · origen: <code>%s</code><br>productos: %d · cambios: %d · errores: %d · pedidos ML: %d',
								esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $ult['cuando'] ), 'Y-m-d H:i' ) ),
								esc_html( (string) max( 0, (int) round( ( time() - (int) $ult['cuando'] ) / 60 ) ) ),
								esc_html( isset( $ult['origen'] ) ? (string) $ult['origen'] : '—' ),
								isset( $ult['productos'] ) ? (int) $ult['productos'] : 0,
								isset( $ult['cambios'] ) ? (int) $ult['cambios'] : 0,
								isset( $ult['errores'] ) ? (int) $ult['errores'] : 0,
								isset( $ult['pedidos_ml'] ) ? (int) $ult['pedidos_ml'] : 0
							);
						}
						?>
					</td>
				</tr>
				<tr>
					<th>Productos publicados</th>
					<td><?php echo (int) count( $skus ); ?></td>
				</tr>
			</tbody>
		</table>

		<h2>2. Credenciales de la app</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:820px">
			<input type="hidden" name="action" value="cs_ml_guardar_credenciales">
			<?php wp_nonce_field( 'cs_ml_credenciales' ); ?>
			<table class="form-table">
				<tr>
					<th><label for="cs_ml_client_id">client_id (App ID)</label></th>
					<td><input type="text" class="regular-text" id="cs_ml_client_id" name="client_id" value="<?php echo esc_attr( $creds['client_id'] ); ?>" autocomplete="off"></td>
				</tr>
				<tr>
					<th><label for="cs_ml_client_secret">client_secret</label></th>
					<td>
						<input type="password" class="regular-text" id="cs_ml_client_secret" name="client_secret" value="" placeholder="<?php echo $creds['client_secret'] ? 'guardado (dejar vacío para no cambiarlo)' : ''; ?>" autocomplete="new-password">
						<p class="description">Sólo se guarda si escribes uno nuevo.</p>
					</td>
				</tr>
				<tr>
					<th><label for="cs_ml_redirect_uri">redirect_uri</label></th>
					<td><input type="text" class="regular-text" id="cs_ml_redirect_uri" name="redirect_uri" value="<?php echo esc_attr( $creds['redirect_uri'] ); ?>"></td>
				</tr>
			</table>
			<?php submit_button( 'Guardar credenciales' ); ?>
		</form>

		<h2>3. Autorización de la cuenta vendedora</h2>
		<p>
			<?php if ( is_wp_error( $url ) ) : ?>
				<em>Falta completar client_id y redirect_uri para generar el enlace.</em>
			<?php else : ?>
				<a class="button button-primary" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">Autorizar con MercadoLibre</a>
				<span class="description">Abre el enlace con la cuenta vendedora y acepta. La vuelta a <code><?php echo esc_html( $creds['redirect_uri'] ); ?></code> guarda los tokens automáticamente.</span>
			<?php endif; ?>
		</p>
		<details style="max-width:820px;margin-bottom:12px">
			<summary>Si la vuelta no guardó los tokens, pega el <code>code</code> a mano</summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px">
				<input type="hidden" name="action" value="cs_ml_code_manual">
				<?php wp_nonce_field( 'cs_ml_code_manual' ); ?>
				<input type="text" class="regular-text" name="code" placeholder="TG-...">
				<?php submit_button( 'Canjear code', 'secondary', 'submit', false ); ?>
			</form>
		</details>
		<?php if ( ! empty( $estado['autorizado'] ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:16px">
				<input type="hidden" name="action" value="cs_ml_desautorizar">
				<?php wp_nonce_field( 'cs_ml_desautorizar' ); ?>
				<?php submit_button( 'Borrar tokens y volver a autorizar', 'delete', 'submit', false ); ?>
			</form>
		<?php endif; ?>

		<h2>4. Acciones sobre el catálogo</h2>
		<p>
			<button type="button" class="button button-primary" id="cs-ml-validar">Validar catálogo (no publica)</button>
			<button type="button" class="button" id="cs-ml-publicar">Publicar / actualizar catálogo</button>
			<button type="button" class="button" id="cs-ml-descripcion"<?php echo $skus_descripcion ? '' : ' disabled'; ?>>Reenviar descripción (<?php echo (int) count( $skus_descripcion ); ?>)</button>
			<button type="button" class="button" id="cs-ml-sincronizar">Sincronizar stock y pedidos</button>
			<button type="button" class="button" id="cs-ml-detener" disabled>Detener</button>
			<span class="spinner" id="cs-ml-spinner" style="float:none;margin:0 4px"></span>
		</p>
		<p>
			<label for="cs-ml-skus">SKU para las acciones puntuales (opcional):</label>
			<input type="text" id="cs-ml-skus" class="regular-text" style="width:340px" placeholder="CS-ISD-007, CS-WEB-009, CS-ISD-034">
			<span class="description">Se usan en <em>Publicar</em> (si está vacío, todo el catálogo), <em>Reenviar descripción</em> (si está vacío, los detectados con error) y <em>Olvidar ítem ML</em>.</span>
		</p>
		<p>
			<button type="button" class="button" id="cs-ml-olvidar" disabled>Olvidar ítem ML de esos SKU</button>
			<span class="description">Borra el <code>_cs_ml_item_id</code> guardado: la próxima publicación crea una publicación nueva (útil para ítems dados de baja).</span>
		</p>
		<p>
			<button type="button" class="button" id="cs-ml-buscar-catalogo" disabled>Buscar catálogo ML por GTIN</button>
			<span class="description">Busca el producto de catálogo oficial de MercadoLibre para los SKU del campo (usa el GTIN del producto).</span>
		</p>
		<p>
			<label for="cs-ml-catalogo">catalog_product_id para los SKU del campo:</label>
			<input type="text" id="cs-ml-catalogo" class="regular-text" style="width:180px" placeholder="MLC19754991">
			<button type="button" class="button" id="cs-ml-asignar-catalogo" disabled>Asignar catálogo</button>
			<span class="description">Se aplica a todos los SKU escritos arriba (<strong>vacío = quitar el catálogo</strong>). Con catálogo asignado se publica <strong>en el catálogo de ML</strong> (título, atributos y fotos oficiales): para ítems finalizados por “los datos no coinciden con el producto original”.</span>
		</p>
		<p class="description" id="cs-ml-progreso">Sin ejecutar.</p>
		<pre id="cs-ml-salida" style="max-width:1100px;max-height:260px;overflow:auto;background:#fff;border:1px solid #c3c4c7;padding:8px;display:none"></pre>

		<h2>4b. Descripción que se envía a MercadoLibre</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:820px">
			<input type="hidden" name="action" value="cs_ml_guardar_opciones">
			<?php wp_nonce_field( 'cs_ml_opciones' ); ?>
			<p>
				<label>
					<input type="checkbox" name="descripcion_propia" value="1" <?php checked( get_option( 'cs_ml_descripcion_propia', '1' ), '1' ); ?>>
					Usar <strong>descripción propia</strong> (campos del catálogo: resumen + modo de uso + ingredientes)
				</label>
			</p>
			<p class="description">
				Recomendado: los textos largos de la descripción de WordPress suelen venir copiados de
				sitios de marca y MercadoLibre da de baja esas publicaciones por propiedad intelectual.
				Si se desmarca, se envía la descripción de WordPress (como hasta ahora). Después de
				cambiar la opción hay que reenviar las descripciones para que se aplique.
			</p>
			<?php submit_button( 'Guardar opción', 'secondary', 'submit', false ); ?>
		</form>

		<h2>5. Estado de los productos</h2>
		<table class="widefat striped" style="max-width:1100px">
			<thead>
				<tr>
					<th>SKU</th>
					<th>Producto</th>
					<th>Item ML</th>
					<th>Estado</th>
					<th>Desc.</th>
					<th>Último cambio</th>
					<th>Detalle</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $productos as $p ) : ?>
					<?php
					$pid    = $p->get_id();
					$item   = cs_ml_item_id( $pid );
					$est    = (string) get_post_meta( $pid, '_cs_ml_status', true );
					$desc   = (string) get_post_meta( $pid, '_cs_ml_descripcion', true );
					$error  = (string) get_post_meta( $pid, '_cs_ml_error', true );
					$cuando = (string) get_post_meta( $pid, '_cs_ml_actualizado', true );
					?>
					<tr>
						<td style="white-space:nowrap"><code><?php echo esc_html( (string) $p->get_sku() ); ?></code></td>
						<td><?php echo esc_html( $p->get_name() ); ?></td>
						<td><?php echo $item ? '<code>' . esc_html( $item ) . '</code>' : '—'; ?></td>
						<td><?php echo $est ? esc_html( $est ) : '—'; ?></td>
						<td style="color:<?php echo 'error' === $desc ? '#b32d2e' : 'inherit'; ?>"><?php echo $desc ? esc_html( $desc ) : '—'; ?></td>
						<td>
							<?php
							echo $cuando ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', strtotime( $cuando ) ), 'Y-m-d H:i' ) ) : '—';
							?>
						</td>
						<td style="color:#b32d2e"><?php echo esc_html( $error ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>

	<script>
	( function () {
		var skus = <?php echo wp_json_encode( array_values( $skus ) ); ?>;
		var skusDescripcion = <?php echo wp_json_encode( array_values( $skus_descripcion ) ); ?>;
		var nonce = <?php echo wp_json_encode( wp_create_nonce( 'cs_ml_panel' ) ); ?>;
		var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;

		var spinner = document.getElementById( 'cs-ml-spinner' );
		var progreso = document.getElementById( 'cs-ml-progreso' );
		var salida = document.getElementById( 'cs-ml-salida' );
		var botones = [ 'cs-ml-validar', 'cs-ml-publicar', 'cs-ml-sincronizar' ].map( function ( id ) {
			return document.getElementById( id );
		} );
		var botonDescripcion = document.getElementById( 'cs-ml-descripcion' );
		var botonOlvidar = document.getElementById( 'cs-ml-olvidar' );
		var botonBuscarCatalogo = document.getElementById( 'cs-ml-buscar-catalogo' );
		var botonAsignarCatalogo = document.getElementById( 'cs-ml-asignar-catalogo' );
		var inputCatalogo = document.getElementById( 'cs-ml-catalogo' );
		var inputSkus = document.getElementById( 'cs-ml-skus' );
		var botonDetener = document.getElementById( 'cs-ml-detener' );
		var detenido = false;

		function skusManuales() {
			return ( inputSkus.value || '' )
				.split( /[\s,;]+/ )
				.map( function ( s ) {
					return s.trim();
				} )
				.filter( function ( s ) {
					return s.length > 0;
				} );
		}

		function puedeDescripcion() {
			return skusManuales().length > 0 || skusDescripcion.length > 0;
		}

		function actualizarBotones() {
			if ( spinner.classList.contains( 'is-active' ) ) {
				return;
			}
			var manuales = skusManuales().length;
			botonDescripcion.disabled = ! puedeDescripcion();
			botonOlvidar.disabled = manuales === 0;
			botonBuscarCatalogo.disabled = manuales === 0;
			botonAsignarCatalogo.disabled = manuales === 0;
		}

		inputSkus.addEventListener( 'input', actualizarBotones );
		inputCatalogo.addEventListener( 'input', actualizarBotones );

		botonDetener.addEventListener( 'click', function () {
			detenido = true;
			botonDetener.disabled = true;
			progreso.textContent += ' — deteniendo…';
		} );

		function ocupado( si ) {
			botones.forEach( function ( b ) {
				b.disabled = si;
			} );
			botonDetener.disabled = ! si;
			spinner.classList.toggle( 'is-active', si );
			if ( ! si ) {
				actualizarBotones();
			} else {
				botonDescripcion.disabled = true;
				botonOlvidar.disabled = true;
				botonBuscarCatalogo.disabled = true;
				botonAsignarCatalogo.disabled = true;
			}
		}

		function linea( texto ) {
			salida.style.display = 'block';
			salida.textContent += texto + '\n';
			salida.scrollTop = salida.scrollHeight;
		}

		function llamar( datos ) {
			var body = new URLSearchParams();
			body.set( 'action', 'cs_ml_procesar' );
			body.set( 'nonce', nonce );
			Object.keys( datos ).forEach( function ( k ) {
				body.set( k, datos[ k ] );
			} );
			return fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( r ) {
				return r.json();
			} );
		}

		function lote( modo, etiqueta, lista, extra ) {
			lista = lista || skus;
			if ( ! lista.length ) {
				return;
			}
			detenido = false;
			ocupado( true );
			salida.textContent = '';
			progreso.textContent = etiqueta + ': 0 / ' + lista.length;
			var i = 0;
			var ok = 0;
			var mal = 0;

			function siguiente() {
				if ( detenido ) {
					progreso.textContent = etiqueta + ' detenido en ' + i + ' / ' + lista.length + ': ' + ok + ' OK · ' + mal + ' con problemas. Recarga la página para ver la tabla actualizada.';
					ocupado( false );
					return;
				}
				if ( i >= lista.length ) {
					progreso.textContent = etiqueta + ' terminado: ' + ok + ' OK · ' + mal + ' con problemas. Recarga la página para ver la tabla actualizada.';
					ocupado( false );
					return;
				}
				var sku = lista[ i ];
				var datos = { modo: modo, sku: sku };
				if ( extra ) {
					Object.keys( extra ).forEach( function ( k ) {
						datos[ k ] = extra[ k ];
					} );
				}
				llamar( datos )
					.then( function ( res ) {
						var d = res && res.data ? res.data : {};
						if ( res && res.success && d.ok ) {
							ok++;
							linea( sku + '  ' + ( d.estado || '' ) + ( d.item_id ? '  ' + d.item_id : '' ) + ( d.mensaje ? '  ' + d.mensaje : '' ) + ( d.chars ? '  (' + d.chars + ' caracteres)' : '' ) );
							if ( d.candidatos && d.candidatos.length ) {
								d.candidatos.forEach( function ( c ) {
									linea( '    ' + c.id + '  ' + c.nombre );
								} );
							}
						} else {
							mal++;
							linea( sku + '  ' + ( d.estado || 'error' ) + '  ' + ( d.mensaje || 'sin detalle' ) + ( d.chars ? '  (' + d.chars + ' caracteres' + ( d.sospechosos ? ', el texto aún trae < o >' : '' ) + ( d.raros && d.raros.length ? ', raros: ' + d.raros.join( ' ' ) : '' ) + ')' : '' ) );
							if ( d.diag && Object.keys( d.diag ).length ) {
								Object.keys( d.diag ).forEach( function ( k ) {
									linea( '    ' + k + ': ' + d.diag[ k ] );
								} );
							}
						}
					} )
					.catch( function ( e ) {
						mal++;
						linea( sku + '  error de red: ' + e );
					} )
					.then( function () {
						i++;
						progreso.textContent = etiqueta + ': ' + i + ' / ' + lista.length;
						// Pequeña pausa para respetar el límite de llamadas de MercadoLibre.
						setTimeout( siguiente, 300 );
					} );
			}
			siguiente();
		}

		document.getElementById( 'cs-ml-validar' ).addEventListener( 'click', function () {
			lote( 'validar', 'Validando' );
		} );
		document.getElementById( 'cs-ml-publicar' ).addEventListener( 'click', function () {
			var manual = skusManuales();
			var mensaje = manual.length
				? 'Se crearán/actualizarán los ítems de: ' + manual.join( ', ' ) + '. ¿Continuar?'
				: 'Se crearán/actualizarán los ítems de TODO el catálogo (' + skus.length + '). ¿Continuar?';
			if ( window.confirm( mensaje ) ) {
				lote( 'publicar', 'Publicando', manual.length ? manual : skus );
			}
		} );
		botonDescripcion.addEventListener( 'click', function () {
			var manual = skusManuales();
			lote( 'descripcion', 'Reenviando descripción', manual.length ? manual : skusDescripcion );
		} );
		botonOlvidar.addEventListener( 'click', function () {
			if ( window.confirm( 'Se borrará el ítem de MercadoLibre guardado en estos SKU: ' + skusManuales().join( ', ' ) + '. La próxima publicación creará uno nuevo. ¿Continuar?' ) ) {
				lote( 'olvidar', 'Olvidando ítem ML', skusManuales() );
			}
		} );
		botonBuscarCatalogo.addEventListener( 'click', function () {
			lote( 'buscar_catalogo', 'Buscando catálogo ML', skusManuales() );
		} );
		botonAsignarCatalogo.addEventListener( 'click', function () {
			var manual = skusManuales();
			if ( ! manual.length ) {
				window.alert( 'Escribe en el campo los SKU a los que asignar (o quitar) el catálogo.' );
				return;
			}
			var cat = ( inputCatalogo.value || '' ).trim();
			var etiqueta = cat ? 'Asignando catálogo ' + cat : 'Quitando catálogo';
			lote( 'catalogo', etiqueta, manual, { catalogo: cat } );
		} );
		document.getElementById( 'cs-ml-sincronizar' ).addEventListener( 'click', function () {
			ocupado( true );
			progreso.textContent = 'Sincronizando stock y pedidos...';
			llamar( { modo: 'sincronizar' } )
				.then( function ( res ) {
					var d = res && res.data ? res.data : {};
					progreso.textContent = d.mensaje || 'Listo.';
				} )
				.catch( function ( e ) {
					progreso.textContent = 'Error de red: ' + e;
				} )
				.then( function () {
					ocupado( false );
				} );
		} );
	} )();
	</script>
	<?php
}
