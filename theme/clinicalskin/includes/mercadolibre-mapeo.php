<?php
/**
 * Mapeo del catálogo de WooCommerce a MercadoLibre Chile (site MLC).
 *
 * Categorías ML verificadas contra la API pública (2026-12-14):
 *   MLC392400  Protectores y Bloqueadores   (Protector solar, Protector solar corporal)
 *   MLC392452  Cuidado Facial               (tratamientos, sérums, bruma, agua termal, gel limpiador)
 *   MLC392701  Cuidado Corporal             (bálsamo reparador, loción corporal)
 *   MLC8163    Shampoo y Acondicionadores   (champú, champú anticaspa)
 *
 * El resto de categorías se resuelven con domain_discovery (API pública) y se
 * cachean por título. Los atributos de cada categoría se leen de la API y se
 * cachean 12 h: si un atributo no existe en la categoría, se omite con aviso.
 *
 * Vive en el tema para que también lo use el panel de administración en\n * producción; los scripts de scripts/ lo cargan vía mercadolibre-mapeo.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'cs_ml_http' ) ) {
	require_once __DIR__ . '/mercadolibre.php';
}

/* ==================== Categorías ==================== */

/** Términos de categoría (tipo) de WooCommerce => categoría ML. Claves normalizadas. */
function cs_ml_mapa_categorias() {
	return array(
		'protector solar'              => 'MLC392400',
		'protector solar corporal'     => 'MLC392400',
		'tratamiento facial antiedad'  => 'MLC392452',
		'tratamiento facial intensivo' => 'MLC392452',
		'serum facial antiedad'        => 'MLC392452',
		'serum hidratante facial'      => 'MLC392452',
		'bruma facial'                 => 'MLC392452',
		'agua termal en spray'         => 'MLC392452',
		'gel limpiador facial'         => 'MLC392452',
		'balsamo reparador'            => 'MLC392701',
		'locion corporal'              => 'MLC392701',
		'post solar'                   => 'MLC392402',
		'champu'                       => 'MLC8163',
		'champu anticaspa'             => 'MLC8163',
	);
}

/** Nombre legible de las categorías ML usadas. */
function cs_ml_categoria_nombre( $cat_id ) {
	$nombres = array(
		'MLC392400' => 'Protectores y Bloqueadores',
		'MLC392452' => 'Cuidado Facial',
		'MLC392701' => 'Cuidado Corporal',
		'MLC392402' => 'Post Solar',
		'MLC8163'   => 'Shampoo y Acondicionadores',
	);
	return isset( $nombres[ $cat_id ] ) ? $nombres[ $cat_id ] : $cat_id;
}

/** Marcas del catálogo (normalizadas). */
function cs_ml_marcas() {
	return array( 'avene', 'eucerin', 'isdin', 'la roche posay', 'uriage', 'vichy' );
}

/**
 * IDs de marca que MercadoLibre acepta como value_id en cada categoría.
 * Donde no hay ID se envía value_name y /items/validate dirá si lo acepta.
 */
function cs_ml_marcas_catalogo() {
	return array(
		'MLC392400' => array(
			'eucerin'        => '902988',
			'isdin'          => '1134713',
			'la roche posay' => '1515703',
			'vichy'          => '428939',
		),
		'MLC392701' => array(
			'la roche posay' => '1515703',
			'vichy'          => '428939',
		),
		'MLC8163'   => array(
			'la roche posay' => '1515703',
			'vichy'          => '428939',
		),
		'MLC392452' => array(),
	);
}

/** Normaliza texto para comparar: sin acentos, minúsculas, separadores simples. */
function cs_ml_norm( $texto ) {
	$texto = remove_accents( (string) $texto );
	$texto = strtolower( $texto );
	$texto = preg_replace( '/[^a-z0-9]+/', ' ', $texto );
	return trim( (string) $texto );
}

/** Clasifica los términos de categoría del producto en marca y tipo. */
function cs_ml_clasificar_categorias( $nombres ) {
	$marca = '';
	$tipo  = '';

	foreach ( (array) $nombres as $nombre ) {
		$norm = cs_ml_norm( $nombre );
		if ( in_array( $norm, cs_ml_marcas(), true ) ) {
			if ( '' === $marca ) {
				$marca = trim( (string) $nombre );
			}
		}
	}

	$mapa = cs_ml_mapa_categorias();
	foreach ( (array) $nombres as $nombre ) {
		$norm = cs_ml_norm( $nombre );
		if ( isset( $mapa[ $norm ] ) ) {
			$tipo = trim( (string) $nombre );
			break;
		}
	}

	return array(
		'marca' => $marca,
		'tipo'  => $tipo,
	);
}

/** Predicción pública de categoría por título (fallback). Cachea 7 días. */
function cs_ml_domain_discovery( $titulo ) {
	$clave = 'cs_ml_dd_' . md5( cs_ml_norm( $titulo ) );
	$cache = get_transient( $clave );
	if ( is_array( $cache ) ) {
		return $cache;
	}

	$url  = CS_ML_API . '/sites/' . CS_ML_SITE . '/domain_discovery/search?limit=3&q=' . rawurlencode( $titulo );
	$resp = wp_remote_get( $url, array( 'timeout' => 30 ) );
	if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
		return array();
	}

	$datos = json_decode( wp_remote_retrieve_body( $resp ), true );
	if ( ! is_array( $datos ) ) {
		return array();
	}

	set_transient( $clave, $datos, 7 * DAY_IN_SECONDS );
	return $datos;
}

/**
 * Categoría ML del producto.
 *
 * @return array( 'id' => string, 'marca' => string, 'tipo' => string, 'origen' => 'mapa'|'domain_discovery'|'sin_mapa' )
 */
function cs_ml_categoria_para_producto( $producto ) {
	$nombres = wp_get_post_terms(
		$producto->get_id(),
		'product_cat',
		array( 'fields' => 'names' )
	);
	if ( is_wp_error( $nombres ) ) {
		$nombres = array();
	}

	$clas    = cs_ml_clasificar_categorias( $nombres );
	$mapa    = cs_ml_mapa_categorias();
	$norm    = cs_ml_norm( $clas['tipo'] );
	$cat_id  = isset( $mapa[ $norm ] ) ? $mapa[ $norm ] : '';
	$origen  = '' !== $cat_id ? 'mapa' : 'sin_mapa';

	if ( '' === $cat_id ) {
		$dd = cs_ml_domain_discovery( $producto->get_name() );
		if ( ! empty( $dd[0]['category_id'] ) ) {
			$cat_id = (string) $dd[0]['category_id'];
			$origen = 'domain_discovery';
		}
	}

	return array(
		'id'     => $cat_id,
		'marca'  => $clas['marca'],
		'tipo'   => $clas['tipo'],
		'origen' => $origen,
	);
}

