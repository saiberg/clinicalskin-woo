# Reconstruye el entorno local de Clinical Skin desde cero:
# WordPress, WooCommerce, idioma, moneda, páginas de tienda, categorías,
# catálogo, cupón de rutina y métodos de envío de prueba.
#
# Uso:
#   .\scripts\instalar-entorno.ps1 -SoloVerificar   # revisa sin escribir nada
#   .\scripts\instalar-entorno.ps1
#
# Pensado para un volumen Docker vacío. En un sitio ya instalado es inocuo:
# no reinstala WordPress y no duplica productos.

param(
	[string]$SitioEstatico = 'C:\PROYECTOS\clinicalskin',
	[string]$Url = 'http://localhost:8080',
	[string]$AdminEmail = 'dev@clinicalskin.cl',
	[string]$AdminPassword = 'clinicalskin-local',
	[switch]$SoloVerificar
)

$ErrorActionPreference = 'Continue'

$repo    = Split-Path -Parent $PSScriptRoot
$compose = Join-Path $repo 'docker-compose.yml'
$csv     = Join-Path $SitioEstatico 'woocommerce\inventarioparaweb.csv'
$cliente = 'cs-cli'

function Invoke-Compose {
	param([Parameter(ValueFromRemainingArguments = $true)][string[]]$Arg)
	& docker compose -f $compose @Arg
	if ( $LASTEXITCODE -ne 0 ) { throw "Falló: docker compose $($Arg -join ' ')" }
}

function Invoke-Wp {
	param([Parameter(ValueFromRemainingArguments = $true)][string[]]$Arg)
	$salida = & docker exec $cliente wp @Arg 2>&1
	if ( $LASTEXITCODE -ne 0 ) { throw "Falló: wp $($Arg -join ' ') -> $salida" }
	return ($salida -join "`n").Trim()
}

if ( -not (Test-Path $compose) ) { throw "No encuentro docker-compose.yml en $repo" }
if ( -not (Test-Path $csv) ) { throw "No encuentro el catálogo en $csv" }
if ( -not (Get-Command docker -ErrorAction SilentlyContinue) ) { throw 'Docker no está disponible en el PATH.' }

Write-Host 'Reconstrucción del entorno local'
Write-Host "  repo:    $repo"
Write-Host "  compose: $compose"
Write-Host "  catálogo: $csv"
Write-Host "  url:     $Url"
Write-Host '  tareas: levantar contenedores, instalar WordPress/WooCommerce es_CL,'
Write-Host '          páginas de tienda, catálogo, cupón rutina y envíos de prueba.'

if ( $SoloVerificar ) {
	Write-Host 'SoloVerificar: no se modificó nada.'
	return
}

Write-Host '1/9 Levantando contenedores...'
Invoke-Compose up -d

Write-Host '2/9 Abriendo sesión de WP-CLI...'
& docker rm -f $cliente 2>$null | Out-Null
Invoke-Compose run -d --name $cliente cli tail -f /dev/null 2>$null

try {
	Write-Host '3/9 Esperando la base de datos...'
	$listo = $false
	for ( $i = 0; $i -lt 40; $i++ ) {
		& docker exec $cliente wp db check 2>$null | Out-Null
		if ( $LASTEXITCODE -eq 0 ) { $listo = $true; break }
		Start-Sleep -Seconds 2
	}
	if ( -not $listo ) { throw 'La base de datos no respondió a tiempo.' }

	Write-Host '4/9 Instalando WordPress si hace falta...'
	& docker exec $cliente wp core is-installed 2>$null | Out-Null
	if ( $LASTEXITCODE -ne 0 ) {
		Invoke-Wp core install --url=$Url --title='Clinical Skin' --admin_user=admin --admin_password=$AdminPassword --admin_email=$AdminEmail --skip-email
		Write-Host "  creado: admin / $AdminPassword"
	} else {
		Write-Host '  ya estaba instalado.'
	}

	Write-Host '5/9 WooCommerce, idioma y tema...'
	& docker exec $cliente wp plugin is-installed woocommerce 2>$null | Out-Null
	if ( $LASTEXITCODE -ne 0 ) {
		Invoke-Wp plugin install woocommerce --activate
	} else {
		Invoke-Wp plugin activate woocommerce
	}
	Invoke-Wp language core install es_CL --activate
	Invoke-Wp language plugin install woocommerce es_CL
	Invoke-Wp theme activate clinicalskin

	Write-Host '6/9 Moneda, unidades y enlaces permanentes...'
	Invoke-Wp option update woocommerce_currency CLP
	Invoke-Wp option update woocommerce_price_num_decimals 0
	Invoke-Wp option update woocommerce_currency_pos left
	Invoke-Wp option update woocommerce_price_thousand_sep '.'
	Invoke-Wp option update woocommerce_price_decimal_sep ','
	Invoke-Wp option update woocommerce_weight_unit kg
	Invoke-Wp option update woocommerce_dimension_unit cm
	Invoke-Wp option update woocommerce_default_country 'CL:RM'
	Invoke-Wp rewrite structure '/%postname%/' --hard

	Write-Host '7/9 Páginas de tienda con shortcodes...'
	$paginas = @(
		@( 'cart', 'Carrito', '[woocommerce_cart]', 'woocommerce_cart_page_id' ),
		@( 'checkout', 'Finalizar compra', '[woocommerce_checkout]', 'woocommerce_checkout_page_id' ),
		@( 'my-account', 'Mi cuenta', '[woocommerce_my_account]', 'woocommerce_myaccount_page_id' )
	)
	foreach ( $fila in $paginas ) {
		list( $slug, $titulo, $shortcode, $opcion ) = $fila
		$id = (& docker exec $cliente wp post list --post_type=page --name=$slug --field=ID 2>$null) -join ''
		$id = $id.Trim()
		if ( -not $id ) {
			$id = Invoke-Wp post create --post_type=page --post_status=publish --post_title="$titulo" --post_name="$slug" --post_content="$shortcode" --porcelain
		} else {
			Invoke-Wp post update $id --post_content="$shortcode" | Out-Null
		}
		Invoke-Wp option update $opcion $id
	}

	Write-Host '8/9 Importando catálogo y cupón...'
	Invoke-Wp eval-file /tmp/cs/importar-catalogo-real.php
	Invoke-Wp eval-file /tmp/cs/crear-cupon-rutina.php
	Invoke-Wp eval-file /tmp/cs/crear-envios-prueba.php

	Write-Host '9/9 Limpiando caché...'
	Invoke-Wp cache flush 2>$null | Out-Null
	$productos = Invoke-Wp post list --post_type=product --format=count
	$url       = Invoke-Wp option get siteurl

	Write-Host ''
	Write-Host "Listo. Productos: $productos"
	Write-Host "Tienda:  $url/shop/"
	Write-Host "Carrito: $url/cart/"
	Write-Host "Admin:   $url/wp-admin (admin / $AdminPassword)"
}
finally {
	& docker rm -f $cliente 2>$null | Out-Null
}
