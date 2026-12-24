<?php
/**
 * Clinical Skin — tema puente.
 *
 * Sirve el sitio estático original como páginas de WordPress:
 *  - lee el HTML de /static/<slug>.html (montaje de C:\xampp\htdocs\clinicalskin)
 *  - imprime <head>, <main>, <footer> y <script> del archivo original
 *  - los enlaces .html se resuelven vía rewrite hacia la página de WP
 *  - WooCommerce usa sus propias páginas (shop, cart, checkout, my-account)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* Métodos de pago del diseño: Webpay (tarjeta), Khipu y Mercado Pago. */
require_once get_theme_file_path( 'pagos.php' );
require_once get_theme_file_path( 'envios.php' );

/* MercadoLibre: OAuth, sincronización de stock, webhook y conciliación.
   Se carga solo si el módulo está presente: si en el hosting falta el archivo,
   el tema sigue funcionando en vez de desencadenar un error crítico. */
$cs_ml_modulo = get_theme_file_path( 'includes/mercadolibre.php' );
if ( is_readable( $cs_ml_modulo ) ) {
	require_once $cs_ml_modulo;

	/* Mapeo de categorías/atributos y publicación: los usan el panel de
	   administración (producción) y los scripts de scripts/ (WP-CLI local). */
	foreach ( array( 'mercadolibre-mapeo.php', 'mercadolibre-publicar.php', 'mercadolibre-admin.php' ) as $cs_ml_archivo ) {
		$cs_ml_ruta = get_theme_file_path( 'includes/' . $cs_ml_archivo );
		if ( is_readable( $cs_ml_ruta ) ) {
			require_once $cs_ml_ruta;
		}
	}
}

/* Eventos de Google Analytics 4 (add_to_cart, begin_checkout, purchase) y
   helper window.csGA para el JS del sitio estático. */
$cs_ga_modulo = get_theme_file_path( 'includes/analytics.php' );
if ( is_readable( $cs_ga_modulo ) ) {
	require_once $cs_ga_modulo;
}

/* Estado manual para indicar que el pedido ya fue despachado. */
add_action(
	'init',
	function () {
		register_post_status(
			'wc-enviado',
			array(
				'label'                     => 'Enviado',
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'label_count'               => _n_noop( 'Enviado <span class="count">(%s)</span>', 'Enviados <span class="count">(%s)</span>', 'woocommerce' ),
			)
		);
	}
);

add_filter(
	'woocommerce_register_shop_order_post_statuses',
	function ( $statuses ) {
		$statuses['wc-enviado'] = array(
			'label'                     => 'Enviado',
			'public'                    => false,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( 'Enviado <span class="count">(%s)</span>', 'Enviados <span class="count">(%s)</span>', 'woocommerce' ),
		);
		return $statuses;
	}
);

add_filter(
	'wc_order_statuses',
	function ( $statuses ) {
		$statuses['wc-enviado'] = 'Enviado';
		return $statuses;
	}
);

/* Un pedido enviado sigue siendo un pedido pagado para WooCommerce. */
add_filter(
	'woocommerce_order_is_paid_statuses',
	function ( $statuses ) {
		$statuses[] = 'enviado';
		return array_values( array_unique( $statuses ) );
	}
);

/* Registra el correo que WooCommerce envía al cambiar manualmente a Enviado. */
add_filter(
	'woocommerce_email_classes',
	function ( $emails ) {
		require_once get_theme_file_path( 'includes/class-cs-email-order-sent.php' );
		$emails['CS_Email_Order_Sent'] = new CS_Email_Order_Sent();
		return $emails;
	}
);

/** Slugs que maneja WooCommerce: nunca usar el HTML estático. */
function cs_es_woo( $slug ) {
	return in_array( $slug, array( 'shop', 'cart', 'checkout', 'my-account' ), true );
}

/** Slug de la página actual ('inicio' en la portada). */
function cs_slug() {
	global $post;
	if ( is_front_page() ) {
		return 'inicio';
	}
	if ( $post && 'page' === $post->post_type ) {
		return $post->post_name;
	}
	return '';
}

/**
 * Trozos del HTML estático correspondiente a la página actual.
 * Devuelve: titulo, head (meta/link extra), main, footer y scripts.
 */
function cs_piezas() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}

	/* Valores por defecto: páginas de WooCommerce o sin HTML estático. */
	$cache = array(
		'titulo'  => '',
		'head'    => '',
		'main'    => '',
		'footer'  => '<footer class="site-footer" data-site-footer="simple"></footer>',
		'scripts' => array( 'footer.js', 'main.js' ),
	);

	$slug = cs_slug();
	if ( ! $slug || cs_es_woo( $slug ) ) {
		return $cache;
	}

	$mapa    = array( 'inicio' => 'index' ); // slug => archivo
	$archivo = isset( $mapa[ $slug ] ) ? $mapa[ $slug ] : $slug;
	$ruta    = ABSPATH . 'static/' . $archivo . '.html'; // montaje del sitio estático
	if ( ! is_readable( $ruta ) ) {
		return $cache;
	}

	$html = file_get_contents( $ruta );
	if ( ! $html ) {
		return $cache;
	}

	/* El HTML estático quedó con URLs de desarrollo (localhost) o sin www en
	   og:url/og:image. Se normalizan al dominio actual antes de extraer nada. */
	$html = str_replace(
		array( 'http://localhost/clinicalskin/', 'https://clinicalskin.cl/', 'http://www.clinicalskin.cl/' ),
		home_url( '/' ),
		$html
	);

	/* <title> */
	if ( preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ) {
		$cache['titulo'] = trim( $m[1] );
		$html            = str_replace( $m[0], '', $html );
	}

	/* resto de <head>: meta description, og, favicon, css extra */
	if ( preg_match( '/<head\b[^>]*>(.*?)<\/head>/is', $html, $m ) ) {
		$head = preg_replace( '/<meta\s+charset[^>]*>/i', '', $m[1] );
		$head = preg_replace( '/<meta\s+name="viewport"[^>]*>/i', '', $head );
		/* style.css lo imprime header.php en todas las páginas */
		$head = preg_replace( '/<link\s+rel="stylesheet"\s+href="css\/style\.css"\s*>\s*/i', '', $head );
		/* og:url canónico: /pagina/ en vez de /pagina.html (que redirige). */
		$head = preg_replace_callback(
			'#(<meta\s+property="og:url"\s+content=")([^"]+)(")#i',
			function ( $m ) {
				return $m[1] . preg_replace( '/\.html$/i', '/', $m[2] ) . $m[3];
			},
			$head
		);
		$cache['head']   = trim( $head );
	}

	/* <main> ... </main> (con los href="#" convertidos en anclas inertes,
	   porque con <base> navegarían a la portada) */
	if ( preg_match( '/<main\b[^>]*>.*?<\/main>/is', $html, $m ) ) {
		$cache['main'] = str_replace( 'href="#"', 'href="javascript:void(0)"', $m[0] );
	}

	/* <footer ...></footer> (indica a footer.js si es la versión simple) */
	if ( preg_match( '/<footer\b[^>]*><\/footer>/', $html, $m ) ) {
		$cache['footer'] = $m[0];
	}

	/* scripts del final del body (header.js lo imprime header.php) */
	if ( preg_match_all( '/<script\s+src="js\/([^"]+)"\s*><\/script>/', $html, $m ) ) {
		$scripts = array();
		foreach ( $m[1] as $js ) {
			/* El HTML estático puede traer versión en el query (header.js?v=...).
			   Se compara sin query: si se cuela otro header.js, vuelve a pintar el
			   header y borra el contador del carrito que agrega header.php. */
			$js_base = preg_replace( '/[?#].*$/', '', $js );
			if ( 'header.js' === $js_base ) {
				continue;
			}
			$scripts[] = $js_base;
		}
		if ( $scripts ) {
			$cache['scripts'] = $scripts;
		}
	}

	return $cache;
}

/* ==================== SEO ==================== */

/** Texto plano recortado para meta description (~155 caracteres). */
function cs_seo_recortar( $texto, $largo = 155 ) {
	$texto = wp_strip_all_tags( (string) $texto, true );
	$texto = trim( preg_replace( '/\s+/', ' ', $texto ) );
	return '' === $texto ? '' : wp_html_excerpt( $texto, $largo, '…' );
}

/**
 * Meta description y Open Graph de ficha, tienda y taxonomías de producto.
 *
 * Las páginas servidas desde el HTML estático ya traen sus metas (cs_piezas);
 * este bloque cubre solo las páginas que genera WooCommerce.
 */
function cs_seo_metas() {
	if ( is_admin() || is_feed() ) {
		return;
	}

	$titulo      = '';
	$descripcion = '';
	$url         = '';
	$imagen      = home_url( '/img/logo-clinicalSkin.jpeg' );
	$tipo        = 'website';

	if ( function_exists( 'is_product' ) && is_product() ) {
		$producto = wc_get_product( get_queried_object_id() );
		if ( ! $producto ) {
			return;
		}
		$titulo      = $producto->get_name();
		$descripcion = $producto->get_short_description();
		if ( '' === trim( wp_strip_all_tags( $descripcion ) ) ) {
			$descripcion = $producto->get_description();
		}
		$url  = get_permalink( $producto->get_id() );
		$tipo = 'product';
		$img  = $producto->get_image_id();
		if ( $img ) {
			$imagen = wp_get_attachment_image_url( $img, 'large' ) ?: $imagen;
		}
	} elseif ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
		$term = get_queried_object();
		if ( ! $term instanceof WP_Term ) {
			return;
		}
		$titulo      = $term->name;
		$descripcion = term_description( $term->term_id, $term->taxonomy );
		if ( '' === trim( wp_strip_all_tags( $descripcion ) ) && function_exists( 'cs_seo_intro_categoria' ) ) {
			$descripcion = cs_seo_intro_categoria( $term->slug );
		}
		if ( '' === trim( wp_strip_all_tags( $descripcion ) ) ) {
			$descripcion = sprintf( 'Productos de %s en Clinical Skin: dermocosmética seleccionada con despacho a todo Chile.', $term->name );
		}
		$enlace = get_term_link( $term );
		$url    = is_wp_error( $enlace ) ? '' : $enlace;
	} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
		$titulo      = 'Productos';
		$descripcion = 'Catálogo de dermocosmética Clinical Skin: protectores solares, limpiadores, sérums e hidratantes de Avène, Eucerin, ISDIN, La Roche-Posay, Uriage y Vichy. Despacho a todo Chile.';
		$url         = wc_get_page_permalink( 'shop' );
	} else {
		return;
	}

	$descripcion = cs_seo_recortar( $descripcion );
	if ( '' === $descripcion ) {
		$descripcion = 'Dermocosmética y cuidado de la piel en Clinical Skin. Productos de Avène, Eucerin, ISDIN, La Roche-Posay, Uriage y Vichy con despacho a todo Chile.';
	}
	$url   = $url ? $url : home_url( '/' );
	$sitio = get_bloginfo( 'name' );

	printf( '<meta name="description" content="%s">' . "\n", esc_attr( $descripcion ) );
	printf( '<meta property="og:locale" content="es_CL">' . "\n" );
	printf( '<meta property="og:type" content="%s">' . "\n", esc_attr( $tipo ) );
	printf( '<meta property="og:site_name" content="%s">' . "\n", esc_attr( $sitio ) );
	printf( '<meta property="og:title" content="%s">' . "\n", esc_attr( $titulo ) );
	printf( '<meta property="og:description" content="%s">' . "\n", esc_attr( $descripcion ) );
	printf( '<meta property="og:url" content="%s">' . "\n", esc_url( $url ) );
	printf( '<meta property="og:image" content="%s">' . "\n", esc_url( $imagen ) );
	printf( '<meta name="twitter:card" content="summary_large_image">' . "\n" );
	printf( '<meta name="twitter:title" content="%s">' . "\n", esc_attr( $titulo ) );
	printf( '<meta name="twitter:description" content="%s">' . "\n", esc_attr( $descripcion ) );
	printf( '<meta name="twitter:image" content="%s">' . "\n", esc_url( $imagen ) );
}
add_action( 'wp_head', 'cs_seo_metas', 5 );

