<?php
/**
 * Genera un CSV de importación de WooCommerce (Productos > Importar) con los 8
 * productos nuevos (ISDIN + Uriage), para crear el catálogo en producción sin
 * necesidad de WP-CLI.
 *
 * Replica exactamente los encabezados en español del export de WooCommerce
 * (datos/catalogo.csv), de modo que el importador de wp-admin los reconozca sin
 * re-mapear columnas. Las imágenes se escriben como URL pública: el importador
 * las descarga a la biblioteca de medios.
 *
 * Uso (desde la raíz del repo, con Docker levantado):
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/generar-csv-importacion.php
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/generar-csv-importacion.php base=https://www.clinicalskin.cl/img/productos
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/generar-csv-importacion.php salida=/tmp/cs-datos/productos-nuevos/prueba.csv
 *
 * Con modo=gtin genera otro CSV (SKU + GTIN) para actualizar los códigos de
 * barras de los productos ya existentes: en wp-admin se importa marcando
 * "Actualizar los productos existentes".
 *   docker compose run --rm -T cli wp eval-file /tmp/cs/generar-csv-importacion.php modo=gtin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$cs_args = isset( $args ) && is_array( $args ) ? array_map( 'strval', $args ) : array();
$cs_opts = array();
foreach ( $cs_args as $cs_arg ) {
	if ( false !== strpos( $cs_arg, '=' ) ) {
		list( $cs_k, $cs_v ) = explode( '=', $cs_arg, 2 );
		$cs_opts[ $cs_k ] = $cs_v;
	}
}

$cs_base   = isset( $cs_opts['base'] ) ? rtrim( $cs_opts['base'], '/' ) : 'https://www.clinicalskin.cl/img/productos';
$cs_salida = isset( $cs_opts['salida'] ) ? $cs_opts['salida'] : '/tmp/cs-datos/productos-nuevos/importar-woocommerce.csv';
$cs_origen = '/tmp/cs-datos/productos-nuevos/productos-nuevos.php';

/* ==================== Modo GTIN: actualizar códigos de productos ya existentes ==================== */

if ( isset( $cs_opts['modo'] ) && 'gtin' === $cs_opts['modo'] ) {
	$cs_csv_gtin    = isset( $cs_opts['gtin'] ) ? $cs_opts['gtin'] : '/tmp/cs-datos/mercadolibre-gtin.csv';
	$cs_salida_gtin = isset( $cs_opts['salida'] ) ? $cs_opts['salida'] : '/tmp/cs-datos/importar-gtin-produccion.csv';

	if ( ! is_readable( $cs_csv_gtin ) ) {
		echo "ERROR: no se encuentra {$cs_csv_gtin}\n";
		return;
	}

	$cs_fuente = fopen( $cs_csv_gtin, 'r' );
	$cs_cab    = fgetcsv( $cs_fuente, 0, ',', '"', '' );
	$cs_cab[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $cs_cab[0] );
	$cs_col_sku   = array_search( 'SKU', $cs_cab, true );
	$cs_col_gtin  = array_search( 'GTIN', $cs_cab, true );
	if ( false === $cs_col_sku || false === $cs_col_gtin ) {
		echo "ERROR: el CSV debe tener las columnas SKU y GTIN\n";
		fclose( $cs_fuente );
		return;
	}

	$cs_destino = fopen( $cs_salida_gtin, 'w' );
	fputcsv( $cs_destino, array( 'SKU', 'Meta: _global_unique_id' ), ',', '"', '' );
	$cs_total = 0;
	while ( false !== ( $cs_fila = fgetcsv( $cs_fuente, 0, ',', '"', '' ) ) ) {
		if ( ! is_array( $cs_fila ) || '' === trim( (string) ( $cs_fila[ $cs_col_sku ] ?? '' ) ) ) {
			continue;
		}
		$cs_sku  = trim( (string) $cs_fila[ $cs_col_sku ] );
		$cs_gtin = preg_replace( '/\s+/', '', (string) ( $cs_fila[ $cs_col_gtin ] ?? '' ) );
		if ( ! $cs_gtin ) {
			continue;
		}
		fputcsv( $cs_destino, array( $cs_sku, $cs_gtin ), ',', '"', '' );
		$cs_total++;
	}
	fclose( $cs_fuente );
	fclose( $cs_destino );

	echo "CSV generado: {$cs_salida_gtin}\n";
	echo "Productos: {$cs_total}\n";
	return;
}

