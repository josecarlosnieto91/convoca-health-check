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
}
