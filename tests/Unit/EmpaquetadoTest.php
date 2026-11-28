<?php
/**
 * El ZIP de release lleva la licencia.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Empaquetado.
 */
final class EmpaquetadoTest extends TestCase {

	/**
	 * `LICENSE` no se borra y el script falla si falta en el ZIP.
	 */
	public function test_el_empaquetado_conserva_la_licencia(): void {
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/scripts/build-release.sh' );

		$this->assertDoesNotMatchRegularExpression( '/^\s*LICENSE\s*\\\\?$/m', $script, 'LICENSE no puede estar en el rm -f' );
		$this->assertStringContainsString( 'el ZIP no contiene LICENSE', $script, 'el empaquetado debe comprobarlo' );
	}
}