if ( ! is_readable( $cs_origen ) ) {
	echo "ERROR: no se encuentra {$cs_origen}\n";
	return;
}

$cs_productos = require $cs_origen;

/* ==================== Encabezados (export de WooCommerce) ==================== */

$cs_encabezados = array(
	'ID',
	'Tipo',
	'SKU',
	'GTIN, UPC, EAN o ISBN',
	'Nombre',
	'Publicado',
	'¿Está destacado?',
	'Visibilidad en el catálogo',
	'Descripción corta',
	'Descripción',
	'Día en que empieza el precio rebajado',
	'Día en que termina el precio rebajado',
	'Estado del impuesto',
	'Clase de impuesto',
	'¿Existencias?',
	'Inventario',
	'Cantidad de bajo inventario',
	'¿Permitir reservas de productos agotados?',
	'¿Vendido individualmente?',
	'Peso (kg)',
	'Longitud (cm)',
	'Anchura (cm)',
	'Altura (cm)',
	'¿Permitir valoraciones de clientes?',
	'Nota de compra',
	'Precio rebajado',
	'Precio normal',
	'Categorías',
	'Etiquetas',
	'Clase de envío',
	'Imágenes',
	'Límite de descargas',
	'Días de caducidad de la descarga',
	'Superior',
	'Productos agrupados',
	'Ventas dirigidas',
	'Ventas cruzadas',
	'URL externa',
	'Texto del botón',
	'Posición',
	'Marcas',
);

for ( $i = 1; $i <= 5; $i++ ) {
	$cs_encabezados[] = "Nombre del atributo {$i}";
	$cs_encabezados[] = "Valor(es) del atributo {$i}";
	$cs_encabezados[] = "Atributo visible {$i}";
	$cs_encabezados[] = "Atributo global {$i}";
}

foreach ( array( 'cs_desc', 'cs_porque', 'cs_ficha', 'cs_modo_uso', 'cs_ingredientes' ) as $cs_meta ) {
	$cs_encabezados[] = "Meta: {$cs_meta}";
}

/*
 * El importador de WooCommerce no mapea la columna "GTIN, UPC, EAN o ISBN" al
 * campo global_unique_id (sus mapeos por defecto no la incluyen), así que el
 * GTIN se escribe además como meta, que es donde WooCommerce lo lee igualmente.
 */
$cs_encabezados[] = 'Meta: _global_unique_id';

/* ==================== Utilidades ==================== */

/** Etiqueta de atributo global (el export usa la etiqueta, no el slug). */
function cs_csv_etiqueta_atributo( $taxonomia ) {
	$slug    = str_replace( 'pa_', '', $taxonomia );
	$all     = wc_get_attribute_taxonomies();
	foreach ( $all as $attr ) {
		if ( $attr->attribute_name === $slug ) {
			return $attr->attribute_label;
		}
	}
	return $slug;
}

/** Nombre legible de un término a partir de su slug (avisa si no existe). */
function cs_csv_nombre_termino( $taxonomia, $slug ) {
	$term = get_term_by( 'slug', $slug, $taxonomia );
	if ( ! $term || is_wp_error( $term ) ) {
		echo "  AVISO: no existe '{$slug}' en {$taxonomia} (se usará el slug)\n";
		return $slug;
	}
	return $term->name;
}

/** Escapa comas internas de un valor multivalor con "\," (como el export). */
function cs_csv_escapar_valor( $valor ) {
	return str_replace( ',', '\\,', $valor );
}

/** Valor multivalor listo para el CSV. */
function cs_csv_valores( $taxonomia, $slugs ) {
	$nombres = array();
	foreach ( (array) $slugs as $slug ) {
		$nombres[] = cs_csv_escapar_valor( cs_csv_nombre_termino( $taxonomia, $slug ) );
	}
	return implode( ', ', $nombres );
}