/* ==================== Atributos de categoría (API) ==================== */

/** Definición de atributos de la categoría ML: id => definición. Cachea 12 h. */
function cs_ml_atributos_categoria( $cat_id ) {
	static $memoria = array();
	if ( isset( $memoria[ $cat_id ] ) ) {
		return $memoria[ $cat_id ];
	}

	$clave    = 'cs_ml_attrs_' . $cat_id;
	$guardado = get_transient( $clave );
	if ( is_array( $guardado ) ) {
		$memoria[ $cat_id ] = $guardado;
		return $guardado;
	}

	$url  = CS_ML_API . '/categories/' . rawurlencode( $cat_id ) . '/attributes';
	$resp = wp_remote_get( $url, array( 'timeout' => 30 ) );
	if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
		$memoria[ $cat_id ] = array();
		return array();
	}

	$lista = json_decode( wp_remote_retrieve_body( $resp ), true );
	if ( ! is_array( $lista ) ) {
		$memoria[ $cat_id ] = array();
		return array();
	}

	$mapa = array();
	foreach ( $lista as $attr ) {
		if ( isset( $attr['id'] ) ) {
			$mapa[ $attr['id'] ] = $attr;
		}
	}

	set_transient( $clave, $mapa, 12 * HOUR_IN_SECONDS );
	$memoria[ $cat_id ] = $mapa;
	return $mapa;
}

/** ¿La categoría tiene este atributo? */
function cs_ml_attr_existe( $attrs, $id ) {
	return ! empty( $attrs ) && isset( $attrs[ $id ] );
}

/** Busca el primer atributo disponible entre varios IDs candidatos. */
function cs_ml_attr_disponible( $attrs, $candidatos ) {
	foreach ( $candidatos as $id ) {
		if ( cs_ml_attr_existe( $attrs, $id ) ) {
			return $id;
		}
	}
	return '';
}

/**
 * Filtra atributos candidatos contra la definición de la categoría.
 * Omite los que no existen en la categoría o cuyo value_id no está permitido.
 * Agrega avisos cuando falta un atributo obligatorio.
 */
function cs_ml_filtrar_atributos( $candidatos, $attrs, &$avisos ) {
	if ( empty( $attrs ) ) {
		return $candidatos; /* Sin schema (API caída): no se puede filtrar. */
	}

	$salida = array();
	$vistos = array();

	foreach ( $candidatos as $c ) {
		if ( empty( $c['id'] ) ) {
			continue;
		}
		$id = $c['id'];
		if ( ! isset( $attrs[ $id ] ) ) {
			$avisos[] = 'atributo ' . $id . ' no existe en la categoría: se omite';
			continue;
		}
		if ( isset( $vistos[ $id ] ) ) {
			continue;
		}

		$def = $attrs[ $id ];

		if ( isset( $c['value_id'] ) && ! empty( $def['values'] ) && is_array( $def['values'] ) ) {
			$permitido = false;
			foreach ( $def['values'] as $v ) {
				if ( isset( $v['id'] ) && (string) $v['id'] === (string) $c['value_id'] ) {
					$permitido = true;
					break;
				}
			}
			if ( ! $permitido ) {
				$avisos[] = 'valor ' . $c['value_id'] . ' no permitido para ' . $id . ': se omite';
				continue;
			}
		}

		if ( isset( $c['value_name'] ) && ! empty( $def['value_max_length'] ) ) {
			$max = (int) $def['value_max_length'];
			if ( $max > 0 && mb_strlen( (string) $c['value_name'] ) > $max ) {
				$c['value_name'] = mb_substr( (string) $c['value_name'], 0, $max );
			}
		}

		$vistos[ $id ] = true;
		$salida[]      = $c;
	}

	/* Obligatorios que quedaron sin valor. */
	foreach ( $attrs as $id => $def ) {
		if ( empty( $def['tags']['required'] ) ) {
			continue;
		}
		if ( ! empty( $def['tags']['hidden'] ) ) {
			continue;
		}
		if ( ! isset( $vistos[ $id ] ) ) {
			$avisos[] = 'falta atributo obligatorio ' . $id . ' (' . ( isset( $def['name'] ) ? $def['name'] : $id ) . ')';
		}
	}

	return $salida;
}

/* ==================== Parseo de datos del producto ==================== */

/** Texto del producto: nombre, descripciones y metadatos cs_*. */
function cs_ml_texto_completo( $producto ) {
	$partes = array(
		$producto->get_name(),
		$producto->get_short_description(),
		$producto->get_description(),
	);
	foreach ( array( 'cs_desc', 'cs_porque', 'cs_ficha', 'cs_modo_uso', 'cs_ingredientes' ) as $clave ) {
		$partes[] = (string) get_post_meta( $producto->get_id(), $clave, true );
	}
	return implode( "\n", array_filter( array_map( 'strval', $partes ) ) );
}

/** Título para MercadoLibre: espacios simples, sin punto final y sin pasar de 60 caracteres. */
function cs_ml_titulo( $nombre ) {
	$t = preg_replace( '/\s+/', ' ', trim( (string) $nombre ) );
	$t = rtrim( (string) $t, " ." );

	if ( mb_strlen( $t ) > 60 ) {
		$corte = mb_substr( $t, 0, 60 );
		$pos   = mb_strrpos( $corte, ' ' );
		if ( false !== $pos && $pos > 30 ) {
			$corte = mb_substr( $corte, 0, $pos );
		}
		$t = rtrim( $corte, " ,.-" );
	}

	return $t;
}

/**
 * HTML de la descripción a texto plano (MercadoLibre rechaza el campo
 * plain_text si contiene HTML: `item.description.type.invalid`).
 *
 * Las entidades se decodifican ANTES de quitar las etiquetas y el proceso se
 * repite hasta que el texto no cambie: si la descripción trae `&lt;p&gt;`
 * (HTML escapado), al decodificar aparecen `<p>` reales que hay que volver a
 * quitar. Después se eliminan caracteres de control/invisibles y cualquier
 * `<`/`>` residual, para que el resultado sea siempre texto plano.
 */
