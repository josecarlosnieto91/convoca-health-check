<?php
/**
 * Sonda del verificador de la clave del gateway (`verificar-clave-gateway.sh`).
 *
 * Guarda los ajustes, los rompe con una clave que tiene la FORMA correcta («enc:») y el contenido
 * indescifrable —el caso que el check viejo daba por bueno— y los repone exactos.
 *
 * Uso: wp eval-file verificar-clave-gateway-sonda.php guardar|romper|restaurar|comprobar
 */

$dir = sys_get_temp_dir() . '/convoca-sonda-' . substr( md5( (string) wp_salt( 'auth' ) ), 0, 10 );
if ( ! is_dir( $dir ) ) {
	mkdir( $dir, 0700, true );
}
@chmod( $dir, 0700 );
$copia  = $dir . '/ajustes.enc';
$actual = get_option( 'convoca_gateway_settings' );

/**
 * Cifra o descifra la copia con la sal del sitio: el secreto nunca queda en claro.
 *
 * @param string $texto Texto.
 * @param bool   $cifrar Dirección.
 * @return string|false
 */
function convoca_sonda_copia( $texto, $cifrar ) {
	$clave = hash( 'sha256', (string) wp_salt( 'auth' ), true );
	if ( $cifrar ) {
		$iv  = random_bytes( 16 );
		$out = openssl_encrypt( $texto, 'aes-256-ctr', $clave, OPENSSL_RAW_DATA, $iv );
		return false === $out ? false : base64_encode( $iv . $out );
	}
	$bin = base64_decode( $texto, true );
	if ( false === $bin || strlen( $bin ) < 17 ) {
		return false;
	}
	return openssl_decrypt( substr( $bin, 16 ), 'aes-256-ctr', $clave, OPENSSL_RAW_DATA, substr( $bin, 0, 16 ) );
}

switch ( $args[0] ?? 'comprobar' ) {
	case 'guardar':
		$cifrado = convoca_sonda_copia( (string) wp_json_encode( $actual ), true );
		if ( false === $cifrado || false === file_put_contents( $copia, $cifrado ) ) {
			fwrite( STDERR, "no se pudo guardar la copia cifrada\n" );
			exit( 1 );
		}
		@chmod( $copia, 0600 );
		printf( "ajustes guardados (%d claves, clave de %d caracteres)\n", count( (array) $actual ), strlen( (string) ( $actual['secret_key'] ?? '' ) ) );
		break;

	case 'romper':
		$roto               = $actual;
		$roto['secret_key'] = 'enc:' . base64_encode( str_repeat( "\x00", 32 ) );
		update_option( 'convoca_gateway_settings', $roto );
		printf( "clave rota: ahora mide %d caracteres\n", strlen( (string) get_option( 'convoca_gateway_settings' )['secret_key'] ) );
		break;

	case 'restaurar':
		$plano = convoca_sonda_copia( (string) file_get_contents( $copia ), false );
		$datos = false === $plano ? null : json_decode( $plano, true );
		if ( ! is_array( $datos ) ) {
			fwrite( STDERR, "copia cifrada ilegible: no se toca la configuracion\n" );
			exit( 1 );
		}
		update_option( 'convoca_gateway_settings', $datos );
		printf( "ajustes repuestos: la clave mide %d caracteres\n", strlen( (string) get_option( 'convoca_gateway_settings' )['secret_key'] ) );
		break;

	case 'comprobar':
		$plano = convoca_sonda_copia( (string) file_get_contents( $copia ), false );
		printf( "idénticos a la copia: %s\n", $actual == json_decode( (string) $plano, true ) ? 'SÍ' : 'NO' );
		break;
}
