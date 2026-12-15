<?php
/**
 * Autorización y token de MercadoLibre Chile (site MLC).
 *
 * Uso (desde la raíz del repo, con el entorno Docker levantado):
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php url
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php code=TG-...
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php estado
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/mercadolibre-oauth.php refresh
 *
 * "url" imprime el enlace de autorización: abrirlo en el navegador con la cuenta
 * de MercadoLibre, aceptar y copiar el parámetro ?code=... de la URL de vuelta.
 * El code es de un solo uso y dura ~10 minutos.
 *
 * Credenciales: constantes CS_ML_CLIENT_ID / CS_ML_CLIENT_SECRET / CS_ML_REDIRECT_URI
 * en wp-config.php, o las opciones cs_ml_client_id / cs_ml_client_secret / cs_ml_redirect_uri.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/mercadolibre-lib.php';

$cs_args = isset( $args ) && is_array( $args ) ? $args : array();

$accion = 'estado';
$code   = '';

foreach ( $cs_args as $arg ) {
	$arg = (string) $arg;
	if ( 0 === strpos( $arg, 'code=' ) ) {
		$accion = 'code';
		$code   = substr( $arg, 5 );
	} elseif ( in_array( $arg, array( 'url', 'estado', 'refresh', 'code' ), true ) ) {
		$accion = $arg;
	} elseif ( 'code' === $accion && '' === $code ) {
		$code = $arg;
	}
}

if ( 'url' === $accion ) {
	$url = cs_ml_authorize_url();
	if ( is_wp_error( $url ) ) {
		echo 'ERROR: ' . $url->get_error_message() . "\n";
		return;
	}
	echo "Abre este enlace con la cuenta de MercadoLibre y autoriza la app:\n\n";
	echo $url . "\n\n";
	echo "Al volver, copia el parametro code de la URL redirigida y ejecuta:\n";
	echo "  wp eval-file /tmp/cs/mercadolibre-oauth.php code=TG-...\n";
	return;
}

if ( 'code' === $accion ) {
	if ( '' === trim( $code ) ) {
		echo "ERROR: falta el code. Uso: mercadolibre-oauth.php code=TG-...\n";
		return;
	}

	$tokens = cs_ml_canjear_code( $code );
	if ( is_wp_error( $tokens ) ) {
		echo 'ERROR: ' . $tokens->get_error_message() . "\n";
		return;
	}

	echo "Autorizado.\n";
	echo 'user_id: ' . ( isset( $tokens['user_id'] ) ? $tokens['user_id'] : '' ) . "\n";
	echo 'access_token vence en: ' . ( isset( $tokens['expira'] ) ? ( (int) $tokens['expira'] - time() ) : 0 ) . " s\n";
	echo 'refresh_token guardado: ' . ( empty( $tokens['refresh_token'] ) ? 'no' : 'si' ) . "\n";
	return;
}

if ( 'refresh' === $accion ) {
	$token = cs_ml_token( true );
	if ( is_wp_error( $token ) ) {
		echo 'ERROR: ' . $token->get_error_message() . "\n";
		return;
	}
	echo "Token refrescado correctamente.\n";
	echo 'estado: ' . wp_json_encode( cs_ml_estado_tokens() ) . "\n";
	return;
}

/* estado (por defecto) */
$estado = cs_ml_estado_tokens();
if ( empty( $estado['autorizado'] ) ) {
	echo "Sin autorizar. Ejecuta 'mercadolibre-oauth.php url' para empezar.\n";
	return;
}

echo 'user_id: ' . $estado['user_id'] . "\n";
echo 'access_token: ' . $estado['access_token'] . "\n";
echo 'refresh_token: ' . $estado['refresh_token'] . "\n";
echo 'vigente: ' . ( $estado['vigente'] ? 'si' : 'no' ) . "\n";
if ( $estado['expira'] > 0 ) {
	echo 'vence en: ' . max( 0, $estado['expira'] - time() ) . " s\n";
}
