<?php
/**
 * La sonda de la clave no deja el secreto en claro.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Sonda del gateway.
 */
final class SondaClaveTest extends TestCase {

	/**
	 * Copia cifrada, directorio privado y limpieza también en INT/TERM.
	 */
	public function test_la_sonda_protege_la_copia_y_limpia_en_todas_las_senales(): void {
		$raiz   = dirname( __DIR__, 2 );
		$sonda  = (string) file_get_contents( $raiz . '/scripts/verificar-clave-gateway-sonda.php' );
		$script = (string) file_get_contents( $raiz . '/scripts/verificar-clave-gateway.sh' );

		$this->assertStringContainsString( 'convoca_sonda_copia', $sonda, 'la copia tiene que cifrarse' );
		$this->assertStringContainsString( 'chmod( $copia, 0600 )', $sonda );
		$this->assertStringContainsString( 'chmod( $dir, 0700 )', $sonda );
		$this->assertStringNotContainsString( 'file_put_contents( $copia, wp_json_encode( $actual ) )', $sonda, 'nunca se escribe el secreto en claro' );
		$this->assertStringContainsString( 'trap limpiar EXIT INT TERM', $script );
	}

	/**
	 * La sonda no rompe la clave por descuido y su copia es autenticada (health-check#45).
	 */
	public function test_la_sonda_exige_permiso_y_cifra_autenticado(): void {
		$raiz   = dirname( __DIR__, 2 );
		$sonda  = (string) file_get_contents( $raiz . '/scripts/verificar-clave-gateway-sonda.php' );
		$script = (string) file_get_contents( $raiz . '/scripts/verificar-clave-gateway.sh' );

		$this->assertStringContainsString( "getenv( 'CONVOCA_HC_SONDA' ) !== '1'", $sonda, 'romper exige permiso explícito' );
		$this->assertStringContainsString( 'aes-256-gcm', $sonda, 'cifrado autenticado, no CTR' );
		$this->assertStringNotContainsString( 'aes-256-ctr', $sonda );
		$this->assertStringContainsString( 'no hay copia guardada', $sonda, 'no se rompe sin copia' );
		$this->assertStringContainsString( 'convoca-sonda-gateway.php restaurar', $script, 'la restauración va en el trap' );
		$this->assertStringContainsString( 'CONVOCA_HC_SONDA=1', $script, 'el orquestador da el permiso explícito' );
	}
}