function cs_ml_html_a_texto( $html ) {
	$html = (string) $html;
	$html = str_replace( array( "\r\n", "\r" ), "\n", $html );
	$html = preg_replace( '#<br\s*/?>#i', "\n", $html );
	$html = preg_replace( '#<li[^>]*>#i', "\n- ", $html );
	$html = preg_replace( '#</(p|div|li|h[1-6]|tr|strong|b)>#i', "\n", $html );

	$texto = wp_strip_all_tags( $html );

	for ( $i = 0; $i < 3; $i++ ) {
		$nuevo = wp_strip_all_tags( html_entity_decode( $texto, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( $nuevo === $texto ) {
			break;
		}
		$texto = $nuevo;
	}

	// Caracteres de control e invisibles (zero-width, marcas de dirección, NBSP).
	$texto = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $texto );
	$texto = preg_replace( '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}]/u', '', $texto );
	$texto = str_replace( array( "\xC2\xA0", "\xE2\x80\x91", "\xE2\x80\xAF" ), array( ' ', '-', ' ' ), $texto );

	/*
	 * Ligaduras y caracteres de compatibilidad (típicos al copiar de PDF/web:
	 * "superﬁcie" con U+FB01). MercadoLibre rechaza la descripción con
	 * `item.description.type.invalid` si aparecen: se normaliza a NFKC y, si no
	 * está la extensión intl, se reemplazan las ligaduras a mano.
	 */
	if ( class_exists( 'Normalizer' ) ) {
		$normalizado = Normalizer::normalize( $texto, Normalizer::FORM_KC );
		if ( is_string( $normalizado ) && '' !== $normalizado ) {
			$texto = $normalizado;
		}
	}
	$texto = strtr(
		$texto,
		array(
			"\u{FB00}" => 'ff',
			"\u{FB01}" => 'fi',
			"\u{FB02}" => 'fl',
			"\u{FB03}" => 'ffi',
			"\u{FB04}" => 'ffl',
			"\u{FB05}" => 'st',
			"\u{FB06}" => 'st',
		)
	);

	// Nada que MercadoLibre pueda leer como etiqueta.
	$texto = str_replace( array( '<', '>' ), ' ', $texto );

	// MercadoLibre rechaza enlaces y correos en la descripción.
	$texto = preg_replace( '#(?:https?://|www\.)\S+#i', '', $texto );
	$texto = preg_replace( '/\S+@\S+\.\S+/u', '', $texto );

	$texto = preg_replace( '/[ \t]+/u', ' ', $texto );
	$texto = preg_replace( '/[ \t]+\n/u', "\n", $texto );
	$texto = preg_replace( '/\n[ \t]+/u', "\n", $texto );
	$texto = preg_replace( '/\n[ \t]*\n+/u', "\n\n", $texto );
	$texto = trim( (string) $texto );

	if ( mb_strlen( $texto ) > 10000 ) {
		$texto = mb_substr( $texto, 0, 10000 );
	}

	return $texto;
}

/**
 * Texto de un campo del catálogo listo para publicar: sin HTML y sin las
 * anotaciones internas que quedaron en los campos (p. ej. "Confirmar
 * indicaciones exactas del envase", "Presentación de inventario: ...").
 */
function cs_ml_texto_publicable( $texto ) {
	$texto = cs_ml_html_a_texto( $texto );
	if ( '' === $texto ) {
		return '';
	}
	$texto = preg_replace(
		'/[^.\n]*(?:por confirmar|a confirmar|confirmar[^.\n]*|validar[^.\n]*|presentación de inventario:[^.\n]*)[^.\n]*\.?/iu',
		'',
		$texto
	);

	return trim( (string) $texto );
}

/**
 * Descripción armada con los campos propios del catálogo (cs_desc, cs_modo_uso,
 * cs_ingredientes). Es la que se envía a MercadoLibre por defecto: los textos
 * largos de la descripción de WordPress suelen venir copiados de sitios de
 * marca y MercadoLibre los da de baja por propiedad intelectual.
 */
function cs_ml_descripcion_propia( $producto ) {
	$id     = $producto->get_id();
	$partes = array();

	$desc = cs_ml_texto_publicable( (string) get_post_meta( $id, 'cs_desc', true ) );
	if ( '' === $desc ) {
		$desc = cs_ml_html_a_texto( $producto->get_short_description() );
	}
	if ( '' !== $desc ) {
		$partes[] = $desc;
	}

	$modo = cs_ml_texto_publicable( (string) get_post_meta( $id, 'cs_modo_uso', true ) );
	if ( '' !== $modo ) {
		$partes[] = 'Modo de uso: ' . $modo;
	}

	$ingredientes = cs_ml_texto_publicable( (string) get_post_meta( $id, 'cs_ingredientes', true ) );
	if ( mb_strlen( $ingredientes ) > 12 && ! preg_match( '/[;,]\s*$/u', $ingredientes ) ) {
		$partes[] = 'Ingredientes: ' . $ingredientes;
	}

	return trim( implode( "\n\n", $partes ) );
}

/**
 * Descripción plana del producto para /items/{id}/description.
 *
 * Con la opción `cs_ml_descripcion_propia` (activa por defecto) se usa
 * cs_ml_descripcion_propia(); con `0` se vuelve a la descripción de WordPress.
 */
function cs_ml_descripcion( $producto ) {
	if ( get_option( 'cs_ml_descripcion_propia', '1' ) ) {
		$propia = cs_ml_descripcion_propia( $producto );
		if ( '' !== $propia ) {
			return $propia;
		}
	}

	$texto = cs_ml_html_a_texto( $producto->get_description() );
	if ( '' === $texto ) {
		$texto = cs_ml_html_a_texto( $producto->get_short_description() );
	}
	if ( '' === $texto ) {
		$texto = cs_ml_html_a_texto( (string) get_post_meta( $producto->get_id(), 'cs_desc', true ) );
	}
	return $texto;
}

/** URL públicas de las imágenes (principal + galería, máximo 12). */
function cs_ml_imagenes( $producto ) {
	$ids = array_merge(
		array( (int) $producto->get_image_id() ),
		array_map( 'intval', (array) $producto->get_gallery_image_ids() )
	);
	$ids = array_values( array_unique( array_filter( $ids ) ) );

	$urls = array();
	foreach ( $ids as $id ) {
		$url = wp_get_attachment_image_url( $id, 'full' );
		if ( is_string( $url ) && preg_match( '#^https?://#i', $url ) ) {
			$urls[] = $url;
		}
	}

	return array_slice( array_values( array_unique( $urls ) ), 0, 12 );
}

/** Avisa si las imágenes apuntan a un host local (MercadoLibre no las puede descargar). */
function cs_ml_avisos_imagenes( $urls ) {
	if ( empty( $urls ) ) {
		return array( 'sin imágenes' );
	}
	$avisos = array();
	$host   = strtolower( (string) wp_parse_url( $urls[0], PHP_URL_HOST ) );
	if ( '' !== $host && preg_match( '/^(localhost|127\.0\.0\.1|0\.0\.0\.0)$/', $host ) ) {
		$avisos[] = 'imagen en host local: no será accesible desde MercadoLibre';
	}
	return $avisos;
}

/** Volumen o peso del producto parseado del nombre (o de la descripción). */
function cs_ml_volumen_peso( $nombre, $texto ) {
	$patron = '/(\d+(?:[.,]\d+)?)\s*(ml|cc|litros?|l|kg|gr|g)\b/i';

	$fuentes = array(
		(string) $nombre,
		(string) $texto,
	);

	foreach ( $fuentes as $indice => $fuente ) {
		if ( preg_match( $patron, $fuente, $m ) ) {
			$numero = (float) str_replace( ',', '.', $m[1] );
			$unidad = strtolower( $m[2] );

			if ( 'cc' === $unidad || 'ml' === $unidad ) {
				return array(
					'tipo'  => 'volumen',
					'valor' => ( (float) (int) $numero ) . ' mL',
				);
			}
			if ( 'l' === $unidad || 'litro' === $unidad || 'litros' === $unidad ) {
				return array(
					'tipo'  => 'volumen',
					'valor' => $numero . ' L',
				);
			}
			if ( 'kg' === $unidad ) {
				return array(
					'tipo'  => 'peso',
					'valor' => $numero . ' kg',
				);
			}
			if ( 'g' === $unidad || 'gr' === $unidad ) {
				return array(
					'tipo'  => 'peso',
					'valor' => ( (float) (int) $numero ) . ' g',
				);
			}
		}

		/* La descripción de algunos productos trae "Contenido Neto 55ml" sin unidad pegada al nombre. */
		if ( $indice > 0 && preg_match( '/(?:contenido neto|cont\. neto)\s*:?\s*(\d+(?:[.,]\d+)?)\s*(ml|gr|g|kg|l)\b/i', $fuente, $m ) ) {
			$numero = (float) str_replace( ',', '.', $m[1] );
			$unidad = strtolower( $m[2] );
			if ( 'ml' === $unidad ) {
				return array(
					'tipo'  => 'volumen',
					'valor' => ( (float) (int) $numero ) . ' mL',
				);
			}
			if ( 'g' === $unidad || 'gr' === $unidad ) {
				return array(
					'tipo'  => 'peso',
					'valor' => ( (float) (int) $numero ) . ' g',
				);
			}
			if ( 'kg' === $unidad ) {
				return array(
					'tipo'  => 'peso',
					'valor' => $numero . ' kg',
				);
			}
			if ( 'l' === $unidad ) {
				return array(
					'tipo'  => 'volumen',
					'valor' => $numero . ' L',
				);
			}
		}
	}

	return null;
}

/** Factor de protección solar (FPS). */
function cs_ml_fps( $texto ) {
	if ( preg_match( '/\b(?:FPS|SPF)\s*(\d{1,3})/i', $texto, $m ) ) {
		return (int) $m[1];
	}
	if ( preg_match( '/\bF\s*(\d{1,3})\s*\+?/i', $texto, $m ) ) {
		return (int) $m[1];
	}
	if ( preg_match( '/factor de protecci[oó]n solar\s*:?\s*(\d{1,3})/i', $texto, $m ) ) {
		return (int) $m[1];
	}
	return 0;
}

/** Formato de protector solar (SUNSCREEN_FORMAT). */
function cs_ml_formato_sunscreen( $nombre ) {
	$n = cs_ml_norm( $nombre );
	$mapa = array(
		'gel crema' => '13233638',
		'fluido'    => '8694330',
		'barra'     => '8694326',
		'stick'     => '8694326',
		'serum'     => '8694329',
		'locion'    => '8694331',
		'emulsion'  => '8920501',
		'polvo'     => '13445467',
		'gel'       => '7176523',
	);

	foreach ( $mapa as $clave => $valor ) {
		if ( false !== strpos( $n, $clave ) ) {
			return $valor;
		}
	}
	return '';
}

/** Tono del protector solar (SUNSCREEN_TONE). */
function cs_ml_tono( $nombre ) {
	$n = cs_ml_norm( $nombre );
	$mapa = array(
		'claro medio'  => '16283941',
		'medio oscuro' => '19808404',
		'invisible'    => '25755719',
		'universal'    => '21911196',
		'bronce'       => '18281088',
		'claro'        => '20248515',
		'medio'        => '28456689',
		'oscuro'       => '20872240',
	);

	foreach ( $mapa as $clave => $valor ) {
		if ( false !== strpos( $n, $clave ) ) {
			return $valor;
		}
	}
	return '';
}

/** Formato del producto (PRODUCT_FORMAT) para facial/corporal. */
function cs_ml_formato_producto( $nombre ) {
	$n = cs_ml_norm( $nombre );
	$mapa = array(
		'gel crema' => '1214480',
		'mascarilla' => '15333597',
		'exfoliante' => '13370976',
		'tonico'     => '16544970',
		'locion'     => '450703',
		'leche'      => '450708',
		'emulsion'   => '450704',
		'unguento'   => '11026013',
		'pomada'     => '11026013',
		'balsamo'    => '11026013',
		'bruma'      => '20610586',
		'mist'       => '20610586',
		'aceite'     => '450707',
		'serum'      => '1214483',
		'crema'      => '1214480',
		'gel'        => '450706',
	);

	foreach ( $mapa as $clave => $valor ) {
		if ( false !== strpos( $n, $clave ) ) {
			return $valor;
		}
	}
	return '';
}

/** Tipo de piel (SKIN_TYPE) desde los términos del atributo pa_tipo-de-piel. */
function cs_ml_tipo_piel( $producto ) {
	$attrs = $producto->get_attributes();
	$nombres = array();

	if ( isset( $attrs['pa_tipo-de-piel'] ) ) {
		$attr = $attrs['pa_tipo-de-piel'];
		if ( $attr->is_taxonomy() ) {
			foreach ( $attr->get_terms() as $term ) {
				$nombres[] = $term->name;
			}
		} else {
			foreach ( (array) $attr->get_options() as $opcion ) {
				$nombres[] = $opcion;
			}
		}
	}

	$mapa = array(
		'todo tipo de piel' => '5250260',
		'todo tipo'         => '5250260',
		'todo'              => '5250260',
		'muy seca'          => '415416',
		'seca'              => '415416',
		'grasa'             => '415415',
		'mixta'             => '415417',
		'normal a seca'     => '9332000',
		'normal a grasa'    => '20887721',
		'normal a mixta'    => '50224467',
		'normal a sensible' => '15834480',
		'normal'            => '415414',
		'sensible'          => '415418',
		'acneica'           => '3783074',
		'acne'              => '3783074',
		'madura'            => '48310793',
	);

	foreach ( $nombres as $nombre ) {
		$partes = array_map( 'cs_ml_norm', explode( ',', (string) $nombre ) );
		foreach ( $partes as $parte ) {
			if ( isset( $mapa[ $parte ] ) ) {
				return $mapa[ $parte ];
			}
		}
		$norm = cs_ml_norm( $nombre );
		if ( isset( $mapa[ $norm ] ) ) {
			return $mapa[ $norm ];
		}
	}

	return '';
}

/** Zonas de aplicación (APPLICATION_ZONES) detectadas en nombre/descripción. */
function cs_ml_zonas_aplicacion( $texto ) {
	$t    = cs_ml_norm( $texto );
	$mapa = array(
		'rostro'          => '2661668',
		'cuerpo'          => '8666600',
		'labios'          => '2201548',
		'cuello'          => '6678766',
		'contorno de ojos' => '2623822',
		'escote'          => '11925225',
	);

	$zonas = array();
	foreach ( $mapa as $clave => $valor ) {
		if ( false !== strpos( $t, $clave ) ) {
			$zonas[] = $valor;
		}
	}

	/* "todo el cuerpo" ya contiene "cuerpo"; evitar duplicados por semántica. */
	return array_values( array_unique( $zonas ) );
}

/** Número de inscripción ISP (Chile) desde el texto. */
function cs_ml_isp( $texto ) {
	if ( false === stripos( $texto, 'isp' ) && false === stripos( $texto, 'instituto de salud' ) ) {
		return '';
	}
	if ( preg_match( '/\b(\d{2,4}\s?[A-Z]-\d{2,6})\b/i', $texto, $m ) ) {
		return strtoupper( str_replace( ' ', '', $m[1] ) );
	}
	return '';
}

/** Booleanos desde el texto: devuelve '242085' (Sí), '242084' (No) o ''. */
function cs_ml_hipoalergenico( $texto ) {
	if ( preg_match( '/hipoalerg[eé]nico\s*:?\s*(s[ií]|no)\b/i', $texto, $m ) ) {
		return 'no' === strtolower( $m[1] ) ? '242084' : '242085';
	}
	if ( preg_match( '/hipoalerg[eé]nic/i', $texto ) ) {
		return '242085';
	}
	return '';
}

/** Dato booleano por patrón. */
function cs_ml_booleano( $texto, $patron ) {
	return preg_match( $patron, $texto ) ? '242085' : '';
}

/** GTIN del producto (WooCommerce 8.1+ lo guarda en _global_unique_id). */
function cs_ml_gtin( $producto ) {
	if ( method_exists( $producto, 'get_global_unique_id' ) ) {
		$gtin = trim( (string) $producto->get_global_unique_id() );
		if ( '' !== $gtin ) {
			return $gtin;
		}
	}
	foreach ( array( '_global_unique_id', '_gtin' ) as $clave ) {
		$gtin = trim( (string) get_post_meta( $producto->get_id(), $clave, true ) );
		if ( '' !== $gtin ) {
			return $gtin;
		}
	}
	return '';
}

/* ==================== Catálogo de MercadoLibre ==================== */

/** Tokens normalizados de un nombre de producto, sin conectores ni unidades. */
function cs_ml_tokens_nombre( $texto ) {
	$stop = array( 'de', 'la', 'el', 'los', 'las', 'con', 'para', 'por', 'un', 'una', 'del', 'y', 'en', 'the', 'and', 'ml', 'gr', 'g', 'l', 'kg', 'fps', 'spf' );
	$tokens = preg_split( '/\s+/', cs_ml_norm( $texto ) );
	$salida = array();
	foreach ( (array) $tokens as $t ) {
		if ( strlen( $t ) < 2 || in_array( $t, $stop, true ) ) {
			continue;
		}
		$salida[] = $t;
	}
	return array_values( array_unique( $salida ) );
}

/** ¿El nombre de catálogo menciona la misma medida (volumen/peso)? */
function cs_ml_nombre_tiene_medida( $nombre_norm, $medida ) {
	if ( ! $medida ) {
		return false;
	}
	$valor = cs_ml_norm( $medida['valor'] );
	if ( false !== strpos( $nombre_norm, $valor ) ) {
		return true;
	}
	$numero = preg_replace( '/[^0-9.,]/', '', $valor );
	$numero = str_replace( ',', '.', $numero );
	$unidad = false !== strpos( $valor, 'ml' ) ? 'ml' : ( false !== strpos( $valor, 'kg' ) ? 'kg' : ( false !== strpos( $valor, 'g' ) ? 'g' : 'l' ) );
	$patron = '/\b' . preg_quote( $numero, '/' ) . '\s*' . $unidad . '\b/';
	return (bool) preg_match( $patron, $nombre_norm );
}

/**
 * Datos oficiales del producto de catálogo de MercadoLibre (cache 7 días).
 *
 * Se usan para publicar EN el catálogo: el `family_name` y la `category_id` son
 * obligatorios en el body y deben ser los del catálogo; si se envían propios,
 * MercadoLibre finaliza la publicación con "los datos del producto no coinciden
 * con el producto original". Las fotos y atributos también se heredan.
 *
 * @param string $catalog_id Id del producto de catálogo (ej. MLC19754991).
 * @return array{name:string,family_name:string,category_id:string,pictures:array}
 */
function cs_ml_info_catalogo( $catalog_id ) {
	$vacio = array( 'name' => '', 'family_name' => '', 'category_id' => '', 'pictures' => array() );
	$clave = 'cs_ml_catinfo_' . md5( (string) $catalog_id );
	$cache = get_transient( $clave );
	if ( is_array( $cache ) ) {
		return $cache;
	}

	$r = cs_ml_http( 'GET', '/products/' . rawurlencode( (string) $catalog_id ) );
	if ( ! cs_ml_es_ok( $r ) || empty( $r['datos'] ) || ! is_array( $r['datos'] ) ) {
		return $vacio;
	}
	$d = $r['datos'];

	$info = array(
		'name'        => (string) ( $d['name'] ?? '' ),
		'family_name' => (string) ( $d['family_name'] ?? '' ),
		'category_id' => '',
		'pictures'    => array(),
	);

	if ( '' !== $info['name'] ) {
		$dd = cs_ml_domain_discovery( $info['name'] );
		if ( ! empty( $dd[0]['category_id'] ) ) {
			$info['category_id'] = (string) $dd[0]['category_id'];
		}
	}

	foreach ( (array) ( $d['pictures'] ?? array() ) as $pic ) {
		$url = isset( $pic['url'] ) ? (string) $pic['url'] : '';
		if ( '' !== $url ) {
			$info['pictures'][] = array( 'source' => $url );
		}
	}

	set_transient( $clave, $info, 7 * DAY_IN_SECONDS );

	return $info;
}

/**
 * Busca el producto de catálogo de MercadoLibre que corresponde al producto Woo.
 * Se cachea por SKU/nombre 7 días. Devuelve id, nombre y confianza (+ candidatos).
 */
function cs_ml_buscar_catalogo_producto( $producto, $info ) {
	$sku = (string) $producto->get_sku();
	$manual = trim( (string) get_post_meta( $producto->get_id(), '_cs_ml_catalog_product_id', true ) );
	if ( '' !== $manual ) {
		return array(
			'id'         => $manual,
			'nombre'     => '',
			'confianza'  => 1.0,
			'origen'     => 'manual',
			'confirmado' => true,
			'candidatos' => array(),
		);
	}

	$nombre = (string) $producto->get_name();
	$clave  = 'cs_ml_cat_' . md5( $sku . '|' . $nombre );
	$cache  = get_transient( $clave );
	if ( is_array( $cache ) ) {
		return $cache;
	}

	$url   = '/products/search?site_id=' . CS_ML_SITE . '&q=' . rawurlencode( $nombre ) . '&limit=10';
	$datos = null;
	for ( $intento = 0; $intento < 5; $intento++ ) {
		$r = cs_ml_http( 'GET', $url );
		if ( 200 === (int) $r['codigo'] && is_array( $r['datos'] ) ) {
			$datos = $r['datos'];
			break;
		}
		$mensaje = is_array( $r['datos'] ) && isset( $r['datos']['message'] ) ? (string) $r['datos']['message'] : '';
		if ( 429 === (int) $r['codigo'] || 'local_rate_limited' === $mensaje ) {
			sleep( 2 );
			continue;
		}
		break;
	}

	if ( ! is_array( $datos ) ) {
		$res = array( 'id' => '', 'nombre' => '', 'confianza' => 0, 'origen' => 'sin_respuesta', 'confirmado' => false, 'candidatos' => array() );
		set_transient( $clave, $res, MINUTE_IN_SECONDS );
		return $res;
	}

	$marca  = isset( $info['marca'] ) ? cs_ml_norm( $info['marca'] ) : '';
	$medida = cs_ml_volumen_peso( $nombre, cs_ml_texto_completo( $producto ) );
	$fps    = cs_ml_fps( $nombre . ' ' . cs_ml_texto_completo( $producto ) );
	$tokens = cs_ml_tokens_nombre( $nombre );

	$candidatos = array();
	$mejor      = array( 'id' => '', 'nombre' => '', 'confianza' => 0 );

	foreach ( (array) ( $datos['results'] ?? array() ) as $res ) {
		$rid   = (string) ( $res['catalog_product_id'] ?? ( $res['id'] ?? '' ) );
		$rname = (string) ( $res['name'] ?? '' );
		if ( '' === $rid || '' === $rname ) {
			continue;
		}
		$rn = cs_ml_norm( $rname );
		if ( preg_match( '/(^|\s)(combo|pack|kit|x2|2x|duo|trio|por2)(\s|$)/', $rn ) ) {
			continue;
		}

		$rbrand = '';
		foreach ( (array) ( $res['attributes'] ?? array() ) as $attr ) {
			if ( isset( $attr['id'] ) && 'BRAND' === $attr['id'] ) {
				$rbrand = isset( $attr['value_name'] ) ? cs_ml_norm( $attr['value_name'] ) : '';
				break;
			}
		}
		if ( '' !== $marca ) {
			$coincide_marca = ( '' !== $rbrand && false !== strpos( $rbrand, $marca ) )
				|| false !== strpos( $rn, $marca );
			if ( ! $coincide_marca ) {
				continue;
			}
		}
		if ( $medida && ! cs_ml_nombre_tiene_medida( $rn, $medida ) ) {
			continue;
		}
		if ( $fps > 0 && ! preg_match( '/\b(?:fps|spf|f)\s*' . $fps . '\b/', $rn ) ) {
			continue;
		}

		$rtokens  = cs_ml_tokens_nombre( $rname );
		$comunes  = array_intersect( $tokens, $rtokens );
		$cobertura = $tokens ? ( count( $comunes ) / count( $tokens ) ) : 0;
		if ( $cobertura < 0.35 ) {
			continue;
		}
		$score = $cobertura;
		if ( '' !== $marca && ( $rbrand === $marca || false !== strpos( $rbrand, $marca ) ) ) {
			$score += 0.15;
		}
		if ( isset( $res['status'] ) && 'active' === $res['status'] ) {
			$score += 0.10;
		}
		$score = round( $score, 3 );
		$candidatos[] = array(
			'id'     => $rid,
			'nombre' => $rname,
			'score'  => $score,
			'status' => isset( $res['status'] ) ? $res['status'] : '',
		);
		if ( $score > $mejor['confianza'] ) {
			$mejor = array( 'id' => $rid, 'nombre' => $rname, 'confianza' => $score );
		}
	}

	usort(
		$candidatos,
		function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		}
	);

	$res = array(
		'id'         => '',
		'sugerido'   => ( $mejor['confianza'] >= 0.65 ? $mejor['id'] : '' ),
		'nombre'     => $mejor['nombre'],
		'confianza'  => $mejor['confianza'],
		'origen'     => 'busqueda',
		'confirmado' => false,
		'candidatos' => array_slice( $candidatos, 0, 5 ),
	);
	set_transient( $clave, $res, 7 * DAY_IN_SECONDS );
	sleep( 1 );
	return $res;
}