/** Organization + WebSite para identificar la marca y habilitar la caja de búsqueda. */
function cs_seo_datos_estructurados() {
	if ( is_admin() || is_feed() ) {
		return;
	}
	$inicio = home_url( '/' );
	$grafo  = array(
		'@context' => 'https://schema.org',
		'@graph'   => array(
			array(
				'@type'        => 'Organization',
				'@id'          => $inicio . '#organization',
				'name'         => 'Clinical Skin',
				'url'          => $inicio,
				'logo'         => home_url( '/img/logo-clinicalSkin.jpeg' ),
				'contactPoint' => array(
					'@type'             => 'ContactPoint',
					'contactType'       => 'customer service',
					'email'             => 'contacto@clinicalskin.cl',
					'telephone'         => '+56995786158',
					'areaServed'        => 'CL',
					'availableLanguage' => array( 'Spanish' ),
				),
			),
			array(
				'@type'           => 'WebSite',
				'@id'             => $inicio . '#website',
				'url'             => $inicio,
				'name'            => 'Clinical Skin',
				'publisher'       => array( '@id' => $inicio . '#organization' ),
				'inLanguage'      => 'es-CL',
				'potentialAction' => array(
					'@type'       => 'SearchAction',
					'target'      => array(
						'@type'       => 'EntryPoint',
						'urlTemplate' => home_url( '/?s={search_term_string}' ),
					),
					'query-input' => 'required name=search_term_string',
				),
			),
		),
	);
	echo '<script type="application/ld+json">' . wp_json_encode( $grafo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
}
add_action( 'wp_head', 'cs_seo_datos_estructurados', 30 );

/** Agrega la marca (Avène, Eucerin…) al schema Product de WooCommerce. */
function cs_seo_marca_producto( $markup, $producto ) {
	if ( ! $producto instanceof WC_Product ) {
		return $markup;
	}
	$marcas = array(
		'avene'          => 'Avène',
		'eucerin'        => 'Eucerin',
		'isdin'          => 'ISDIN',
		'lrp'            => 'La Roche-Posay',
		'la-roche-posay' => 'La Roche-Posay',
		'uriage'         => 'Uriage',
		'vichy'          => 'Vichy',
	);
	$terms = wp_get_post_terms( $producto->get_id(), 'product_cat', array( 'fields' => 'all' ) );
	if ( is_wp_error( $terms ) ) {
		return $markup;
	}
	foreach ( $terms as $term ) {
		if ( isset( $marcas[ $term->slug ] ) ) {
			$markup['brand'] = array(
				'@type' => 'Brand',
				'name'  => $marcas[ $term->slug ],
			);
			break;
		}
	}
	return $markup;
}
add_filter( 'woocommerce_structured_data_product', 'cs_seo_marca_producto', 10, 2 );

/** La imagen principal de la ficha es el LCP: se carga sin lazy y con prioridad. */
function cs_seo_imagen_principal_lcp( $attr, $attachment ) {
	if ( ! function_exists( 'is_product' ) || ! is_product() || ! $attachment instanceof WP_Post ) {
		return $attr;
	}
	if ( (int) get_post_thumbnail_id( get_queried_object_id() ) === (int) $attachment->ID ) {
		$attr['loading']       = 'eager';
		$attr['fetchpriority'] = 'high';
	}
	return $attr;
}
add_filter( 'wp_get_attachment_image_attributes', 'cs_seo_imagen_principal_lcp', 20, 2 );

/**
 * Texto propio para cada categoría del catálogo.
 *
 * Las categorías de WooCommerce no tienen descripción y el listado es casi
 * solo imágenes: sin texto, Google ve páginas casi vacías y repetidas. Este
 * mapa agrega una introducción única por categoría (marcas y tipos) que se
 * imprime bajo el H1 y alimenta la meta description ya generada.
 */
function cs_seo_intro_categoria( $slug ) {
	$textos = array(
		/* Marcas */
		'avene'                      => 'Avène nació en el centro termal de Avène, en el sur de Francia, y toda su línea se apoya en agua termal calmante y desensibilizante. Aquí encuentras sus básicos para piel sensible: agua termal, limpiadores suaves, cremas reparadoras y protectores solares de alta tolerancia.',
		'eucerin'                    => 'Eucerin es la marca de referencia en piel seca, atópica y con tendencia a la sensibilidad. En esta selección están sus hidratantes con urea y ácido hialurónico, la línea antiedad Hyaluron-Filler, los tratamientos DermoPure para piel grasa y sus protectores solares de acabado ligero.',
		'isdin'                      => 'ISDIN combina dermatología y fotoprotección: sus solares Fusion Water y Wet Skin son conocidos por su textura ultraligera y su uso sobre piel mojada. También encontrarás tratamientos faciales con activos como el ácido hialurónico y la niacinamida.',
		'lrp'                        => 'La Roche-Posay formula con agua termal de La Roche-Posay y activos testeados en pieles sensibles. La selección incluye Effaclar para piel grasa con imperfecciones, la línea de hidratación y fotoprotectores Anthelios de amplio espectro.',
		'la-roche-posay'             => 'La Roche-Posay formula con agua termal de La Roche-Posay y activos testeados en pieles sensibles. La selección incluye Effaclar para piel grasa con imperfecciones, la línea de hidratación y fotoprotectores Anthelios de amplio espectro.',
		'uriage'                     => 'Uriage trabaja con agua termal isotónica rica en minerales, pensada para pieles reactivas. Aquí están sus limpiadores suaves, las brumas y protectores Bariésun, y tratamientos que refuerzan la barrera cutánea sin perfumar de más.',
		'vichy'                      => 'Vichy apoya sus fórmulas en agua termal volcánica y en activos como el ácido hialurónico y el niacinamida. En esta categoría encontrarás Minéral 89, la línea Liftactiv antiedad, los solares Capital Soleil y el cuidado capilar Dercos.',
		/* Tipos de producto */
		'protector-solar'            => 'Protectores solares faciales y corporales con FPS 50+ y amplio espectro UVA/UVB. Opciones fluidas, en bruma, en stick y con acabado seco para piel grasa, piel sensible o uso diario bajo el maquillaje, de Avène, Eucerin, ISDIN, La Roche-Posay, Uriage y Vichy.',
		'protector-solar-corporal'   => 'Fotoprotectores para cuerpo con alta protección y texturas ligeras: sprays de toque seco, leches y formatos resistentes al agua y al sudor. Ideales para exposición prolongada, deporte y para renovar la protección cada dos horas.',
		'agua-termal-en-spray'       => 'Agua termal en spray para calmar, refrescar e hidratar la piel en cualquier momento del día. Se usa después de la limpieza, tras el afeitado o la depilación, para fijar el maquillaje y para aliviar rojeces en pieles reactivas.',
		'bruma-facial'               => 'Brumas faciales ligeras y de rápida absorción, pensadas para hidratar en segundos, refrescar y reaplicar protección sobre el maquillaje. Aportan agua, minerales y activos calmantes sin dejar sensación grasa.',
		'gel-limpiador-facial'       => 'Geles limpiadores faciales que retiran sebo, sudor y residuos sin resecar. Hay fórmulas purificantes con ácido salicílico para piel grasa o con imperfecciones, y versiones suaves para piel sensible y mixta.',
		'balsamo-reparador'          => 'Bálsamos y ungüentos reparadores para zonas muy secas, agrietadas o irritadas: labios, codos, talones y piel atópica. Forman una película protectora que ayuda a restaurar la barrera y alivia la tirantez.',
		'champu'                     => 'Shampoo de farmacia para cuero cabelludo sensible, con tendencia a la caspa o con caída. Fórmulas con activos calmantes y anticaída que limpian con suavidad y respetan el equilibrio del cuero cabelludo.',
		'champu-anticaspa'           => 'Shampoos anticaspa con activos como el piroctone olamine y el ácido salicílico, para reducir descamación, picor y exceso de grasa. Indicados para uso frecuente según el tipo de cabello.',
		'locion-corporal'            => 'Lociones y cremas corporales hidratantes para piel normal, seca o atópica. Texturas de rápida absorción con urea, ceramidas y glicerina que mantienen la hidratación durante todo el día.',
		'serum-hidratante-facial'    => 'Sérums hidratantes con ácido hialurónico, glicerina y agua termal para piel deshidratada. Aportan agua, refuerzan la barrera y preparan la piel para recibir la crema, dejando un acabado luminoso sin sensación pegajosa.',
		'serum-facial-antiedad'      => 'Sérums antiedad concentrados en péptidos, retinoides suaves y antioxidantes para mejorar firmeza, líneas de expresión y luminosidad. Se aplican antes de la crema, mañana y noche según la tolerancia de cada piel.',
		'tratamiento-facial-antiedad' => 'Cremas y tratamientos antiedad para líneas de expresión, pérdida de firmeza y manchas. Combinan ácido hialurónico, péptidos y filtros solares en las fórmulas de día para proteger el resultado.',
		'tratamiento-facial-intensivo' => 'Tratamientos faciales de alta concentración para necesidades puntuales: imperfecciones, manchas o deshidratación intensa. Texturas de noche o de uso localizado que trabajan sobre el problema concreto.',
	);
	return isset( $textos[ $slug ] ) ? $textos[ $slug ] : '';
}

/**
 * Migas de pan estructuradas (BreadcrumbList).
 *
 * Google las usa para mostrar la ruta del sitio en los resultados y entender
 * la jerarquía tienda → categoría → producto.
 */
function cs_seo_migas_estructuradas() {
	if ( is_admin() || is_feed() ) {
		return;
	}

	$items = array();
	$items[] = array( 'Inicio', home_url( '/' ) );

	if ( function_exists( 'is_product' ) && is_product() ) {
		$items[]  = array( 'Productos', wc_get_page_permalink( 'shop' ) );
		$producto = wc_get_product( get_queried_object_id() );
		if ( $producto ) {
			$cats = wp_get_post_terms( $producto->get_id(), 'product_cat' );
			if ( ! is_wp_error( $cats ) && $cats ) {
				$enlace = get_term_link( $cats[0] );
				if ( ! is_wp_error( $enlace ) ) {
					$items[] = array( $cats[0]->name, $enlace );
				}
			}
			$items[] = array( $producto->get_name(), get_permalink( $producto->get_id() ) );
		}
	} elseif ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
		$items[] = array( 'Productos', wc_get_page_permalink( 'shop' ) );
		$term    = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$enlace  = get_term_link( $term );
			$items[] = array( $term->name, is_wp_error( $enlace ) ? home_url( '/' ) : $enlace );
		}
	} elseif ( function_exists( 'is_shop' ) && is_shop() ) {
		$items[] = array( 'Productos', wc_get_page_permalink( 'shop' ) );
	} else {
		return;
	}

	$lista = array();
	foreach ( $items as $i => $item ) {
		$lista[] = array(
			'@type'    => 'ListItem',
			'position' => $i + 1,
			'name'     => $item[0],
			'item'     => $item[1],
		);
	}
	$grafo = array(
		'@context'        => 'https://schema.org',
		'@type'           => 'BreadcrumbList',
		'itemListElement' => $lista,
	);
	echo '<script type="application/ld+json">' . wp_json_encode( $grafo, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>' . "\n";
}
add_action( 'wp_head', 'cs_seo_migas_estructuradas', 31 );

