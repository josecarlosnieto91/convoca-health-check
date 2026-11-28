<?php
/**
 * El README y la batería no pueden divergir.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Recuento de puntos de comprobación.
 */
final class ReadmeChecksTest extends TestCase {

	/**
	 * La tabla del README suma exactamente las llamadas del código.
	 */
	public function test_la_tabla_coincide_con_el_codigo(): void {
		$raiz = dirname( __DIR__, 2 );
		$php  = (string) file_get_contents( $raiz . '/health-check.php' );
		$read = (string) file_get_contents( $raiz . '/README.md' );

		preg_match_all( "/hc_(?:out|cfg|warn|skip)\\(\\s*'([^']+)'/", $php, $m );
		$codigo = array_count_values( $m[1] );
		ksort( $codigo );

		preg_match_all( '/^\\| ([^|]+?) \\| (\\d+) \\|/m', $read, $filas, PREG_SET_ORDER );
		$tabla = array();
		foreach ( $filas as $f ) {
			$tabla[ trim( $f[1] ) ] = (int) $f[2];
		}
		ksort( $tabla );

		$this->assertSame( $codigo, $tabla, 'cada componente y su recuento tienen que coincidir' );
		$this->assertStringContainsString( '**Total: ' . array_sum( $codigo ) . ' puntos de comprobación**', $read );
		$this->assertStringNotContainsString( 'Coverage: 100%', $read, 'no se declara una cobertura que no se mide' );
	}
}