/* ==================== Construcción del ítem ==================== */

/**
 * Construye el cuerpo de POST /items y la descripción para un producto.
 *
 * @return array( 'payload' => array, 'descripcion' => string, 'categoria' => array, 'avisos' => string[] )
 */
function cs_ml_construir_item( $producto ) {
	$avisos = array();
	$info   = cs_ml_categoria_para_producto( $producto );
	$cat_id = $info['id'];

	if ( '' === $cat_id ) {
		return array(
			'payload'     => array(),
			'descripcion' => '',
			'categoria'   => $info,
			'avisos'      => array( 'sin categoría ML: el producto no se puede publicar' ),
		);
	}

	$attrs_cat = cs_ml_atributos_categoria( $cat_id );
	$nombre    = (string) $producto->get_name();
	$texto     = cs_ml_texto_completo( $producto );
	$candidatos = array();
	$catalogo  = cs_ml_buscar_catalogo_producto( $producto, $info );

	/* Marca */
	if ( '' !== $info['marca'] ) {
		$clave      = cs_ml_norm( $info['marca'] );
		$marcas_cat = cs_ml_marcas_catalogo();
		if ( isset( $marcas_cat[ $cat_id ][ $clave ] ) ) {
			$candidatos[] = array(
				'id'       => 'BRAND',
				'value_id' => $marcas_cat[ $cat_id ][ $clave ],
			);
		} else {
			$candidatos[] = array(
				'id'         => 'BRAND',
				'value_name' => $info['marca'],
			);
			$avisos[] = 'marca "' . $info['marca'] . '": sin ID en el catálogo de esta categoría, se envía como texto';
		}
	} else {
		$avisos[] = 'sin marca reconocida en las categorías del producto';
	}

	/* Nombre de catálogo: Cuidado Facial y Cuerpo lo exigen como atributo NAME. */
	if ( cs_ml_attr_existe( $attrs_cat, 'NAME' ) ) {
		$candidatos[] = array(
			'id'         => 'NAME',
			'value_name' => $nombre,
		);
	}

	/* Formato de venta: siempre unidad individual. */
	if ( cs_ml_attr_existe( $attrs_cat, 'SALE_FORMAT' ) ) {
		$candidatos[] = array(
			'id'       => 'SALE_FORMAT',
			'value_id' => '1359391',
		);
	}

	/* MercadoLibre exige GTIN para publicar salvo que el ítem se asocie a un
	   producto de catálogo (catalog_product_id). */
	$gtin = cs_ml_gtin( $producto );
	if ( '' !== $gtin ) {
		$candidatos[] = array(
			'id'         => 'GTIN',
			'value_name' => $gtin,
		);
	} elseif ( '' === $catalogo['id'] ) {
		$sugerido = ! empty( $catalogo['sugerido'] ) ? ' (candidato ' . $catalogo['sugerido'] . ')' : '';
		$avisos[] = 'sin GTIN: MercadoLibre exige GTIN o asociar a un producto de catálogo' . $sugerido;
	}

	if ( cs_ml_attr_existe( $attrs_cat, 'UNITS_PER_PACK' ) ) {
		$candidatos[] = array(
			'id'         => 'UNITS_PER_PACK',
			'value_name' => '1',
		);
	}

	if ( cs_ml_attr_existe( $attrs_cat, 'SELLER_SKU' ) && '' !== (string) $producto->get_sku() ) {
		$candidatos[] = array(
			'id'         => 'SELLER_SKU',
			'value_name' => (string) $producto->get_sku(),
		);
	}

	/* Volumen / peso: según la categoría el atributo cambia de nombre. */
	$medida = cs_ml_volumen_peso( $nombre, $texto );
	if ( $medida ) {
		$campo = '';
		if ( 'volumen' === $medida['tipo'] ) {
			$campo = cs_ml_attr_disponible( $attrs_cat, array( 'NET_VOLUME', 'UNIT_VOLUME', 'TOTAL_CONTENT_VOLUME' ) );
		} else {
			$campo = cs_ml_attr_disponible( $attrs_cat, array( 'NET_WEIGHT', 'UNIT_WEIGHT', 'TOTAL_CONTENT_WEIGHT' ) );
		}
		if ( '' !== $campo ) {
			$candidatos[] = array(
				'id'         => $campo,
				'value_name' => $medida['valor'],
			);
		}
	} else {
		$avisos[] = 'sin volumen/peso detectado en nombre ni descripción';
	}

	/* FPS */
	$fps_campo = cs_ml_attr_disponible( $attrs_cat, array( 'SUN_PROTECTION_FACTOR', 'SPF' ) );
	if ( '' !== $fps_campo ) {
		$fps = cs_ml_fps( $texto );
		if ( $fps > 0 ) {
			$candidatos[] = array(
				'id'         => $fps_campo,
				'value_name' => (string) $fps,
			);
		} elseif ( 'MLC392400' === $cat_id ) {
			/* Solo en protectores solares se exige/usar FPS; en el resto es un atributo opcional. */
			$avisos[] = 'sin FPS detectado';
		}
	}

	/* Formato de protector solar */
	if ( cs_ml_attr_existe( $attrs_cat, 'SUNSCREEN_FORMAT' ) ) {
		$formato = cs_ml_formato_sunscreen( $nombre );
		if ( '' !== $formato ) {
			$candidatos[] = array(
				'id'       => 'SUNSCREEN_FORMAT',
				'value_id' => $formato,
			);
		}
	}

	/* Tono */
	if ( cs_ml_attr_existe( $attrs_cat, 'SUNSCREEN_TONE' ) ) {
		$tono = cs_ml_tono( $nombre );
		if ( '' !== $tono ) {
			$candidatos[] = array(
				'id'       => 'SUNSCREEN_TONE',
				'value_id' => $tono,
			);
		}
	}

	/* Tipo de piel */
	if ( cs_ml_attr_existe( $attrs_cat, 'SKIN_TYPE' ) ) {
		$piel = cs_ml_tipo_piel( $producto );
		if ( '' !== $piel ) {
			$candidatos[] = array(
				'id'       => 'SKIN_TYPE',
				'value_id' => $piel,
			);
		}
	}

	/* Zonas de aplicación (multivaluado) */
	if ( cs_ml_attr_existe( $attrs_cat, 'APPLICATION_ZONES' ) ) {
		$zonas = cs_ml_zonas_aplicacion( $texto );
		foreach ( array_slice( $zonas, 0, 3 ) as $zona ) {
			$candidatos[] = array(
				'id'       => 'APPLICATION_ZONES',
				'value_id' => $zona,
			);
		}
	}

	/* Número de registro ISP */
	if ( cs_ml_attr_existe( $attrs_cat, 'ISP_PRODUCT_INSCRIPTION_NUMBER' ) ) {
		$isp = cs_ml_isp( $texto );
		if ( '' !== $isp ) {
			$candidatos[] = array(
				'id'         => 'ISP_PRODUCT_INSCRIPTION_NUMBER',
				'value_name' => $isp,
			);
		}
	}

	/* Formato de producto (facial / corporal) */
	if ( cs_ml_attr_existe( $attrs_cat, 'PRODUCT_FORMAT' ) ) {
		$formato_producto = cs_ml_formato_producto( $nombre );
		if ( '' !== $formato_producto ) {
			$candidatos[] = array(
				'id'       => 'PRODUCT_FORMAT',
				'value_id' => $formato_producto,
			);
		}
	}

	/* Booleanos */
	$booleanos = array(
		'IS_HYPOALLERGENIC_PRODUCT' => cs_ml_hipoalergenico( $texto ),
		'IS_CRUELTY_FREE'           => cs_ml_booleano( $texto, '/libre de testeo animal|no testeado en animales|cruelty[\s-]?free|sin crueldad/i' ),
		'IS_WATER_RESISTANT'        => cs_ml_booleano( $texto, '/resistente al agua|water[\s-]?resistant/i' ),
		'IS_DERMATOLOGICALLY_TESTED' => cs_ml_booleano( $texto, '/testead[oa]s?\s+dermatol[oó]gic|dermatol[oó]gic\w*\s+testead/i' ),
		'IS_OIL_FREE'               => cs_ml_booleano( $texto, '/libre de aceite|oil[\s-]?free/i' ),
		'IS_GLUTEN_FREE'            => cs_ml_booleano( $texto, '/sin gluten|gluten[\s-]?free/i' ),
		'IS_INFANT'                 => cs_ml_booleano( $texto, '/infantil|beb[eé]s|\bni[nñ]os?\b/i' ),
	);

	foreach ( $booleanos as $id => $valor ) {
		if ( '' !== $valor && cs_ml_attr_existe( $attrs_cat, $id ) ) {
			$candidatos[] = array(
				'id'       => $id,
				'value_id' => $valor,
			);
		}
	}

	/* Filtrar por schema de la categoría */
	$attributes = cs_ml_filtrar_atributos( $candidatos, $attrs_cat, $avisos );

	/* Precio, stock e imágenes */
	$precio = (int) round( (float) $producto->get_price() );
	if ( $precio < 1100 ) {
		$avisos[] = 'precio ' . $precio . ' CLP: el mínimo de MercadoLibre es 1100';
	}

	$stock = $producto->managing_stock() ? max( 0, (int) $producto->get_stock_quantity() ) : 0;
	if ( $stock <= 0 ) {
		$avisos[] = 'sin stock: el ítem quedará en 0 unidades';
	}

	$imagenes = cs_ml_imagenes( $producto );
	$avisos   = array_merge( $avisos, cs_ml_avisos_imagenes( $imagenes ) );

	$payload = array(
		'family_name'         => cs_ml_titulo( $nombre ),
		'category_id'         => $cat_id,
		'price'               => $precio,
		'currency_id'         => 'CLP',
		'available_quantity'  => $stock,
		'buying_mode'         => 'buy_it_now',
		'condition'           => 'new',
		'listing_type_id'     => (string) get_option( 'cs_ml_listing_type', 'gold_special' ),
		'seller_custom_field' => (string) $producto->get_sku(),
		'pictures'            => array_map(
			function ( $url ) {
				return array( 'source' => $url );
			},
			$imagenes
		),
		'attributes'          => $attributes,
	);
	if ( '' !== $catalogo['id'] ) {
		$payload['catalog_product_id'] = $catalogo['id'];

		/*
		 * Publicación en catálogo: los datos (título/family_name, categoría,
		 * atributos y fotos) los define el producto de catálogo. `family_name` y
		 * `category_id` son obligatorios en el body y deben ser los del catálogo;
		 * si se envían los propios, ML finaliza la publicación con "los datos
		 * del producto no coinciden con el producto original".
		 */
		$info_cat = cs_ml_info_catalogo( $catalogo['id'] );
		/*
		 * `family_name` del catálogo si cabe en 60 caracteres (ML lo compara con
		 * el del producto de catálogo); si no cabe, se usa su `name`.
		 */
		$fam        = $info_cat['family_name'];
		$titulo_cat = ( '' !== $fam && mb_strlen( $fam ) <= 60 )
			? $fam
			: ( '' !== $info_cat['name'] ? $info_cat['name'] : $fam );
		if ( '' !== $titulo_cat ) {
			$payload['family_name'] = mb_substr( $titulo_cat, 0, 60 );
		}
		if ( '' !== $info_cat['category_id'] ) {
			$payload['category_id'] = $info_cat['category_id'];
		}
		unset( $payload['attributes'] );
		if ( ! empty( $info_cat['pictures'] ) ) {
			$payload['pictures'] = $info_cat['pictures'];
		} else {
			unset( $payload['pictures'] );
		}
	}

	return array(
		'payload'     => $payload,
		'descripcion' => cs_ml_descripcion( $producto ),
		'categoria'   => $info,
		'catalogo'    => $catalogo,
		'avisos'      => array_values( array_unique( $avisos ) ),
	);
}