/* ==================== Presentación del nombre del producto ==================== */

/** Marcas con su forma correcta (tilde y mayúsculas). */
function cs_marcas_visibles() {
	return array(
		'AVENE'    => 'Avène',
		'EUCERIN'  => 'Eucerin',
		'ISDIN'    => 'ISDIN',
		'VICHY'    => 'Vichy',
		'URIAGE'   => 'Uriage',
		'BARIESUN' => 'Bariésun',
	);
}

/**
 * Pasa un nombre en MAYÚSCULAS a caja mixta para mostrarlo.
 *
 * Solo presentación: no guarda nada, la base de datos conserva el nombre
 * original. "AVENE AGUA THERMAL 150 ML" → "Avène Agua Thermal 150 ML".
 */
function cs_nombre_visible( $nombre ) {
	$nombre = (string) $nombre;
	if ( '' === trim( $nombre ) ) {
		return $nombre;
	}
	$marcas   = cs_marcas_visibles();
	$siglas   = array( 'ML', 'GR', 'CM', 'KG', 'MG', 'SPF', 'FPS', 'UVA', 'UVB', 'UV', 'AHA', 'BHA', 'LHA', 'HA', 'PCA', 'PPD' );
	$palabras = preg_split( '/(\s+)/u', $nombre, -1, PREG_SPLIT_DELIM_CAPTURE );
	foreach ( $palabras as $i => $palabra ) {
		if ( '' === trim( $palabra ) ) {
			continue;
		}
		$limpia = trim( $palabra, " .,-–/()" );
		if ( isset( $marcas[ $limpia ] ) ) {
			$palabras[ $i ] = str_replace( $limpia, $marcas[ $limpia ], $palabra );
			continue;
		}
		/* Unidades, siglas y tokens con dígitos (F50+, 250ML) se quedan. */
		if ( preg_match( '/\d/', $limpia ) || in_array( $limpia, $siglas, true ) ) {
			continue;
		}
		if ( preg_match( '/^[A-ZÁÉÍÓÚÑ0-9+.\-]+$/u', $limpia ) ) {
			$palabras[ $i ] = mb_convert_case( mb_strtolower( $palabra, 'UTF-8' ), MB_CASE_TITLE, 'UTF-8' );
		}
	}
	return trim( implode( '', $palabras ) );
}

/* Tarjetas del catálogo, productos relacionados y buscador. */
remove_action( 'woocommerce_shop_loop_item_title', 'woocommerce_template_loop_product_title', 10 );
add_action(
	'woocommerce_shop_loop_item_title',
	function () {
		printf(
			'<h2 class="%s">%s</h2>',
			esc_attr( apply_filters( 'woocommerce_product_loop_title_classes', 'woocommerce-loop-product__title' ) ),
			esc_html( cs_nombre_visible( get_the_title() ) )
		);
	},
	10
);

/* Carrito, checkout, correos, pedidos, schema y buscador del admin. */
add_filter(
	'woocommerce_product_get_name',
	function ( $nombre ) {
		return cs_nombre_visible( $nombre );
	},
	10,
	2
);
add_filter(
	'woocommerce_product_variation_get_name',
	function ( $nombre ) {
		return cs_nombre_visible( $nombre );
	},
	10,
	2
);

/**
 * Normaliza el <title> de las fichas a la misma forma visible.
 *
 * El <title> sale del post_title, no de get_name(), por eso necesita su
 * propio filtro; comparte la misma función para no duplicar reglas.
 */
function cs_seo_titulo_producto( $partes ) {
	if ( ! function_exists( 'is_product' ) || ! is_product() || empty( $partes['title'] ) ) {
		return $partes;
	}
	$partes['title'] = cs_nombre_visible( $partes['title'] );
	return $partes;
}
add_filter( 'document_title_parts', 'cs_seo_titulo_producto' );

/**
 * Noindex para páginas utilitarias o duplicadas generadas desde el HTML
 * estático. Carrito, checkout y cuenta ya los marca noindex WooCommerce.
 */
function cs_seo_noindex_utilidades( $robots ) {
	if ( is_page( array( 'carrito', 'confirmacion', 'resultado', 'producto', 'diagnostico-v2', 'productos', 'sample-page' ) ) ) {
		$robots['noindex'] = true;
		$robots['follow']  = true;
	}
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
		$robots['noindex'] = true;
		$robots['follow']  = true;
	}
	return $robots;
}
add_filter( 'wp_robots', 'cs_seo_noindex_utilidades' );

/** Saca del sitemap las páginas utilitarias/duplicadas y el sitemap de autores. */
function cs_seo_excluir_sitemap( $args, $post_type ) {
	if ( 'page' !== $post_type ) {
		return $args;
	}
	$excluir = array();
	foreach ( array( 'carrito', 'confirmacion', 'resultado', 'producto', 'diagnostico-v2', 'productos', 'cart', 'checkout', 'my-account', 'sample-page' ) as $slug ) {
		$pagina = get_page_by_path( $slug );
		if ( $pagina ) {
			$excluir[] = (int) $pagina->ID;
		}
	}
	if ( $excluir ) {
		$args['post__not_in'] = array_merge( isset( $args['post__not_in'] ) ? (array) $args['post__not_in'] : array(), $excluir );
	}
	return $args;
}
add_filter( 'wp_sitemaps_posts_query_args', 'cs_seo_excluir_sitemap', 10, 2 );

add_filter(
	'wp_sitemaps_add_provider',
	function ( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	},
	10,
	2
);

/** Redirige (301) las páginas duplicadas que quedaron del sitio estático. */
function cs_seo_redirigir_duplicados() {
	if ( is_admin() ) {
		return;
	}
	$ruta = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
	if ( ! $ruta ) {
		return;
	}
	$ruta   = untrailingslashit( $ruta ) . '/';
	$mapa   = array(
		'/productos/'      => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' ),
		'/producto/'       => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/shop/' ),
		'/carrito/'        => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' ),
		'/diagnostico-v2/' => home_url( '/diagnostico.html' ),
	);
	if ( isset( $mapa[ $ruta ] ) && $mapa[ $ruta ] ) {
		wp_safe_redirect( $mapa[ $ruta ], 301 );
		exit;
	}
}
add_action( 'template_redirect', 'cs_seo_redirigir_duplicados', 5 );

/* Los enlaces del sitio estático apuntan a archivo.html → página de WP.
   WP sustituye $matches[N] (no $1, que es de mod_rewrite). */
add_action(
	'init',
	function () {
		add_rewrite_rule( '^([^/]+)\.html$', 'index.php?pagename=$matches[1]', 'top' );
	}
);

/* Mandamos nosotros con /css/style.css: quitamos los estilos globales del tema. */
add_action(
	'wp_enqueue_scripts',
	function () {
		foreach ( array( 'global-styles', 'classic-theme-styles', 'wp-block-library', 'wp-block-library-inline-css' ) as $handle ) {
			wp_dequeue_style( $handle );
			wp_deregister_style( $handle );
		}
	},
	999
);

/* ==================== Tienda con el diseño de productos.html ==================== */

/** ¿Estamos en la tienda o en un listado de productos (categoría, etiqueta, atributo)? */
function cs_es_catalogo() {
	return function_exists( 'is_shop' ) && ( is_shop() || is_product_category() || is_product_tag() || is_product_taxonomy() );
}

/* Panel lateral de filtros: mismo sitio que el aside de productos.html. */
add_action(
	'widgets_init',
	function () {
		register_sidebar(
			array(
				'id'            => 'catalogo-filtros',
				'name'          => 'Catálogo (filtros)',
				'description'   => 'Filtros del panel lateral de la tienda.',
				'before_widget' => '<div class="filter-group">',
				'after_widget'  => '</div>',
				'before_title'  => '<h2 class="widgettitle">',
				'after_title'   => '</h2>',
			)
		);
	}
);

/** Abre la página de catálogo: cabecera, miga de pan y panel de filtros. */
function cs_catalogo_abrir() {
	$en_tienda = function_exists( 'is_shop' ) && is_shop();
	$titulo    = $en_tienda ? 'Productos para cada tipo de piel' : single_term_title( '', false );
	$pan       = '<div class="breadcrumb"><a href="' . esc_url( home_url( '/' ) ) . '">Inicio</a> / <a href="' . esc_url( home_url( '/shop/' ) ) . '">Productos</a>';
	if ( ! $en_tienda && $titulo ) {
		$pan .= ' / ' . esc_html( $titulo );
	}
	$pan .= '</div>';

	/* Introducción propia por categoría (marcas y tipos de producto). */
	$intro = '';
	if ( ! $en_tienda && function_exists( 'cs_seo_intro_categoria' ) ) {
		$term = get_queried_object();
		if ( $term instanceof WP_Term ) {
			$intro = cs_seo_intro_categoria( $term->slug );
		}
	}
	?>
	<header class="page-header<?php echo $intro ? ' page-header--intro' : ''; ?>">
		<span class="eyebrow">Catálogo</span>
		<h1><?php echo esc_html( $titulo ); ?></h1>
		<?php if ( $intro ) : ?>
		<p class="page-header__intro"><?php echo esc_html( $intro ); ?></p>
		<p class="page-header__hint">Filtra por tipo de piel o preocupación, o deja que el diagnóstico elija por ti.</p>
		<?php else : ?>
		<p>Filtra por tipo de piel o preocupación, o mejor aún, deja que el diagnóstico elija por ti.</p>
		<?php endif; ?>
	</header>
	<div class="tienda-catalogo">
		<?php echo $pan; // la miga de pan ya viene escapada arriba ?>
		<div class="catalog-layout">
			<div class="catalog-main">
	<?php
}

/** Imprime los mismos términos de producto, separados visualmente por marca y tipo. */
function cs_catalogo_grupos_categorias() {
	$terminos = get_terms(
		array(
			'taxonomy'   => 'product_cat',
			'hide_empty' => true,
			'orderby'    => 'name',
			'order'      => 'ASC',
		)
	);
	if ( is_wp_error( $terminos ) || ! $terminos ) {
		return '';
	}

	$marcas = array( 'avene', 'eucerin', 'isdin', 'lrp', 'uriage', 'vichy' );
	$grupos = array( 'Marcas' => array(), 'Tipos de producto' => array() );
	foreach ( $terminos as $termino ) {
		$grupo = in_array( $termino->slug, $marcas, true ) ? 'Marcas' : 'Tipos de producto';
		$grupos[ $grupo ][] = $termino;
	}

	$actual_id = (int) get_queried_object_id();
	$html      = '';
	foreach ( $grupos as $titulo => $items ) {
		if ( ! $items ) {
			continue;
		}
		$html .= '<div class="filter-group cs-category-group"><h2 class="widgettitle">' . esc_html( $titulo ) . '</h2><ul class="product-categories cs-filter-terms">';
		foreach ( $items as $termino ) {
			$url = get_term_link( $termino );
			if ( is_wp_error( $url ) ) {
				continue;
			}
			$activo = $actual_id === (int) $termino->term_id;
			$html  .= '<li class="cat-item cat-item-' . (int) $termino->term_id . ( $activo ? ' chosen current-cat' : '' ) . '"><a href="' . esc_url( $url ) . '"' . ( $activo ? ' aria-current="page"' : '' ) . '>' . esc_html( $termino->name ) . '</a><span class="count">(' . (int) $termino->count . ')</span></li>';
		}
		$html .= '</ul></div>';
	}
	return $html;
}

