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
/**
 * Ruta del registro de correo de prueba.
 *
 * @return string
 */
function convoca_mailcatcher_log_file() {
	return sys_get_temp_dir() . '/hc-mailcatcher/convoca.log';
}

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
		@mkdir( sys_get_temp_dir() . '/hc-mailcatcher', 0777, true );
		if ( ! defined( 'CONVOCA_MAILGUN_KEY' ) ) {
			define( 'CONVOCA_MAILGUN_KEY', 'clave-de-prueba' );
			define( 'CONVOCA_MAILGUN_DOMAIN', 'mg.example.test' );
			define( 'CONVOCA_MAILGUN_FROM', 'hola' );
		}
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
		$this->assertStringContainsString( '[FAIL] Mu-plugins :: Sintaxis de los MU activos (no comprueba que carguen)', $salida );
		$this->assertStringContainsString( 'roto.php', $salida );
	}

	/**
	 * CSP, correo, Mailgun y licencias: presencia y capacidad, sin valores.
	 */
	public function test_los_servicios_del_sitio_se_miden(): void {
		file_put_contents( WPMU_PLUGIN_DIR . '/convoca-csp-report.php', "<?php" );
		file_put_contents( WPMU_PLUGIN_DIR . '/convoca-mailgun.php', "<?php" );
		$GLOBALS['hc_test']['respuesta_post'] = array( 'response' => array( 'code' => 204 ), 'body' => '' );
		add_filter( 'convoca_license_create_api_token', function () { return 'token'; } );
		add_action( 'woocommerce_email_order_details', function () {} );

		ob_start();
		hc_mu();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[PASS] Mu-plugins :: Endpoint CSP responde', $salida );
		$this->assertStringContainsString( '[PASS] Mu-plugins :: Registro de correo fuera del webroot', $salida );
		$this->assertStringContainsString( '[PASS] Mu-plugins :: Constantes de Mailgun completas', $salida );
		$this->assertStringContainsString( '[PASS] Mu-plugins :: Token de licencia configurado (sin verificar)', $salida );
		$this->assertStringContainsString( '[PASS] Mu-plugins :: Bloque de licencia en el correo', $salida );
		$this->assertStringNotContainsString( 'clave-de-prueba', $salida, 'no se imprime la clave' );
	}

	/**
	 * Un mu correcto pasa la sintaxis.
	 */
	public function test_un_mu_correcto_pasa(): void {
		file_put_contents( WPMU_PLUGIN_DIR . '/bien.php', "<?php function convoca_bien() { return 1; }" );
		ob_start();
		hc_mu();
		$salida = (string) ob_get_clean();
		$this->assertStringContainsString( '[PASS] Mu-plugins :: Sintaxis de los MU activos (no comprueba que carguen)', $salida );
	}
}
