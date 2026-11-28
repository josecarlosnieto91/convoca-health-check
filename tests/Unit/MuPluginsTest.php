<?php
/**
 * Los mu-plugins: sintaxis y silencios.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * `hc_mu()`.
 */
final class MuPluginsTest extends TestCase {

	/**
	 * Prepara el directorio.
	 */
	protected function setUp(): void {
		if ( ! defined( 'CONVOCA_HC_LIBRARY' ) ) {
			define( 'CONVOCA_HC_LIBRARY', true );
		}
		require_once dirname( __DIR__, 2 ) . '/health-check.php';
		$GLOBALS['hc_pass'] = 0;
		$GLOBALS['hc_fail'] = 0;
		$GLOBALS['hc_warn'] = 0;
		$GLOBALS['hc_skip'] = 0;
		$GLOBALS['hc_results'] = array();
		$GLOBALS['hc_test'] = null;
		hc_test_store();
		@mkdir( WPMU_PLUGIN_DIR, 0777, true );
		foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $f ) {
			unlink( (string) $f );
		}
	}

	/**
	 * Limpia.
	 */
	protected function tearDown(): void {
		foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*.php' ) as $f ) {
			unlink( (string) $f );
		}
	}

	/**
	 * Sin mu-plugins se dice SKIP, no un PASS vacío.
	 */
	public function test_sin_mu_plugins_es_skip(): void {
		ob_start();
		hc_mu();
		$salida = (string) ob_get_clean();
		$this->assertStringContainsString( '[SKIP] Mu-plugins :: Sin mu-plugins', $salida );
	}

	/**
	 * Un fatal de sintaxis es FAIL con el nombre del fichero.
	 */
	public function test_un_mu_roto_es_fail(): void {
		file_put_contents( WPMU_PLUGIN_DIR . '/roto.php', "<?php function (" );
		ob_start();
		hc_mu();
		$salida = (string) ob_get_clean();
		$this->assertStringContainsString( '[FAIL] Mu-plugins :: Sintaxis de los MU activos', $salida );
		$this->assertStringContainsString( 'roto.php', $salida );
	}

	/**
	 * Un mu correcto pasa la sintaxis.
	 */
	public function test_un_mu_correcto_pasa(): void {
		file_put_contents( WPMU_PLUGIN_DIR . '/bien.php', "<?php function convoca_bien() { return 1; }" );
		ob_start();
		hc_mu();
		$salida = (string) ob_get_clean();
		$this->assertStringContainsString( '[PASS] Mu-plugins :: Sintaxis de los MU activos', $salida );
	}
}