/**
 * Cierra el listado y agrega el panel de filtros.
 *
 * El panel va DESPUÉS del loop a propósito: como el tema no declara soporte
 * de WooCommerce, la consulta de productos se arma recién al imprimir el
 * loop, y el widget de precio se salta el panel si esa consulta todavía no
 * existe. La posición visual la fija css/woo.css (columna 1 en el grid y
 * order: -1 en móvil).
 */
function cs_catalogo_cerrar() {
	echo '</div>';
	echo '<aside class="filters-panel">';
	if ( function_exists( 'is_product_category' ) && ( is_product_category() || is_product_tag() || is_product_taxonomy() ) ) {
		echo '<a class="cs-clear-category" href="' . esc_url( wc_get_page_permalink( 'shop' ) ) . '"><span aria-hidden="true">←</span> Ver todos los productos</a>';
	}
	if ( is_active_sidebar( 'catalogo-filtros' ) ) {
		ob_start();
		dynamic_sidebar( 'catalogo-filtros' );
		$widgets = ob_get_clean();
		/* La lista plana del widget se sustituye por los mismos términos en dos
		   grupos semánticos; el widget de precio y su comportamiento se conservan. */
		$widgets = preg_replace(
			'~<div class="filter-group">\s*<h2[^>]*>\s*Categoría\s*</h2>\s*<ul class="product-categories">.*?</ul>\s*</div>\s*~su',
			'',
			$widgets,
			1
		);
		echo cs_catalogo_grupos_categorias();
		echo cs_filtros_ayuda_precio( $widgets );
	} else {
		echo cs_catalogo_grupos_categorias();
	}
	echo '</aside>';
	echo '</div></div>';
}

/**
 * Leyenda del filtro de precio.
 *
 * El widget de WooCommerce muestra el deslizador sin explicar cómo usarlo y
 * mete el botón "Filtrar" antes de la etiqueta de rango (el CSS del tema lo
 * reordena). Aquí se agrega un texto que dice qué hacer.
 */
function cs_filtros_ayuda_precio( $html ) {
	$ayuda     = '<p class="filter-hint">Arrastra los puntos para elegir un rango de precios y, cuando termines, pulsa <strong>Filtrar</strong>.</p>';
	$contador  = 0;
	$nuevo     = str_replace( '<div class="price_slider_wrapper">', '<div class="price_slider_wrapper">' . $ayuda, $html, $contador );
	return $contador ? $nuevo : $html;
}

/* La tarjeta del listado copia la de productos.html: foto, etiquetas,
   título, descripción y pie con precio + botón fantasma "Ver". */
if ( function_exists( 'is_shop' ) ) {
	remove_action( 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_price', 10 );
	remove_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_add_to_cart', 10 );
	add_action( 'woocommerce_before_shop_loop_item_title', 'cs_tienda_etiquetas', 11 );
	add_action( 'woocommerce_after_shop_loop_item_title', 'cs_tienda_descripcion', 8 );
	add_action( 'woocommerce_after_shop_loop_item', 'cs_tienda_pie', 10 );

	/* Botón "Añadir al carrito" de las tarjetas (AJAX, sin recargar). */
	add_action(
		'wp_enqueue_scripts',
		function () {
			if ( ! function_exists( 'is_shop' ) ) {
				return;
			}
			if ( ! ( is_shop() || is_product_category() || is_product_tag() ) ) {
				return;
			}
			$archivo = 'js/tienda-carrito.js';
			wp_enqueue_script(
				'cs-tienda-carrito',
				get_theme_file_uri( $archivo ),
				array(),
				(int) filemtime( get_theme_file_path( $archivo ) ),
				true
			);
		}
	);
}

/**
 * Primer valor de un atributo/taxonomía de un producto.
 *
 * Sin $producto_id usa la del loop (get_the_ID()); con $producto_id sirve
 * para el carrito, donde el "post" actual es la página del carrito.
 */
function cs_primer_termino( $taxonomia, $producto_id = 0 ) {
	$producto_id = $producto_id ? $producto_id : get_the_ID();
	$terminos    = wp_get_object_terms( $producto_id, $taxonomia, array( 'fields' => 'names' ) );
	return ( is_wp_error( $terminos ) || ! $terminos ) ? '' : $terminos[0];
}

/** Etiquetas de la tarjeta: tipo de piel + preocupación (como en el diseño). */
function cs_tienda_etiquetas( $producto_id = 0 ) {
	$etiquetas = array();
	$piel      = cs_primer_termino( 'pa_tipo-de-piel', $producto_id );
	if ( $piel ) {
		$etiquetas[] = array( 'Todo' === $piel ? 'Todo tipo' : 'Piel ' . strtolower( $piel ), 'badge badge-accent' );
	}
	$preocupacion = cs_primer_termino( 'pa_preocupacion', $producto_id );
	if ( ! $preocupacion ) {
		$preocupacion = cs_primer_termino( 'pa_paso', $producto_id );
	}
	if ( $preocupacion ) {
		$etiquetas[] = array( $preocupacion, 'badge' );
	}
	if ( ! $etiquetas ) {
		return;
	}
	echo '<div class="product-tags">';
	foreach ( $etiquetas as $etiqueta ) {
		printf( '<span class="%s">%s</span>', esc_attr( $etiqueta[1] ), esc_html( $etiqueta[0] ) );
	}
	echo '</div>';
}

/**
 * Reemplaza el badge "Sale!" por el porcentaje de descuento ("-20%").
 *
 * WooCommerce imprime la misma etiqueta en la tarjeta del listado y en la
 * ficha del producto, y además el descuento se muestra junto al precio. El
 * porcentaje sale del precio regular y el rebajado; en productos variables se
 * usa el mayor descuento entre sus variaciones.
 */
function cs_badge_descuento( $html, $post, $product ) {
	if ( ! $product instanceof WC_Product ) {
		return $html;
	}
	$porcentaje = cs_porcentaje_descuento( $product );
	if ( $porcentaje < 1 ) {
		return $html;
	}
	return '<span class="onsale">-' . (int) $porcentaje . '%</span>';
}
add_filter( 'woocommerce_sale_flash', 'cs_badge_descuento', 10, 3 );

/**
 * Agrega el porcentaje de descuento ("AHORRAS 31%") junto al precio en la
 * ficha del producto. El badge sobre la foto se mantiene.
 */
function cs_precio_con_descuento( $html, $product ) {
	if ( ! is_product() || ! $product instanceof WC_Product ) {
		return $html;
	}
	if ( $product->get_id() !== get_queried_object_id() ) {
		return $html;
	}
	$porcentaje = cs_porcentaje_descuento( $product );
	if ( $porcentaje < 1 ) {
		return $html;
	}
	return $html . ' <span class="cs-precio-descuento"><span class="cs-precio-descuento__etiqueta">Ahorras</span> <strong>' . (int) $porcentaje . '%</strong></span>';
}
add_filter( 'woocommerce_get_price_html', 'cs_precio_con_descuento', 10, 2 );

/** Porcentaje de descuento de un producto (0 si no está rebajado). */
function cs_porcentaje_descuento( $product ) {
	$pares = array();
	if ( $product->is_type( 'variable' ) ) {
		foreach ( $product->get_children() as $variacion_id ) {
			$variacion = wc_get_product( $variacion_id );
			if ( $variacion ) {
				$pares[] = array( (float) $variacion->get_regular_price(), (float) $variacion->get_sale_price() );
			}
		}
	} else {
		$pares[] = array( (float) $product->get_regular_price(), (float) $product->get_sale_price() );
	}

	$descuento = 0;
	foreach ( $pares as $par ) {
		list( $regular, $rebajado ) = $par;
		if ( $regular > 0 && $rebajado > 0 && $rebajado < $regular ) {
			$descuento = max( $descuento, (int) round( ( ( $regular - $rebajado ) / $regular ) * 100 ) );
		}
	}
	return $descuento;
}

/** Entradilla del producto (la que trae el CSV del catálogo). */
function cs_tienda_descripcion() {
	$producto = wc_get_product( get_the_ID() );
	$texto    = $producto ? $producto->get_short_description() : '';
	if ( '' === trim( $texto ) ) {
		return;
	}
	echo '<p class="desc">' . wp_kses_post( $texto ) . '</p>';
}

/** Pie de la tarjeta: precio a la izquierda y botones "Ver" + "Añadir al carrito". */
function cs_tienda_pie() {
	$producto = wc_get_product( get_the_ID() );
	if ( ! $producto ) {
		return;
	}
	echo '<div class="product-footer">';
	echo '<span class="price">' . $producto->get_price_html() . '</span>';
	echo '<div class="product-footer-actions">';
	printf(
		'<a href="%s" class="btn btn-ghost btn-sm">%s</a>',
		esc_url( $producto->get_permalink() ),
		esc_html__( 'Ver', 'clinicalskin' )
	);
	/* Solo si hay existencias y el producto se puede comprar. */
	if ( $producto->is_in_stock() && $producto->is_purchasable() ) {
		printf(
			'<a href="%s" class="btn btn-primary btn-sm cs-add-to-cart" data-product-id="%d" data-product-type="%s" rel="nofollow" aria-label="%s">%s</a>',
			esc_url( $producto->add_to_cart_url() ),
			(int) $producto->get_id(),
			esc_attr( $producto->get_type() ),
			esc_attr( sprintf( __( 'Añadir %s al carrito', 'clinicalskin' ), $producto->get_name() ) ),
			esc_html__( 'Añadir al carrito', 'clinicalskin' )
		);
	}
	echo '</div>';
	echo '</div>';
}

/* ==================== Carrito con el diseño de carrito.html ==================== */

/** Número de artículos del carrito (para el eyebrow de la cabecera). */
function cs_contador_carrito() {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return 0;
	}
	return (int) WC()->cart->get_cart_contents_count();
}

/** Línea de datos de un producto del carrito: categoría · preocupación. */
function cs_carrito_meta( $producto_id ) {
	$partes = array();
	$cats   = wp_get_post_terms( $producto_id, 'product_cat', array( 'fields' => 'names' ) );
	if ( ! is_wp_error( $cats ) && $cats ) {
		$partes[] = $cats[0];
	}
	$preocupacion = cs_primer_termino( 'pa_preocupacion', $producto_id );
	if ( ! $preocupacion ) {
		$preocupacion = cs_primer_termino( 'pa_paso', $producto_id );
	}
	if ( $preocupacion ) {
		$partes[] = $preocupacion;
	}
	return implode( ' · ', $partes );
}

