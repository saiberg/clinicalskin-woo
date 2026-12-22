<?php
/**
 * Importa los 8 productos nuevos (ISDIN + Uriage) al catálogo de WooCommerce.
 *
 * Datos de origen: CSV de productos nuevos (nombre, SKU, GTIN, precio, stock y
 * descripción) e imágenes en datos/productos-nuevos/<SKU>.jpg.
 *
 * Crea/actualiza el producto por SKU (idempotente), le asigna categorías
 * (marca + tipo), atributos cosméticos (pa_paso, pa_tipo-de-piel,
 * pa_preocupacion, pa_intensidad, pa_frecuencia), metas de texto (cs_desc,
 * cs_porque, cs_ficha, cs_modo_uso, cs_ingredientes), precio, stock, GTIN e
 * imagen principal.
 *
 * Uso (desde la raíz del repo, con Docker levantado):
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/importar-productos-nuevos.php
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/importar-productos-nuevos.php seco=1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cs_args = isset( $args ) && is_array( $args ) ? $args : array();
$seco    = in_array( 'seco=1', array_map( 'strval', $cs_args ), true );

$cs_directorio_img = '/tmp/cs-datos/productos-nuevos';
$cs_peso           = '0.5';
$cs_largo          = '20';
$cs_ancho          = '8';
$cs_alto           = '8';

/* ==================== Datos de los productos ==================== */

$cs_productos = require $cs_directorio_img . '/productos-nuevos.php';

/* ==================== Utilidades ==================== */

/** Devuelve el term_id de un término (lo crea si falta). */
function cs_nuevo_termino( $taxonomia, $nombre, $slug = '' ) {
	$slug = '' !== $slug ? $slug : sanitize_title( $nombre );
	$term = get_term_by( 'slug', $slug, $taxonomia );
	if ( $term && ! is_wp_error( $term ) ) {
		return (int) $term->term_id;
	}
	$alta = wp_insert_term( $nombre, $taxonomia, array( 'slug' => $slug ) );
	if ( is_wp_error( $alta ) ) {
		$por_nombre = get_term_by( 'name', $nombre, $taxonomia );
		return $por_nombre ? (int) $por_nombre->term_id : 0;
	}
	return (int) $alta['term_id'];
}

/** Construye un WC_Product_Attribute de taxonomía a partir de slugs. */
function cs_nuevo_atributo( $taxonomia, $slugs ) {
	$attr_id = wc_attribute_taxonomy_id_by_name( str_replace( 'pa_', '', $taxonomia ) );
	if ( ! $attr_id ) {
		return null;
	}
	$ids = array();
	foreach ( (array) $slugs as $slug ) {
		$term = get_term_by( 'slug', $slug, $taxonomia );
		if ( $term && ! is_wp_error( $term ) ) {
			$ids[] = (int) $term->term_id;
		} else {
			echo "  AVISO: no existe el término {$slug} en {$taxonomia}\n";
		}
	}
	if ( ! $ids ) {
		return null;
	}
	$attr = new WC_Product_Attribute();
	$attr->set_id( (int) $attr_id );
	$attr->set_name( $taxonomia );
	$attr->set_options( $ids );
	$attr->set_position( 0 );
	$attr->set_visible( false );
	$attr->set_variation( false );
	return $attr;
}

/** Adjunta una imagen local como medio de WordPress y devuelve el attachment ID. */
function cs_nuevo_adjuntar( $ruta, $titulo ) {
	if ( ! is_readable( $ruta ) ) {
		return 0;
	}
	$bits = wp_upload_bits( basename( $ruta ), null, file_get_contents( $ruta ) );
	if ( ! empty( $bits['error'] ) ) {
		echo '  ERROR subiendo imagen: ' . $bits['error'] . "\n";
		return 0;
	}
	$adj = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/jpeg',
			'post_title'     => $titulo,
			'post_status'    => 'inherit',
			'guid'           => $bits['url'],
		),
		$bits['file'],
		0
	);
	if ( is_wp_error( $adj ) || ! $adj ) {
		return 0;
	}
	wp_update_attachment_metadata( $adj, wp_generate_attachment_metadata( $adj, $bits['file'] ) );
	return (int) $adj;
}

/* ==================== Categorías y atributos base ==================== */

if ( ! $seco ) {
	// Tipo de producto nuevo: los post-solares no son protectores solares.
	cs_nuevo_termino( 'product_cat', 'Post solar', 'post-solar' );
	// Frecuencia propia del post-solar (no es mañana/noche ni cada mañana).
	cs_nuevo_termino( 'pa_frecuencia', 'Después de la exposición solar', 'despues-de-la-exposicion-solar' );
} else {
	echo "[seco] se crearían las categorías/términos: Post solar, Después de la exposición solar\n";
}

/* ==================== Importación ==================== */

$cs_creados   = 0;
$cs_actualizados = 0;
$cs_errores   = 0;

