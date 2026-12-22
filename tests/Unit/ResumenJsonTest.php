<?php
/**
 * Resumen JSON serializado desde PHP (H-094).
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * `hc_resultados_json()`.
 */
final class ResumenJsonTest extends TestCase {

	/**
	 * Carga la herramienta como biblioteca.
	 */
	protected function setUp(): void {
		if ( ! defined( 'CONVOCA_HC_LIBRARY' ) ) {
			define( 'CONVOCA_HC_LIBRARY', true );
		}

		require_once dirname( __DIR__, 2 ) . '/health-check.php';

		$GLOBALS['hc_pass']    = 0;
		$GLOBALS['hc_fail']    = 0;
		$GLOBALS['hc_warn']    = 0;
		$GLOBALS['hc_skip']    = 0;
		$GLOBALS['hc_results'] = array();
		$GLOBALS['hc_local']   = false;
		$GLOBALS['hc_safe']    = false;
	}

	/**
	 * El resumen contiene los resultados exactos, con nombres y detalles sin perder paréntesis.
	 */
	public function test_el_resumen_json_es_exacto(): void {
		ob_start();
		hc_out( 'Members', 'Estados definidos (6)', true, 'detalle (con paréntesis)' );
		hc_warn( 'Gate', 'Aviso (x)', 'd' );
		ob_end_clean();

		$j = json_decode( hc_resultados_json(), true );

		$this->assertIsArray( $j );
		$this->assertSame( 'Estados definidos (6)', $j['checks'][0]['name'] );
		$this->assertSame( 'detalle (con paréntesis)', $j['checks'][0]['detail'] );
		$this->assertSame( 'PASS', $j['checks'][0]['status'] );
		$this->assertSame( 1, $j['counts']['PASS'] );
		$this->assertSame( 1, $j['counts']['WARN'] );
		$this->assertSame( 0, $j['counts']['FAIL'] );
	}
}