/* El diseño no muestra "también te puede gustar" en la caja de resumen. */
if ( function_exists( 'is_cart' ) ) {
	remove_action( 'woocommerce_cart_collaterals', 'woocommerce_cross_sell_display' );

	/*
	 * El mensaje nativo de "carrito vacío" es un .woocommerce-info: el JS de
	 * WooCommerce lo toma como un aviso más y lo vuelca sobre la caja de
	 * avisos, duplicándolo. Se sustituye por un ancla invisible en
	 * woocommerce/cart/cart-empty.php, que el mismo JS usa como referencia.
	 */
	remove_action( 'woocommerce_cart_is_empty', 'wc_empty_cart_message', 10 );
}

/*
 * productos.html sigue en el sitio estático, pero su equivalente en
 * WooCommerce es /shop/: cualquier enlace o URL antigua se redirige (301).
 */
add_action( 'template_redirect', 'cs_redirigir_productos' );
function cs_redirigir_productos() {
	$ruta = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
	if ( $ruta && preg_match( '#^/productos\.html/?$#', $ruta ) ) {
		wp_safe_redirect( home_url( '/shop/' ), 301 );
		exit;
	}
}

/*
 * El diagnóstico (resultado.html) enlaza sus productos con las rutas del sitio
 * estático: producto.html?id=<sku> y carrito.html. Ambas se traducen a
 * WooCommerce para que el recorrido siga el sistema de ventas (los id del
 * catálogo del diagnóstico son los SKU de los productos).
 * Prioridad 5: antes que redirect_canonical (10), para que no añada una
 * redirección intermedia.
 */
add_action( 'template_redirect', 'cs_redirigir_diagnostico', 5 );
function cs_redirigir_diagnostico() {
	$ruta = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
	if ( ! $ruta ) {
		return;
	}

	/* El logo y los enlaces del menú apuntan a index.html: aquí no existe. */
	if ( preg_match( '#^/index\.html/?$#', $ruta ) ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}

	/* carrito.html → carrito de WooCommerce (el estático usa localStorage). */
	if ( preg_match( '#^/carrito\.html/?$#', $ruta ) ) {
		wp_safe_redirect( wc_get_cart_url(), 301 );
		exit;
	}

	/* Nombre antiguo del diagnóstico: diagnostico-v2.html → diagnostico.html. */
	if ( preg_match( '#^/diagnostico-v2\.html/?$#', $ruta ) ) {
		wp_safe_redirect( home_url( '/diagnostico.html' ), 301 );
		exit;
	}

	/* producto.html?id=<sku> → ficha del producto; sin id válido → catálogo. */
	if ( preg_match( '#^/producto\.html/?$#', $ruta ) ) {
		$sku         = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$producto_id = 0;
		if ( $sku && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$producto_id = (int) wc_get_product_id_by_sku( $sku );
		}
		/* Enlaces antiguos de la portada estática: id largo → SKU real. */
		if ( ! $producto_id && $sku && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$legado = array(
				'eucerin-gel-limpiador-dermopure-ultra-150ml'                              => 'CS-WEB-041',
				'avene-eau-agua-termal-avene-calmante-desensibilizante-y-suavizante-300'   => 'CS-AVE-001',
				'eucerin-crema-facial-dermopure-accion-intensiva-noche-40ml'               => 'CS-EUC-008',
				'vichy-mineral-89-serum-facial-hidratante-50ml'                            => 'CS-WEB-036',
				'vichy-liftactiv-serum-collagen-specialist-16'                             => 'CS-WEB-034',
				'eucerin-serum-facial-hyaluron-filler-elasticity-3d-30ml'                  => 'CS-WEB-028',
				'eucerin-crema-de-noche-hyaluron-filler-elasticity-facial-50ml'            => 'CS-EUC-020',
				'eucerin-repuesto-crema-facial-eucerin-hyaluron-filler-refill-dia-50ml'    => 'CS-WEB-029',
				'eucerin-protector-solar-hydro-fluid-facial-ultra-light-fps50-50ml'        => 'CS-EUC-027',
				'lrp-effaclar-gel-m-limpiador-purificante-400ml'                           => 'CS-WEB-009',
				'eucerin-unguento-reparador-aquaphor-55ml'                                 => 'CS-EUC-029',
			);
			if ( isset( $legado[ $sku ] ) ) {
				$producto_id = (int) wc_get_product_id_by_sku( $legado[ $sku ] );
			}
		}
		/* Último recurso: que el id coincida con el slug del producto. */
		if ( ! $producto_id && $sku ) {
			$por_slug = get_page_by_path( sanitize_title( $sku ), OBJECT, 'product' );
			if ( $por_slug ) {
				$producto_id = (int) $por_slug->ID;
			}
		}
		if ( $producto_id && 'publish' !== get_post_status( $producto_id ) ) {
			$producto_id = 0;
		}
		wp_safe_redirect( $producto_id ? get_permalink( $producto_id ) : wc_get_page_permalink( 'shop' ), 301 );
		exit;
	}
}

/* Botones ± y refresco automático de totales en la página del carrito. */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			$archivo_carrito = 'js/carrito.js';
			wp_enqueue_script(
				'cs-carrito',
				get_theme_file_uri( $archivo_carrito ),
				array(),
				(int) filemtime( get_theme_file_path( $archivo_carrito ) ),
				true
			);
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
			wp_enqueue_script(
				'cs-pago',
				get_theme_file_uri( 'js/pago.js' ),
				array( 'jquery' ),
				'1.0.0',
				true
			);
			/* El JS de localización de direcciones vuelve a escribir las
			   etiquetas con los textos genéricos ("Población",
			   "Apartamento…") y el diseño ya trae las suyas. Se quita de las
			   dependencias registradas para no provocar el aviso de WP_Scripts. */
			global $wp_scripts;
			if ( isset( $wp_scripts->registered ) ) {
				foreach ( $wp_scripts->registered as $registro ) {
					$registro->deps = array_diff( (array) $registro->deps, array( 'wc-address-i18n' ) );
				}
			}
			wp_dequeue_script( 'wc-address-i18n' );
			wp_deregister_script( 'wc-address-i18n' );
		}
	}
);

/* Feedback inmediato del botón nativo de WooCommerce en la ficha. */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$archivo = 'js/feedback-carrito.js';
		wp_enqueue_script(
			'cs-feedback-carrito',
			get_theme_file_uri( $archivo ),
			array(),
			(int) filemtime( get_theme_file_path( $archivo ) ),
			true
		);
	}
);

/*
 * "Añadir rutina completa" (resultado.html) apuntaba al carrito estático
 * (localStorage + carrito.html): aquí se reutiliza ese botón para meter los
 * productos en la bolsa de WooCommerce. El mapa nombre → id sale del catálogo
 * real para no duplicar datos.
 */
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return;
		}
		$archivo = 'js/puente-diagnostico.js';
		wp_enqueue_script(
			'cs-puente-diagnostico',
			get_theme_file_uri( $archivo ),
			array(),
			(int) filemtime( get_theme_file_path( $archivo ) ),
			true
		);
		$productos = array();
		$por_sku   = array();
		foreach ( wc_get_products( array( 'limit' => -1, 'return' => 'objects' ) ) as $producto ) {
			$productos[ $producto->get_name() ] = $producto->get_id();
			$sku = $producto->get_sku();
			if ( $sku ) {
				$por_sku[ $sku ] = $producto->get_id();
			}
		}

		/* Enlaces antiguos con ids largos de la portada estática: se mapean a
		   los SKU reales para que resuelvan el product_id aunque el catálogo
		   del diagnóstico ya use exclusivamente los SKU publicados. */
		$legado = array(
			'eucerin-gel-limpiador-dermopure-ultra-150ml'                              => 'CS-WEB-041',
			'avene-eau-agua-termal-avene-calmante-desensibilizante-y-suavizante-300'   => 'CS-AVE-001',
			'eucerin-crema-facial-dermopure-accion-intensiva-noche-40ml'               => 'CS-EUC-008',
			'vichy-mineral-89-serum-facial-hidratante-50ml'                            => 'CS-WEB-036',
			'vichy-liftactiv-serum-collagen-specialist-16'                             => 'CS-WEB-034',
			'eucerin-serum-facial-hyaluron-filler-elasticity-3d-30ml'                  => 'CS-WEB-028',
			'eucerin-crema-de-noche-hyaluron-filler-elasticity-facial-50ml'            => 'CS-EUC-020',
			'eucerin-repuesto-crema-facial-eucerin-hyaluron-filler-refill-dia-50ml'    => 'CS-WEB-029',
			'eucerin-protector-solar-hydro-fluid-facial-ultra-light-fps50-50ml'        => 'CS-EUC-027',
			'lrp-effaclar-gel-m-limpiador-purificante-400ml'                           => 'CS-WEB-009',
			'eucerin-unguento-reparador-aquaphor-55ml'                                 => 'CS-EUC-029',
		);
		foreach ( $legado as $id_estatico => $sku ) {
			if ( isset( $por_sku[ $sku ] ) ) {
				$por_sku[ $id_estatico ] = $por_sku[ $sku ];
				continue;
			}
			$producto_id = (int) wc_get_product_id_by_sku( $sku );
			if ( $producto_id ) {
				$por_sku[ $id_estatico ] = $producto_id;
			}
		}
		wp_add_inline_script(
			'cs-puente-diagnostico',
			'window.__csDiagnosticoWoo = ' . wp_json_encode(
				array(
					'productos' => $productos,
					'porSku'    => $por_sku,
					'carrito'   => wc_get_cart_url(),
				)
			) . ';',
			'before'
		);
	}
);

/* ==================== Checkout con el formato de checkout.html ==================== */

if ( function_exists( 'is_checkout' ) ) {
	/*
	 * La tabla de resumen va en la columna derecha y los métodos de pago en
	 * la tarjeta "Pago" de la izquierda: el bloque de pago se desengancha
	 * para poder imprimirlo dentro de esa tarjeta (sigue siendo el mismo
	 * div.woocommerce-checkout-payment que sustituye el JS al actualizar).
	 */
	remove_action( 'woocommerce_checkout_order_review', 'woocommerce_checkout_payment', 20 );

	/* El checkout.html no muestra el formulario de cupón: se aplica en el carrito. */
	remove_action( 'woocommerce_before_checkout_form', 'woocommerce_checkout_coupon_form', 10 );
}

/** Botón de pago: como en el diseño, empieza por "Pagar". */
add_filter(
	'woocommerce_order_button_text',
	function () {
		return 'Pagar';
	}
);

/** Fila de producto (.os-item) del resumen de la columna derecha. */
function cs_resumen_pedido() {
	if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
		return;
	}
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( empty( $item['data'] ) ) {
			continue;
		}
		$producto = $item['data'];
		?>
		<div class="os-item">
			<div class="os-thumb"><?php echo wp_kses_post( $producto->get_image() ); ?></div>
			<div class="os-copy">
				<strong><?php echo esc_html( $producto->get_name() ); ?></strong>
				<span>Cant. <?php echo (int) $item['quantity']; ?></span>
			</div>
			<span class="os-price"><?php echo wp_kses_post( wc_price( $item['line_subtotal'] ) ); ?></span>
		</div>
		<?php
	}
}