foreach ( $cs_productos as $datos ) {
	$sku = $datos['sku'];
	echo "== {$sku} — {$datos['nombre']} ==\n";

	if ( $seco ) {
		printf(
			"   [seco] precio=%d stock=%d cats=[%s,%s] paso=%s tipos=[%s] preoc=[%s] int=%s frec=%s img=%s\n",
			$datos['precio'],
			$datos['stock'],
			$datos['marca'],
			$datos['tipo'],
			$datos['paso'],
			implode( ',', $datos['tipos'] ),
			implode( ',', $datos['preocupaciones'] ),
			$datos['intensidad'],
			$datos['frecuencia'],
			$sku . '.jpg'
		);
		continue;
	}

	$existente_id = wc_get_product_id_by_sku( $sku );
	$producto     = $existente_id ? wc_get_product( $existente_id ) : new WC_Product_Simple();

	if ( ! $producto ) {
		echo "   ERROR: no se pudo cargar el producto\n";
		$cs_errores++;
		continue;
	}

	$producto->set_name( $datos['nombre'] );
	$producto->set_sku( $sku );
	$producto->set_status( 'publish' );
	$producto->set_catalog_visibility( 'visible' );
	$producto->set_description( $datos['descripcion'] );
	$producto->set_short_description( $datos['desc_corta'] );
	$producto->set_regular_price( (string) $datos['precio'] );
	$producto->set_sale_price( '' );
	$producto->set_tax_status( 'taxable' );
	$producto->set_manage_stock( true );
	$producto->set_stock_quantity( (int) $datos['stock'] );
	$producto->set_stock_status( $datos['stock'] > 0 ? 'instock' : 'outofstock' );
	$producto->set_backorders( 'no' );
	$producto->set_sold_individually( false );
	$producto->set_reviews_allowed( true );
	$producto->set_weight( $cs_peso );
	$producto->set_length( $cs_largo );
	$producto->set_width( $cs_ancho );
	$producto->set_height( $cs_alto );

	$cat_marca = cs_nuevo_termino( 'product_cat', $datos['marca'] );
	$cat_tipo  = cs_nuevo_termino( 'product_cat', $datos['tipo'] );
	$producto->set_category_ids( array_values( array_unique( array_filter( array( $cat_marca, $cat_tipo ) ) ) ) );

	$atributos = array();
	$mapa_attrs = array(
		'pa_paso'           => array( $datos['paso'] ),
		'pa_tipo-de-piel'   => $datos['tipos'],
		'pa_preocupacion'   => $datos['preocupaciones'],
		'pa_intensidad'     => array( $datos['intensidad'] ),
		'pa_frecuencia'     => array( sanitize_title( $datos['frecuencia'] ) ),
	);
	foreach ( $mapa_attrs as $tax => $slugs ) {
		$attr = cs_nuevo_atributo( $tax, $slugs );
		if ( $attr ) {
			$atributos[ $tax ] = $attr;
		}
	}
	$producto->set_attributes( $atributos );

	if ( method_exists( $producto, 'set_global_unique_id' ) ) {
		$producto->set_global_unique_id( $datos['gtin'] );
	}

	$producto->update_meta_data( 'cs_desc', $datos['cs_desc'] );
	$producto->update_meta_data( 'cs_porque', $datos['cs_porque'] );
	$producto->update_meta_data( 'cs_ficha', $datos['cs_ficha'] );
	$producto->update_meta_data( 'cs_modo_uso', $datos['cs_modo_uso'] );
	$producto->update_meta_data( 'cs_ingredientes', $datos['cs_ingredientes'] );
	$producto->update_meta_data( '_gtin', $datos['gtin'] );

	$producto_id = $producto->save();

	if ( ! $producto_id ) {
		echo "   ERROR: no se pudo guardar\n";
		$cs_errores++;
		continue;
	}

	/* Imagen principal (solo si el producto aún no tiene una). */
	if ( ! get_post_thumbnail_id( $producto_id ) ) {
		$ruta = $cs_directorio_img . '/' . $sku . '.jpg';
		$adj  = cs_nuevo_adjuntar( $ruta, $sku . '.jpg' );
		if ( $adj ) {
			set_post_thumbnail( $producto_id, $adj );
			echo "   imagen adjunta (attachment {$adj})\n";
		} else {
			echo "   AVISO: sin imagen ({$ruta})\n";
		}
	} else {
		echo "   ya tenía imagen\n";
	}

	if ( $existente_id ) {
		$cs_actualizados++;
		echo "   ACTUALIZADO (id {$producto_id})\n";
	} else {
		$cs_creados++;
		echo "   CREADO (id {$producto_id})\n";
	}
}

if ( ! $seco ) {
	echo "\nCreados: {$cs_creados} | Actualizados: {$cs_actualizados} | Errores: {$cs_errores}\n";
	wc_delete_product_transients();
}