/* ==================== Generación ==================== */

$cs_filas = array();
foreach ( $cs_productos as $datos ) {
	$atributos = array(
		array( 'pa_paso', array( $datos['paso'] ) ),
		array( 'pa_tipo-de-piel', $datos['tipos'] ),
		array( 'pa_preocupacion', $datos['preocupaciones'] ),
		array( 'pa_intensidad', array( $datos['intensidad'] ) ),
		array( 'pa_frecuencia', array( sanitize_title( $datos['frecuencia'] ) ) ),
	);

	$fila = array(
		'',                            // ID (vacío = crear)
		'simple',                      // Tipo
		$datos['sku'],                 // SKU
		$datos['gtin'],                // GTIN, UPC, EAN o ISBN
		$datos['nombre'],              // Nombre
		'1',                           // Publicado
		'0',                           // ¿Está destacado?
		'visible',                     // Visibilidad en el catálogo
		$datos['desc_corta'],          // Descripción corta
		$datos['descripcion'],         // Descripción
		'',                            // Día en que empieza el precio rebajado
		'',                            // Día en que termina el precio rebajado
		'taxable',                     // Estado del impuesto
		'',                            // Clase de impuesto
		'1',                           // ¿Existencias?
		(string) $datos['stock'],      // Inventario
		'',                            // Cantidad de bajo inventario
		'0',                           // ¿Permitir reservas de productos agotados?
		'0',                           // ¿Vendido individualmente?
		'0.5',                         // Peso (kg)
		'20',                          // Longitud (cm)
		'8',                           // Anchura (cm)
		'8',                           // Altura (cm)
		'1',                           // ¿Permitir valoraciones de clientes?
		'',                            // Nota de compra
		'',                            // Precio rebajado
		(string) $datos['precio'],     // Precio normal
		$datos['tipo'] . ', ' . $datos['marca'], // Categorías
		'',                            // Etiquetas
		'',                            // Clase de envío
		$cs_base . '/' . $datos['sku'] . '.jpg', // Imágenes
		'',                            // Límite de descargas
		'',                            // Días de caducidad de la descarga
		'0',                           // Superior
		'',                            // Productos agrupados
		'',                            // Ventas dirigidas
		'',                            // Ventas cruzadas
		'',                            // URL externa
		'',                            // Texto del botón
		'',                            // Posición
		'',                            // Marcas
	);

	foreach ( $atributos as $attr ) {
		$fila[] = cs_csv_etiqueta_atributo( $attr[0] );
		$fila[] = cs_csv_valores( $attr[0], $attr[1] );
		$fila[] = '0'; // Atributo visible (no mostrar en la ficha extra)
		$fila[] = '1'; // Atributo global
	}

	foreach ( array( 'cs_desc', 'cs_porque', 'cs_ficha', 'cs_modo_uso', 'cs_ingredientes' ) as $cs_meta ) {
		$fila[] = $datos[ $cs_meta ];
	}

	$fila[] = $datos['gtin']; // Meta: _global_unique_id

	if ( count( $fila ) !== count( $cs_encabezados ) ) {
		echo "ERROR: la fila de {$datos['sku']} tiene " . count( $fila ) . ' columnas y se esperaban ' . count( $cs_encabezados ) . "\n";
		return;
	}

	$cs_filas[] = $fila;
}

$cs_dir = dirname( $cs_salida );
if ( ! is_dir( $cs_dir ) ) {
	wp_mkdir_p( $cs_dir );
}

$cs_handle = fopen( $cs_salida, 'w' );
if ( ! $cs_handle ) {
	echo "ERROR: no se puede escribir {$cs_salida}\n";
	return;
}

fputcsv( $cs_handle, $cs_encabezados, ',', '"', '' );
foreach ( $cs_filas as $fila ) {
	fputcsv( $cs_handle, $fila, ',', '"', '' );
}
fclose( $cs_handle );

echo "CSV generado: {$cs_salida}\n";
echo 'Productos: ' . count( $cs_filas ) . ' | Columnas: ' . count( $cs_encabezados ) . "\n";
echo "Imágenes: {$cs_base}/<SKU>.jpg\n";
