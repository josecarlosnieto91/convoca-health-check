<?php
/**
 * El modo con efectos no puede decidirse por la URL.
 *
 * Auditoría 2026-12 (health-check#41): `hc_safe` se deducía de `home_url()`; un sitio de
 * producción con «demo.» en el host ejecutaba los flujos que crean datos y disparan correos.
 * Aquí se vigila el contrato del propio fichero: seguro por defecto, opt-in explícito y el
 * bloqueo de correo fuera del condicional.
 *
 * @package Convoca\HealthCheck\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * Contrato del modo seguro.
 */
final class ModoSeguroTest extends TestCase {

	/**
	 * Fuente de la batería.
	 *
	 * @return string
	 */
	private function fuente(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/health-check.php' );
	}

	/**
	 * El modo seguro se apaga solo con `--unsafe` o la variable.
	 */
	public function test_seguro_por_defecto_con_opt_in_explicito(): void {
		$fuente = $this->fuente();

		$this->assertStringContainsString( 'CONVOCA_HC_UNSAFE', $fuente );
		$this->assertStringContainsString( "'--unsafe'", $fuente );
		$this->assertStringContainsString( "\$GLOBALS['hc_safe'] = ! (", $fuente );
	}

	/**
	 * La URL ya no decide el modo.
	 */
	public function test_la_url_no_decide_el_modo(): void {
		$fuente = $this->fuente();

		// La heurística que invertía el fallo: producción con «demo.» en el host.
		$this->assertStringNotContainsString(
			"false === stripos((string) home_url(), 'demo.') && 'local' !== wp_get_environment_type()",
			$fuente
		);
		$this->assertStringNotContainsString( "in_array('--safe', \$_SERVER['argv'] ?? [], true)", $fuente );
	}

	/**
	 * El bloqueo de correo no vive dentro del `if` del modo seguro.
	 */
	public function test_el_bloqueo_de_correo_es_incondicional(): void {
		$fuente = $this->fuente();

		$this->assertStringNotContainsString( "if (\$GLOBALS['hc_safe']) {\n    add_filter('pre_wp_mail'", $fuente );
		$pos_bloqueo = strpos( $fuente, "add_filter('pre_wp_mail'" );
		$this->assertNotFalse( $pos_bloqueo, 'el bloqueo de correo tiene que estar' );
	}
}
