<?php
/**
 * Pie de página: el mismo <footer> del archivo estático (footer.js decide si
 * es la versión completa o la barra simple) y los scripts del final del body.
 */
$p = cs_piezas();
?>
<?php echo $p['footer']; ?>
<?php
/* Catálogo en tiempo real (endpoint cs_catalogo): debe cargarse ANTES que
   logica.js/resultado-pro.js para que el motor y el buscador sincronicen los
   datos reales de WooCommerce. Se carga siempre: en las páginas de WooCommerce
   logica.js se agrega más abajo y el buscador del header necesita todos los
   productos publicados, no un catálogo estático. */
$ruta_cat = get_theme_file_path( 'js/catalogo.js' );
if ( is_readable( $ruta_cat ) ) {
	?>
<script src="<?php echo esc_url( get_theme_file_uri( 'js/catalogo.js' ) ); ?>?ver=<?php echo (int) filemtime( $ruta_cat ); ?>"></script>
	<?php
}
/* Consulta de versión por archivo: sin ella el navegador puede servir una
   copia vieja de main.js/footer.js y los cambios no se ven. */
$cs_scripts = (array) $p['scripts'];
/* logica.js define window.CS_DIAG, el catálogo que usa el buscador del
   header: las páginas de WooCommerce no lo traen en su HTML. */
if ( ! in_array( 'logica.js', $cs_scripts, true ) ) {
	array_unshift( $cs_scripts, 'logica.js' );
}
foreach ( $cs_scripts as $js ) :
	$ruta_js  = ABSPATH . 'js/' . $js;
	$ver_js   = @filemtime( $ruta_js );
	$ver_js   = $ver_js ? $ver_js : (int) filemtime( __FILE__ );
	?>
<script src="js/<?php echo esc_attr( $js ); ?>?ver=<?php echo (int) $ver_js; ?>"></script>
<?php endforeach; ?>
<?php
/* El CATALOGO de logica.js se llena únicamente con los productos publicados
   que devuelve el endpoint cs_catalogo. Se sincroniza en todas las páginas
   (el buscador del header depende de eso) y se refrescan las sugerencias si
   el usuario ya había escrito en el buscador. */
?>
<script>
(function () {
	if (!window.CS_DIAG || !window.CS_DIAG.sincronizarSiDisponible) {
		return;
	}
	window.CS_DIAG.sincronizarSiDisponible().then(function () {
		var input = document.querySelector('.search-input');
		if (input && input.value) {
			input.dispatchEvent(new Event('input', { bubbles: true }));
		}
	}).catch(function () {});
})();
</script>
<?php wp_footer(); ?>
</body>
</html>