/** Campos de facturación con las etiquetas y el orden del diseño. */
add_filter( 'woocommerce_checkout_fields', 'cs_campos_checkout' );
function cs_campos_checkout( $campos ) {
	if ( empty( $campos['billing'] ) ) {
		return $campos;
	}
	$billing = $campos['billing'];

	/* El diseño no pide empresa ni código postal. */
	unset( $billing['billing_company'] );
	unset( $billing['billing_postcode'] );

	$ajustes = array(
		'billing_country'    => array( 'label' => 'País', 'class' => array( 'form-row', 'field', 'full', 'cs-campo-oculto' ), 'priority' => 5 ),
		'billing_email'      => array( 'label' => 'Correo electrónico', 'placeholder' => 'tu@correo.com', 'class' => array( 'form-row', 'field', 'full' ), 'priority' => 10 ),
		'billing_first_name' => array( 'label' => 'Nombre', 'placeholder' => 'Tu nombre', 'class' => array( 'form-row', 'field' ), 'priority' => 20 ),
		'billing_last_name'  => array( 'label' => 'Apellido', 'placeholder' => 'Tu apellido', 'class' => array( 'form-row', 'field' ), 'priority' => 30 ),
		'billing_phone'      => array( 'label' => 'Teléfono', 'placeholder' => '+56 9 1234 5678', 'required' => true, 'class' => array( 'form-row', 'field', 'full' ), 'priority' => 40 ),
		'billing_state'      => array( 'label' => 'Región', 'class' => array( 'form-row', 'field', 'address-field' ), 'priority' => 50 ),
		'billing_city'       => array( 'label' => 'Comuna', 'class' => array( 'form-row', 'field', 'address-field' ), 'priority' => 60 ),
		'billing_address_1'  => array( 'label' => 'Dirección', 'placeholder' => 'Av. Providencia 1234', 'class' => array( 'form-row', 'field', 'full', 'address-field' ), 'priority' => 70 ),
		'billing_address_2'  => array( 'label' => 'Número y depto. / oficina', 'placeholder' => '502', 'required' => false, 'class' => array( 'form-row', 'field', 'full', 'address-field' ), 'priority' => 80 ),
	);

	foreach ( $ajustes as $clave => $datos ) {
		if ( ! isset( $billing[ $clave ] ) ) {
			continue;
		}
		foreach ( $datos as $propiedad => $valor ) {
			$billing[ $clave ][ $propiedad ] = $valor;
		}
	}

	uasort(
		$billing,
		function ( $a, $b ) {
			$pa = isset( $a['priority'] ) ? (int) $a['priority'] : 100;
			$pb = isset( $b['priority'] ) ? (int) $b['priority'] : 100;
			return $pa - $pb;
		}
	);

	$campos['billing'] = $billing;

	/* "Notas adicionales" es la referencia de entrega del diseño
	   (WooCommerce agrega solo el sufijo "(opcional)"). */
	if ( isset( $campos['order']['order_comments'] ) ) {
		$campos['order']['order_comments']['label']       = 'Referencia';
		$campos['order']['order_comments']['placeholder'] = 'Torre B, junto al parque';
		$campos['order']['order_comments']['class']       = array( 'form-row', 'field', 'full', 'notes' );
	}

	return $campos;
}

/* ==================== Descuento de la rutina (pack -10%) ==================== */

/*
 * El diseño estático resta 10% cuando el carrito tiene la rutina completa
 * ("Pack rutina completa": js/compra.js y el total de js/resultado-pro.js).
 * Aquí ese 10% es el cupón "rutina", pero solo para lo que viene del
 * diagnóstico: el puente (theme/js/puente-diagnostico.js) avisa con
 * wc-ajax=cs_rutina qué ids trae la rutina y eso queda en la sesión; el
 * cupón se aplica y se quita solo según cuántos de esos ids siguen en la
 * bolsa, así dos productos sueltos de la tienda no tienen descuento.
 */

/** Ids de la rutina que vinieron del diagnóstico (sesión de la bolsa). */
function cs_ids_rutina() {
	if ( ! function_exists( 'WC' ) || ! WC()->session ) {
		return array();
	}
	$ids = WC()->session->get( 'cs_rutina_ids' );
	return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
}

/** Cuántos de esos ids están hoy en el carrito. */
function cs_rutina_en_carrito( $carrito ) {
	$ids    = cs_ids_rutina();
	$dentro = 0;
	foreach ( $carrito->get_cart() as $item ) {
		if ( ! empty( $item['product_id'] ) && in_array( (int) $item['product_id'], $ids, true ) ) {
			++$dentro;
		}
	}
	return $dentro;
}

/* El puente guarda en la sesión los ids que trae la rutina del resultado. */
add_action(
	'wc_ajax_cs_rutina',
	function () {
		$ids    = isset( $_POST['ids'] ) ? array_filter( array_map( 'intval', explode( ',', sanitize_text_field( wp_unslash( $_POST['ids'] ) ) ) ) ) : array();
		$guardo = false;
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'cs_rutina_ids', array_values( $ids ) );
			$guardo = true;
		}
		wp_send_json( array( 'ok' => $guardo, 'ids' => array_values( $ids ) ) );
	}
);

add_action(
	'woocommerce_before_calculate_totals',
	function ( $carrito ) {
		static $corriendo = false;
		if ( $corriendo || ! function_exists( 'WC' ) || ! $carrito instanceof WC_Cart ) {
			return;
		}
		/* Bolsa vacía: se olvida la rutina, para que la próxima compra arranque en cero. */
		if ( $carrito->is_empty() ) {
			if ( WC()->session ) {
				WC()->session->set( 'cs_rutina_ids', array() );
			}
			return;
		}
		$corriendo  = true;
		$aplicado   = in_array( 'rutina', array_map( 'strtolower', $carrito->get_applied_coupons() ), true );
		$deLaRutina = cs_rutina_en_carrito( $carrito );
		/* Si el cupón aún no existe en esta instalación, no se intenta: así
		   no aparece "el cupón no existe" en el resumen del pedido. */
		$cupon_rutina = function_exists( 'wc_get_coupon_id_by_code' ) ? (int) wc_get_coupon_id_by_code( 'rutina' ) : 0;
		if ( $deLaRutina >= 2 && ! $aplicado && $cupon_rutina ) {
			$carrito->apply_coupon( 'rutina' );
		} elseif ( $deLaRutina < 2 && $aplicado ) {
			$carrito->remove_coupon( 'rutina' );
		}
		$corriendo = false;
	},
	20,
	1
);

/* Escrito a mano, el código solo sirve con la rutina del diagnóstico (2 o más). */
add_filter(
	'woocommerce_coupon_is_valid',
	function ( $valido, $cupon, $descuentos ) {
		if ( $valido && 'rutina' === strtolower( $cupon->get_code() ) && function_exists( 'WC' ) && WC()->cart ) {
			$valido = cs_rutina_en_carrito( WC()->cart ) >= 2;
		}
		return $valido;
	},
	10,
	3
);

/* La fila del descuento se llama como en checkout.html y no trae "Eliminar":
   el descuento es del pack, no de un cupón que el usuario haya escrito. */
add_filter(
	'woocommerce_cart_totals_coupon_label',
	function ( $etiqueta, $cupon ) {
		if ( 'rutina' === strtolower( $cupon->get_code() ) ) {
			return 'Pack rutina completa (-10%)';
		}
		return $etiqueta;
	},
	10,
	2
);

add_filter(
	'woocommerce_cart_totals_coupon_html',
	function ( $html, $cupon ) {
		if ( 'rutina' === strtolower( $cupon->get_code() ) ) {
			return preg_replace( '/<a[^>]*woocommerce-remove-coupon[^>]*>.*?<\/a>/', '', $html );
		}
		return $html;
	},
	10,
	2
);

/* ==================== Correos transaccionales con la marca ==================== */

/* El logo pequeño y horizontal evita cargar el PNG grande en cada correo. */
add_filter(
	'option_woocommerce_email_header_image',
	function ( $imagen ) {
		return home_url( '/img/email-header-clinicalskin.jpg' );
	}
);
add_filter(
	'option_woocommerce_email_header_alignment',
	function ( $alineacion ) {
		return 'center';
	}
);

/* Titulares y resumen en español, con una jerarquía editorial consistente. */
add_filter( 'woocommerce_email_heading_customer_processing_order', function () { return '¡Gracias por tu pedido!'; } );
add_filter( 'woocommerce_email_heading_customer_enviado_order', function () { return '¡Tu pedido va en camino!'; } );
add_filter( 'woocommerce_email_heading_customer_completed_order', function () { return '¡Tu pedido fue entregado!'; } );
add_filter(
	'woocommerce_email_order_details_heading',
	function ( $heading, $order, $email ) {
		return cs_email_is_branded_order_email( $email ) ? '' : $heading;
	},
	10,
	3
);
add_filter(
	'woocommerce_email_display_order_number',
	function ( $display, $order, $email ) {
		return cs_email_is_branded_order_email( $email ) ? false : $display;
	},
	10,
	3
);

function cs_email_is_branded_order_email( $email ) {
	return is_object( $email ) && in_array(
		$email->id,
		array( 'customer_processing_order', 'customer_enviado_order', 'customer_completed_order' ),
		true
	);
}

