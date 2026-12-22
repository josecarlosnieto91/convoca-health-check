<?php
/**
 * Los endpoints REST protegidos fallan siempre, también en modo local (H-088).
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Protección REST de Members, Publisher y Assistant.
 */
final class RestProtegidoTest extends TestCase {

	/**
	 * Carga la herramienta y deja el almacén limpio.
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
		$GLOBALS['hc_local']   = true;
		$GLOBALS['hc_safe']    = true;

		$GLOBALS['hc_test'] = null;
		hc_test_store();
		$GLOBALS['hc_test']['respuesta_http']         = array( 'response' => array( 'code' => 200 ), 'body' => '' );
		$GLOBALS['hc_test']['respuesta_rest']         = 200;
		$GLOBALS['hc_test']['respuesta_post_por_url'] = array(
			'/assistant/search'        => array( 'response' => array( 'code' => 200 ), 'body' => '{"results":[{"id":1}]}' ),
			'/assistant/rebuild-index' => array( 'response' => array( 'code' => 200 ), 'body' => '' ),
		);
		$GLOBALS['hc_test']['post_types']             = array( 'miembro', 'convoca_documento', 'convoca_faq', 'convoca_kb' );
		$GLOBALS['hc_test']['taxonomias']             = array( 'tipo_miembro', 'convoca_faq_cat', 'convoca_kb_cat' );
		$GLOBALS['hc_test']['opciones']               = array();
		$GLOBALS['hc_test']['uploads']                = array( 'basedir' => sys_get_temp_dir() . '/hc-rest-uploads' );
		$GLOBALS['shortcode_tags']                    = array(
			'convoca_mi_area'      => 'cb',
			'convoca_mi_perfil'    => 'cb',
			'convoca_renovar'      => 'cb',
			'convoca_alta_socio'   => 'cb',
			'convoca_voluntariado' => 'cb',
			'convoca_assistant'    => 'cb',
		);
		$GLOBALS['wpdb']                              = new \wpdb();
	}

	/**
	 * Restaura globals.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['shortcode_tags'], $GLOBALS['wpdb'] );
		$GLOBALS['hc_test'] = null;
	}

	/**
	 * Un 200 en los tres endpoints es FAIL en modo local, no WARN.
	 */
	public function test_un_endpoint_abierto_es_fail_en_modo_local(): void {
		ob_start();
		hc_members();
		hc_publisher();
		hc_assistant();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[FAIL] Members :: REST /me protegido', $salida );
		$this->assertStringContainsString( '[FAIL] Publisher :: REST /status protegido', $salida );
		$this->assertStringContainsString( '[FAIL] Assistant :: Rebuild protegido', $salida );
		$avisos_proteccion = array_filter(
			$GLOBALS['hc_results'],
			static fn( $r ) => 'WARN' === $r['status'] && false !== strpos( $r['name'], 'protegido' )
		);
		$this->assertSame( array(), array_values( $avisos_proteccion ), 'un endpoint abierto no se queda en WARN' );
		$this->assertGreaterThanOrEqual( 3, $GLOBALS['hc_fail'] );
		$rutas = array_column( (array) $GLOBALS['hc_test']['rest'], 'route' );
		$this->assertContains( '/convoca-members/v1/me', $rutas );
		$this->assertContains( '/convoca-publisher/v1/status', $rutas );
		$this->assertContains( '/convoca/v1/assistant/rebuild-index', $rutas );
	}

	/**
	 * Un 401/403 en modo local protege y se despacha por dentro.
	 */
	public function test_un_401_en_modo_local_es_pass(): void {
		$GLOBALS['hc_test']['respuesta_rest'] = 401;

		ob_start();
		hc_members();
		hc_publisher();
		hc_assistant();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[PASS] Members :: REST /me protegido', $salida );
		$this->assertStringContainsString( '[PASS] Publisher :: REST /status protegido', $salida );
		$this->assertStringContainsString( '[PASS] Assistant :: Rebuild protegido', $salida );
		$this->assertStringContainsString( 'HTTP 401 (interno)', $salida );
	}

	/**
	 * Una ruta ausente (WP_Error) es FAIL explicado, no un fatal ni un PASS.
	 */
	public function test_una_ruta_ausente_es_fail_explicado(): void {
		$GLOBALS['hc_test']['respuesta_rest'] = new \WP_Error( 'rest_no_route', 'No route was found.' );

		ob_start();
		hc_members();
		hc_publisher();
		hc_assistant();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[FAIL] Members :: REST /me protegido', $salida );
		$this->assertStringContainsString( 'ruta no registrada', $salida );
		$this->assertGreaterThanOrEqual( 3, $GLOBALS['hc_fail'] );
	}

	/**
	 * Fuera de modo local, un fallo de transporte se dice como tal y es FAIL.
	 */
	public function test_un_wp_error_de_transporte_es_fail_explicado(): void {
		$GLOBALS['hc_local']                  = false;
		$GLOBALS['hc_test']['respuesta_http'] = new \WP_Error( 'http_request_failed', 'cURL error 28' );

		ob_start();
		hc_members();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[FAIL] Members :: REST /me protegido', $salida );
		$this->assertStringContainsString( 'sin respuesta: cURL error 28', $salida );
	}
}
