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
   logica.js/resultado-pro.js para que el motor pueda sincronizar los datos
   reales de WooCommerce al calcular la rutina. */
if ( in_array( 'logica.js', (array) $p['scripts'], true ) ) {
	$ruta_cat = get_theme_file_path( 'js/catalogo.js' );
	if ( is_readable( $ruta_cat ) ) {
		?>
<script src="<?php echo esc_url( get_theme_file_uri( 'js/catalogo.js' ) ); ?>?ver=<?php echo (int) filemtime( $ruta_cat ); ?>"></script>
		<?php
	}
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
/* En el hosting el CATALOGO de logica.js llega vacío y se llena desde el
   endpoint cs_catalogo. En diagnostico.html la rutina se calcula al terminar
   el quiz, sin esperar esa sincronización: se adelanta aquí, en cuanto
   cargan los scripts, para que al mostrar el resultado ya haya productos. */
$cs_slug_actual = function_exists( 'cs_slug' ) ? cs_slug() : '';
if ( in_array( $cs_slug_actual, array( 'diagnostico', 'diagnostico-v2' ), true ) ) :
	?>
<script>
(function () {
	if (window.CS_DIAG && window.CS_DIAG.sincronizarSiDisponible) {
		window.CS_DIAG.sincronizarSiDisponible().catch(function () {});
	}
})();
</script>
<?php endif; ?>
<?php wp_footer(); ?>
</body>
</html>