/** Muestra hitos reales del pedido; “Enviado” se actualiza manualmente. */
function cs_email_order_progress( $order, $sent_to_admin, $plain_text, $email ) {
	if ( $sent_to_admin || ! ( $order instanceof WC_Order ) ) {
		return;
	}

	$status = $order->get_status();
	if ( in_array( $status, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
		return;
	}

	$steps = array( 'Pedido recibido', 'En proceso', 'Enviado', 'Entregado' );
	$icons = array( 'bag', 'card', 'truck', 'home' );
	$stage = array(
		'pending'    => 1,
		'on-hold'    => 1,
		'processing' => 2,
		'enviado'    => 3,
		'completed' => 4,
	);
	$current = isset( $stage[ $status ] ) ? $stage[ $status ] : 1;

	if ( $plain_text ) {
		echo "\nSEGUIMIENTO DEL PEDIDO\n";
		foreach ( $steps as $index => $label ) {
			echo ( $index + 1 <= $current ? '[✓] ' : '[ ] ' ) . $label . ( $index < count( $steps ) - 1 ? '  >  ' : "\n" );
		}
		echo 'Estado actual: ' . $steps[ $current - 1 ] . "\n\n";
		return;
	}

	$description = 3 === $current
		? 'Tu pedido fue despachado. El estado se actualizará cuando confirmemos su entrega.'
		: ( 4 === $current
			? 'Tu pedido figura como entregado. ¡Esperamos que disfrutes tu compra!'
			: ( 2 === $current
				? 'Recibimos tu compra y ya estamos preparando cuidadosamente tu pedido.'
				: 'Recibimos tu pedido. Te iremos contando cómo avanza.' ) );

	echo '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:8px 0 24px">';
	echo '<tr>';
	foreach ( $steps as $index => $label ) {
		$step_number = $index + 1;
		$reached     = $step_number <= $current;
		$active      = $step_number === $current;
		$label_color = $active ? '#65452f' : ( $reached ? '#78553c' : '#94877b' );
		$badge       = home_url( '/img/email-icons/step-' . $icons[ $index ] . ( $reached ? '-active.png' : '-idle.png' ) );
		echo '<td width="10%" align="center" valign="middle" style="width:10%;padding:0">';
		echo '<img src="' . esc_url( $badge ) . '" width="52" height="52" alt="" style="display:block;width:52px;height:52px;max-width:52px;margin:0 auto;padding:0;border:0;outline:none;text-decoration:none" />';
		echo '</td>';
		if ( $step_number < count( $steps ) ) {
			$line_color = $step_number < $current ? '#a96e4d' : '#eadfd3';
			echo '<td width="20%" valign="middle" style="width:20%;padding:0"><div style="height:1px;margin-top:26px;background-color:' . esc_attr( $line_color ) . '"></div></td>';
		}
	}
	echo '</tr><tr>';
	foreach ( $steps as $index => $label ) {
		$step_number = $index + 1;
		$reached     = $step_number <= $current;
		$active      = $step_number === $current;
		$label_color = $active ? '#65452f' : ( $reached ? '#78553c' : '#94877b' );
		echo '<td width="10%" align="center" valign="top" style="width:10%;padding:7px 0 0;color:' . esc_attr( $label_color ) . ';font-family:Arial,sans-serif;font-size:11px;line-height:14px;font-weight:' . ( $active ? 'bold' : 'normal' ) . '">' . esc_html( $label ) . '</td>';
		if ( $step_number < count( $steps ) ) {
			echo '<td width="20%" style="width:20%;padding:0"></td>';
		}
	}
	echo '</tr><tr><td colspan="7" align="center" style="padding:12px 8px 0;color:#76675b;font-family:Arial,sans-serif;font-size:13px;line-height:1.55">' . esc_html( $description ) . '</td></tr></table>';
}

/** Encabezado del resumen, con número y fecha reales del pedido. */
function cs_email_order_summary_open( $order ) {
	if ( ! ( $order instanceof WC_Order ) ) {
		return;
	}
	$GLOBALS['cs_email_branded_order_summary'] = true;
	echo '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:20px 0 0;border:1px solid #eadfd3;border-radius:10px;background:#fffdfa"><tr><td style="padding:16px 18px 8px">';
	echo '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td width="58" valign="middle" style="width:58px;padding:0">';
		echo '<img src="' . esc_url( home_url( '/img/email-icons/summary-document.png' ) ) . '" width="52" height="52" alt="" style="display:block;width:52px;height:52px;max-width:52px;margin:0;padding:0;border:0" />';
	echo '</td><td valign="middle"><div style="color:#573627;font-family:Georgia,serif;font-size:22px;line-height:1.2;font-weight:bold">Resumen del pedido</div>';
	echo '<div style="padding-top:4px;color:#76675b;font-family:Arial,sans-serif;font-size:13px;line-height:1.4">Pedido #' . esc_html( $order->get_order_number() ) . ' &nbsp;&middot;&nbsp; ' . esc_html( wc_format_datetime( $order->get_date_created() ) ) . '</div></td></tr></table>';
	echo '</td></tr><tr><td style="padding:4px 16px 16px">';
}

/** Cierra el contenedor del resumen del pedido. */
function cs_email_order_summary_close() {
	echo '</td></tr></table>';
	$GLOBALS['cs_email_branded_order_summary'] = false;
}

/* El método de pago queda fuera del resumen, como en la composición aprobada. */
add_filter(
	'woocommerce_get_order_item_totals',
	function ( $totals, $order, $tax_display ) {
		if ( ! empty( $GLOBALS['cs_email_branded_order_summary'] ) ) {
			unset( $totals['payment_method'] );
		}
		return $totals;
	},
	20,
	3
);

/** Banda breve de confianza, inspirada en la composición de referencia. */
function cs_email_brand_trust_strip() {
	$items = array(
		array( 'trust-leaf.png', 'Dermocosmética<br>de confianza' ),
		array( 'trust-advice.png', 'Asesoría personalizada<br>en tu rutina' ),
		array( 'trust-shield.png', 'Pago seguro<br>con Webpay' ),
		array( 'trust-package.png', 'Envíos a<br>todo Chile' ),
	);
	echo '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:28px 0 18px;border-top:1px solid #eadfd3;border-bottom:1px solid #eadfd3"><tr>';
	foreach ( $items as $index => $item ) {
		$divider = 0 === $index ? '' : 'border-left:1px solid #eadfd3;';
		echo '<td width="25%" align="center" valign="top" style="width:25%;padding:14px 4px 16px;' . $divider . '">';
		echo '<img src="' . esc_url( home_url( '/img/email-icons/' . $item[0] ) ) . '" width="48" height="48" alt="" style="display:block;width:48px;height:48px;max-width:48px;margin:0 auto;padding:0;border:0" />';
		echo '<div style="padding-top:8px;color:#78695d;font-family:Arial,sans-serif;font-size:11px;line-height:14px">' . $item[1] . '</div></td>';
	}
	echo '</tr></table>';
}

/* Contacto visible y banda gráfica del pie, ambos reutilizables por los correos. */
add_filter(
	'woocommerce_email_footer_text',
	function ( $texto ) {
		$correo   = 'contacto@clinicalskin.cl';
		$whatsapp = 'https://wa.me/56995786158';
		return '<p>Si tienes alguna duda sobre tu pedido, escríbenos a <a href="mailto:' . esc_attr( $correo ) . '">' . esc_html( $correo ) . '</a> o contáctanos por <a href="' . esc_url( $whatsapp ) . '">WhatsApp</a> &rarr;</p>';
	}
);

/* Colores, espaciado y tabla de pedido: solo presentación, Woo mantiene todos
   los importes, productos, direcciones y acciones del mensaje original. */
add_filter(
	'woocommerce_email_styles',
	function ( $css ) {
		$css .= '
			body, #outer_wrapper { background-color: #f5eee6 !important; color: #5b4d41 !important; }
			#template_container { border: 1px solid #eadfd3 !important; border-radius: 8px !important; background: #fffdfa !important; }
			#template_header { background: #fffdfa !important; border-bottom: 1px solid #eee4d9 !important; }
			#template_header_image { padding: 22px 28px 8px !important; text-align: center !important; }
			#template_header_image p { margin: 0 !important; text-align: center !important; }
			#template_header_image a { display: inline-block !important; text-align: center !important; }
			#template_header_image img { display: block !important; width: 230px !important; max-width: 82% !important; height: auto !important; margin: 0 auto !important; }
			#header_wrapper { padding: 14px 30px 22px !important; }
			#header_wrapper h1 { color: #553c2d !important; font-family: Georgia, serif !important; font-size: 25px !important; font-weight: 500 !important; line-height: 1.3 !important; text-align: center !important; }
			#body_content { background: #fffdfa !important; }
			#body_content_inner_cell { padding: 20px 30px !important; }
			#body_content_inner { color: #5f5349 !important; font-family: Arial, sans-serif !important; font-size: 15px !important; line-height: 1.65 !important; }
			#body_content_inner h2, #body_content_inner h3 { color: #553c2d !important; font-family: Georgia, serif !important; }
			#body_content_inner h2 { font-size: 20px !important; }
			#body_content_inner a { color: #945f3d !important; }
			#body_content_inner .email-introduction { margin: 0 0 18px !important; color: #5f5349 !important; }
			#body_content_inner .email-introduction p { margin-top: 0 !important; }
			#body_content_inner .email-order-details-heading { margin: 24px 0 12px !important; color: #553c2d !important; font-family: Georgia, serif !important; font-size: 20px !important; }
			#body_content_inner table.email-order-details { border: 1px solid #eadfd3 !important; border-collapse: separate !important; border-spacing: 0 !important; border-radius: 6px !important; overflow: hidden !important; }
			#body_content_inner table.email-order-details .td { border: 0 !important; border-bottom: 1px solid #eee4d9 !important; color: #5b4d41 !important; background: #fffdfa !important; }
			#body_content_inner table.email-order-details thead th.td { background: #f5ece2 !important; color: #543d2e !important; font-size: 12px !important; letter-spacing: .04em !important; text-transform: uppercase !important; }
			#body_content_inner table.email-order-details tr.order-totals th.td,
			#body_content_inner table.email-order-details tr.order-totals td.td { background: #fcf8f3 !important; }
			#body_content_inner table.email-order-details tr.order-totals-last th.td,
			#body_content_inner table.email-order-details tr.order-totals-last td.td { background: #f3e7da !important; color: #4f392b !important; font-weight: 700 !important; }
			#body_content_inner .email-order-item-thumbnail img { width: 56px !important; height: 56px !important; object-fit: cover !important; border-radius: 6px !important; }
			#body_content_inner .email-order-item-meta { color: #76675b !important; font-size: 12px !important; }
			#body_content_inner .address { border: 1px solid #eadfd3 !important; border-radius: 6px !important; background: #fcf8f3 !important; padding: 16px !important; }
			#body_content_inner address { color: #5f5349 !important; font-style: normal !important; line-height: 1.6 !important; }
			hr { border-top-color: #eadfd3 !important; opacity: .65 !important; }
			#template_footer { border-top: 1px solid #eadfd3 !important; background: #f6f0e9 !important; }
			#credit { color: #78695d !important; text-align: center !important; font-size: 12px !important; line-height: 1.6 !important; }
			#credit a { color: #895b3b !important; }
			.button { background-color: #8b5d3c !important; border-radius: 4px !important; color: #fffdfa !important; }
		';
		$fondo_email = esc_url_raw( home_url( '/img/producto-fondo.jpg' ) );
		$css        .= '
			#wrapper { width: 100% !important; max-width: 860px !important; }
			#outer_wrapper td[width="860"] { width: 860px !important; max-width: 860px !important; }
			#inner_wrapper, #template_container { width: 100% !important; max-width: 860px !important; }
			body, #outer_wrapper { background-color: #f8f0e8 !important; }
			#outer_wrapper { background-image: url("' . $fondo_email . '") !important; background-position: center top !important; background-repeat: no-repeat !important; background-size: cover !important; }
			#inner_wrapper { background-color: transparent !important; }
			#template_header_image { padding: 0 !important; background: #fbf5ef !important; }
			#template_header_image p { margin: 0 !important; padding: 0 !important; }
			#template_header_image img { display: block !important; width: 100% !important; max-width: 860px !important; height: auto !important; margin: 0 auto !important; }
			#template_container { border: 1px solid #eadfd3 !important; border-radius: 0 !important; background: #fffdfa !important; }
			#template_header { border: 0 !important; background: #fffdfa !important; }
			#header_wrapper { padding: 22px 24px 8px !important; }
			#header_wrapper h1 { margin: 0 !important; color: #573627 !important; font-family: Georgia, serif !important; font-size: 38px !important; font-weight: 500 !important; line-height: 1.15 !important; text-align: center !important; }
			#body_content { background: #fffdfa !important; }
			#body_content_inner_cell { padding: 14px 28px 24px !important; }
			#body_content_inner { color: #51463f !important; font-family: Arial, sans-serif !important; font-size: 15px !important; line-height: 1.55 !important; }
			#body_content_inner .email-brand-subtitle { margin: 0 0 14px !important; color: #927866 !important; font-family: Arial, sans-serif !important; font-size: 11px !important; letter-spacing: 4px !important; line-height: 1.5 !important; text-align: center !important; }
			#body_content_inner .email-introduction { margin: 4px 0 20px !important; }
			#body_content_inner .email-introduction p { margin-top: 0 !important; }
			#body_content_inner table.email-order-details { border: 1px solid #eadfd3 !important; border-collapse: separate !important; border-spacing: 0 !important; border-radius: 7px !important; overflow: hidden !important; }
			#body_content_inner table.email-order-details thead th.td { padding: 12px 10px !important; border-bottom: 1px solid #eadfd3 !important; background: #f8f1e8 !important; color: #876650 !important; font-size: 11px !important; font-weight: 500 !important; letter-spacing: 1px !important; text-transform: uppercase !important; }
			#body_content_inner table.email-order-details tbody td.td { padding: 14px 10px !important; border-bottom: 1px solid #f0e8df !important; background: #fffdfa !important; }
			#body_content_inner .email-order-item-thumbnail { width: 98px !important; }
			#body_content_inner .email-order-item-thumbnail img { width: 88px !important; height: 88px !important; object-fit: contain !important; border-radius: 7px !important; background: #f7f0e8 !important; }
			#body_content_inner table.email-order-details tr.order-totals th.td,
			#body_content_inner table.email-order-details tr.order-totals td.td { padding: 10px !important; background: #fffdfa !important; }
			#body_content_inner table.email-order-details tr.order-totals-last th.td,
			#body_content_inner table.email-order-details tr.order-totals-last td.td { padding: 12px 10px !important; border: 1px solid #eadfd3 !important; background: #f7eee5 !important; color: #633e2c !important; font-family: Georgia, serif !important; font-size: 18px !important; }
			#body_content_inner table#addresses { border-collapse: separate !important; border-spacing: 8px 0 !important; }
			#body_content_inner #addresses .cs-address-column { padding: 0 5px !important; vertical-align: top !important; }
			#body_content_inner .cs-shipping-address { color: #66574c !important; font-style: normal !important; line-height: 1.55 !important; }
			#template_footer { padding: 0 !important; border: 0 !important; background: transparent !important; }
			#template_footer > tbody > tr > td { padding: 0 !important; }
			#template_footer table { margin: 0 !important; }
			#template_footer table td { padding: 0 !important; }
			#template_footer #credit { padding: 14px 18px 12px !important; color: #78695d !important; background: #fffdfa !important; font-size: 13px !important; line-height: 1.55 !important; text-align: center !important; }
			#template_footer #credit p { margin: 0 !important; }
			#template_footer img { display: block !important; width: 100% !important; max-width: 860px !important; height: auto !important; margin: 0 !important; }
			@media screen and (max-width: 860px) {
				#wrapper { max-width: 100% !important; }
				#outer_wrapper td[width="860"] { width: 100% !important; max-width: 100% !important; }
			}
			@media screen and (max-width: 600px) {
				#body_content_inner_cell { padding: 12px 14px 20px !important; }
				#header_wrapper { padding: 18px 14px 6px !important; }
				#header_wrapper h1 { font-size: 26px !important; }
				#body_content_inner .email-brand-subtitle { letter-spacing: 2px !important; }
				#body_content_inner table#addresses { border-spacing: 0 10px !important; }
				#body_content_inner #addresses .cs-address-column { display: block !important; width: 100% !important; padding: 0 0 10px !important; }
			}
		';
		return $css;
	},
	20,
	1
);

/* ==================== Catálogo del diagnóstico (endpoint AJAX) ==================== */

/*
 * El test (js/logica.js) necesita precios, fotos y stock reales de
 * WooCommerce, más los atributos cosméticos que se asignaron en la
 * Fase 1 (pa_paso, pa_tipo-de-piel, pa_preocupacion, pa_intensidad,
 * pa_frecuencia) y los metadatos de texto (cs_porque, cs_ficha...).
 *
 * Este endpoint devuelve todo eso en JSON. El frontend lo cachea en
 * localStorage (TTL corto) para no golpear el servidor en cada carga.
 * Solo datos públicos: nada de datos personales ni de clientes.
 */

/** Carga el módulo cliente del catálogo en las páginas del test.
 *  Se imprime desde footer.php (antes de los scripts estáticos) para que
 *  logica.js y resultado-pro.js lo encuentren al calcular la rutina. */
add_action(
	'wp_enqueue_scripts',
	function () {
		/* El script se imprime en footer.php; aquí solo se registra la
		   dependencia lógica para otras páginas que lo necesiten. */
	}
);

/** Nombres de los términos de un atributo del producto (por taxonomía). */
function cs_catalogo_terminos( $producto, $taxonomia ) {
	$nombres = array();
	$attrs   = $producto->get_attributes();
	if ( isset( $attrs[ $taxonomia ] ) && $attrs[ $taxonomia ]->is_taxonomy() ) {
		foreach ( $attrs[ $taxonomia ]->get_terms() as $term ) {
			$nombres[] = $term->name;
		}
	}
	return $nombres;
}

/** Slug de los términos (para comparar con los enums del JS). */
function cs_catalogo_slugs( $producto, $taxonomia ) {
	$slugs = array();
	$attrs = $producto->get_attributes();
	if ( isset( $attrs[ $taxonomia ] ) && $attrs[ $taxonomia ]->is_taxonomy() ) {
		foreach ( $attrs[ $taxonomia ]->get_terms() as $term ) {
			$slugs[] = $term->slug;
		}
	}
	return $slugs;
}

/** Un producto en el formato que consume el test. */
function cs_catalogo_producto( $producto ) {
	$img_id  = $producto->get_image_id();
	$img_url = $img_id ? wp_get_attachment_image_url( $img_id, 'woocommerce_thumbnail' ) : wc_placeholder_img_src( 'woocommerce_thumbnail' );

	$categorias = array();
	foreach ( $producto->get_category_ids() as $cat_id ) {
		$term = get_term( $cat_id, 'product_cat' );
		if ( $term && ! is_wp_error( $term ) ) {
			$categorias[] = $term->name;
		}
	}

	$stock_cantidad = $producto->get_stock_quantity();
	$en_stock       = $producto->is_in_stock();

	$paso          = cs_catalogo_slugs( $producto, 'pa_paso' );
	$tipos         = cs_catalogo_slugs( $producto, 'pa_tipo-de-piel' );
	$preocupaciones = cs_catalogo_slugs( $producto, 'pa_preocupacion' );
	$intensidad    = cs_catalogo_slugs( $producto, 'pa_intensidad' );
	$frecuencia    = cs_catalogo_slugs( $producto, 'pa_frecuencia' );

	return array(
		'id'             => $producto->get_sku() ? $producto->get_sku() : (string) $producto->get_id(),
		'product_id'     => $producto->get_id(),
		'sku'            => $producto->get_sku(),
		'nombre'         => $producto->get_name(),
		'precio'         => (float) $producto->get_price(),
		'precio_regular' => (float) $producto->get_regular_price(),
		'precio_html'    => $producto->get_price_html(),
		'featured'       => (bool) $producto->get_featured(),
		'img'            => $img_url,
		'url'            => get_permalink( $producto->get_id() ),
		'stock'          => array(
			'cantidad' => is_numeric( $stock_cantidad ) ? (int) $stock_cantidad : null,
			'en_stock' => $en_stock,
		),
		'categorias'     => $categorias,
		'paso'           => $paso ? $paso[0] : '',
		'tipos'          => $tipos,
		'preocupaciones' => $preocupaciones,
		'intensidad'     => $intensidad ? $intensidad[0] : '',
		'frecuencia'     => $frecuencia ? $frecuencia[0] : '',
		'desc'           => (string) get_post_meta( $producto->get_id(), 'cs_desc', true ),
		'porque'         => (string) get_post_meta( $producto->get_id(), 'cs_porque', true ),
		'ficha'          => (string) get_post_meta( $producto->get_id(), 'cs_ficha', true ),
		'modo_uso'       => (string) get_post_meta( $producto->get_id(), 'cs_modo_uso', true ),
		'ingredientes'   => (string) get_post_meta( $producto->get_id(), 'cs_ingredientes', true ),
	);
}

/** Respuesta del endpoint: catálogo completo + versión para cache. */
function cs_catalogo_respuesta() {
	if ( ! function_exists( 'wc_get_products' ) ) {
		wp_send_json( array( 'ok' => false, 'productos' => array() ) );
	}

	$ids = wc_get_products(
		array(
			'limit'  => -1,
			'return' => 'ids',
			'status' => array( 'publish' ),
		)
	);

	$productos = array();
	foreach ( $ids as $id ) {
		$producto = wc_get_product( $id );
		if ( ! $producto ) {
			continue;
		}
		$productos[] = cs_catalogo_producto( $producto );
	}

	wp_send_json(
		array(
			'ok'        => true,
			'version'   => (int) filemtime( get_theme_file_path( 'functions.php' ) ),
			'generado'  => time(),
			'total'     => count( $productos ),
			'productos' => $productos,
		)
	);
}

/* AJAX para usuarios logueados y para visitantes anónimos. */
add_action( 'wc_ajax_cs_catalogo', 'cs_catalogo_respuesta' );
add_action( 'wp_ajax_cs_catalogo', 'cs_catalogo_respuesta' );
add_action( 'wp_ajax_nopriv_cs_catalogo', 'cs_catalogo_respuesta' );

/** Cantidad de artículos del carrito, para actualizar el contador del header por AJAX. */
function cs_contador_respuesta() {
	wp_send_json(
		array(
			'ok'    => true,
			'count' => cs_contador_carrito(),
		)
	);
}

add_action( 'wc_ajax_cs_contador', 'cs_contador_respuesta' );
add_action( 'wp_ajax_cs_contador', 'cs_contador_respuesta' );
add_action( 'wp_ajax_nopriv_cs_contador', 'cs_contador_respuesta' );

/* ==================== Ficha: ocultar peso y medidas ==================== */

/*
 * El peso y las dimensiones son datos internos para el cálculo de envío
 * (se fijaron en 0,5 kg / 20×8×8 cm para todo el catálogo). Mostrarlos en
 * "Información adicional" confunde al cliente, que puede pensar que son
 * las medidas del envase. Aquí se quitan de esa tabla.
 */
add_filter(
	'woocommerce_product_get_weight',
	function ( $valor, $producto ) {
		/* Solo afecta a la visualización en la ficha; el cálculo de envío
		   usa el metadato directamente. */
		if ( is_admin() || ! is_product() ) {
			return $valor;
		}
		return '';
	},
	10,
	2
);

add_filter(
	'woocommerce_product_additional_information',
	function ( $html ) {
		if ( ! is_product() ) {
			return $html;
		}
		/* Quita las filas de peso y dimensiones si existieran. */
		$html = preg_replace( '#<tr[^>]*>\s*<th[^>]*>\s*(Peso|Weight|Dimensiones|Dimensions)[^<]*</th>.*?</tr>#is', '', $html );
		return $html;
	},
	10,
	1
);

add_filter(
	'woocommerce_display_product_attributes',
	function ( $atributos, $producto ) {
		if ( ! is_product() ) {
			return $atributos;
		}
		unset( $atributos['weight'] );
		unset( $atributos['dimensions'] );
		return $atributos;
	},
	10,
	2
);

/* Oculta la pestaña "Información adicional" si queda vacía (solo tenía
   peso y dimensiones, que ahora se ocultan al cliente). */
add_filter(
	'woocommerce_product_tabs',
	function ( $tabs ) {
		if ( isset( $tabs['additional_information'] ) ) {
			$producto = wc_get_product( get_the_ID() );
			if ( $producto ) {
				$atributos = $producto->get_attributes();
				$visibles  = 0;
				foreach ( $atributos as $attr ) {
					if ( $attr->get_visible() ) {
						++$visibles;
					}
				}
				/* Sin atributos visibles ni peso/medidas mostrables → ocultar. */
				if ( 0 === $visibles ) {
					unset( $tabs['additional_information'] );
				}
			}
		}
		return $tabs;
	},
	20
);
