<?php
/**
 * El detalle HTTP de los checks distingue «no hubo respuesta» de «HTTP 200» (health-check#87).
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * `hc_detalle_http()` y las líneas que la usan.
 */
final class DetalleHttpTest extends TestCase {

	/**
	 * Carga la batería como biblioteca.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if ( ! defined( 'CONVOCA_HC_LIBRARY' ) ) {
			define( 'CONVOCA_HC_LIBRARY', true );
		}
		require_once dirname( __DIR__, 2 ) . '/health-check.php';
	}

	/**
	 * Un WP_Error dice el error de transporte en vez de «(HTTP )».
	 */
	public function test_un_error_de_transporte_se_dice(): void {
		$error = new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );

		$this->assertSame( 'sin respuesta: cURL error 7: Failed to connect', hc_detalle_http( $error ) );
	}

	/**
	 * Una respuesta normal devuelve el código.
	 */
	public function test_una_respuesta_devuelve_el_codigo(): void {
		$this->assertSame( 'HTTP 200', hc_detalle_http( array( 'response' => array( 'code' => 200 ) ) ) );
	}

	/**
	 * Ningún check vuelve a construir el detalle concatenando el código sin mirar WP_Error.
	 */
	public function test_ningun_check_concatena_el_codigo_sin_mirar_wp_error(): void {
		$php = (string) file_get_contents( dirname( __DIR__, 2 ) . '/health-check.php' );

		$this->assertSame(
			0,
			preg_match_all( "/'HTTP ' \\. wp_remote_retrieve_response_code/", $php ),
			'las seis líneas deben usar hc_detalle_http()'
		);
	}

	/**
	 * La URL que se enseña es la original, no la reescrita de `--local` (health-check#91).
	 */
	public function test_url_mostrada_restaura_la_direccion_original(): void {
		$original            = $GLOBALS['hc_url_original'] ?? null;
		$home                = $GLOBALS['hc_test']['home'] ?? null;
		$GLOBALS['hc_url_original'] = 'http://localhost:8080';
		$GLOBALS['hc_test']['home'] = 'http://localhost';
		try {
			$this->assertSame(
				'http://localhost:8080/pago-correcto/',
				hc_url_mostrada( 'http://localhost/pago-correcto/' )
			);
			$this->assertSame( 'http://localhost:8080', hc_url_mostrada( 'http://localhost' ) );
			$this->assertSame( 'https://otro.example/x', hc_url_mostrada( 'https://otro.example/x' ) );
		} finally {
			$GLOBALS['hc_url_original'] = $original;
			$GLOBALS['hc_test']['home'] = $home;
		}
	}
}
