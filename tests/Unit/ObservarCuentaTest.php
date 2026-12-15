<?php
/**
 * El check de «cuenta en observar» de hc_publisher(): con un Publisher/Retry de mentira
 * (clases definidas dentro del proceso hijo) comprueba el camino verde y el rojo y que limpia.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ObservarCuentaTest extends TestCase {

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
		$GLOBALS['hc_safe']    = false;
		$GLOBALS['hc_local']   = false;
		$GLOBALS['hc_test']    = null;
		hc_test_store();
		$GLOBALS['hc_test']['cron']            = array();
		$GLOBALS['hc_test']['programados']     = array();
		$GLOBALS['hc_test']['desprogramados']  = array();
		$GLOBALS['hc_test']['posts']           = array();
		$GLOBALS['hc_test']['opciones']        = array(
			'active_plugins'                 => array(),
			'convoca_publisher_account_policy' => array( '*' => 'manual' ),
			'convoca_publisher_publish_log'  => array(
				array( 'post_id' => 1001, 'channel' => 'hc-doble', 'observed' => true, 'success' => false ),
			),
		);
		$GLOBALS['hc_test']['respuesta_http']  = array( 'response' => array( 'code' => 401 ), 'body' => '' );
		$GLOBALS['hc_test']['get_var']         = null;
		$GLOBALS['shortcode_tags']             = array();
		$GLOBALS['wpdb']                       = new class() {
			public string $prefix = 'wp_';
			public array $deletes = array();
			public array $queries = array();
			public function esc_like( $texto ) {
				return addcslashes( (string) $texto, '_%\\' );
			}
			public function prepare( $sql, ...$args ) {
				$this->queries[] = $sql;
				return $sql;
			}
			public function get_var( $sql = '' ) {
				$this->queries[] = $sql;
				return str_contains( (string) $sql, 'COUNT(*)' ) ? (string) ( $GLOBALS['hc_test']['filas_obs'] ?? '1' ) : 'wp_convoca_publisher_retry_queue';
			}
			public function delete( $tabla, $where ) {
				$this->deletes[] = array( $tabla, $where );
				return 1;
			}
		};
	}

	private function definir_dobles(): void {
		if ( class_exists( '\\ConvocaPublisher\\Publisher' ) ) {
			return;
		}
		// eval() solo para declarar las clases dobles dentro del proceso hijo
		// (@RunInSeparateProcess): el codigo es una cadena literal de este test, sin entrada externa.
		$codigo = <<<'PHP'
namespace ConvocaPublisher\Channels {
	interface ChannelInterface {
		public function get_id(): string;
		public function get_name(): string;
		public function is_available(): bool;
		public function publish( int $post_id, string $message, string $url, string $image_url = '' ): array;
		public function get_settings_fields(): array;
		public function validate_settings( array $settings ): array;
		public function verify_connection(): array;
	}
}
namespace ConvocaPublisher {
	class Retry {
		public const STATUS_OBSERVED = 'observado';
	}
	class Publisher {
		private array $channels;
		public function __construct( array $channels ) {
			$this->channels = $channels;
			$GLOBALS['hc_test']['publisher_channels'] = array_keys( $channels );
		}
		public function publish_post( int $post_id ): array {
			$GLOBALS['hc_test']['publish_post_ids'][] = $post_id;
			if ( ! empty( $GLOBALS['hc_test']['simular_llamada'] ) ) {
				foreach ( $this->channels as $canal ) {
					$canal->publish( $post_id, 'texto', 'https://example.test' );
				}
			}
			return array();
		}
	}
}
PHP;
		eval( $codigo );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cuenta_en_observar_verde_y_limpia(): void {
		$this->definir_dobles();

		ob_start();
		hc_publisher();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[PASS] Publisher :: Cuenta en observar no llama al canal (llamadas=0)', $salida );
		$this->assertStringContainsString( '[PASS] Publisher :: Cuenta en observar deja fila observado (filas=1)', $salida );
		$this->assertStringContainsString( '[PASS] Publisher :: Cuenta en observar en el historial (filas=1)', $salida );

		$this->assertSame( array( 1001 ), $GLOBALS['hc_test']['publish_post_ids'] ?? array() );
		$this->assertSame( array( '*' => 'manual' ), $GLOBALS['hc_test']['opciones']['convoca_publisher_account_policy'] );
		$this->assertSame( array(), $GLOBALS['hc_test']['opciones']['convoca_publisher_publish_log'], 'la traza del check se retira' );
		$this->assertNotEmpty( $GLOBALS['hc_test']['borrados'] );
		$this->assertSame( 1001, $GLOBALS['hc_test']['borrados'][0]['id'] );
		$this->assertSame( 1, count( $GLOBALS['wpdb']->deletes ), 'se borra la fila observado de la cola' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_en_modo_safe_avisa_y_no_crea_datos(): void {
		$this->definir_dobles();
		$GLOBALS['hc_safe'] = true;

		ob_start();
		hc_publisher();
		$salida = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'Cuenta en observar deja fila observado', $salida );
		$this->assertStringContainsString( '[WARN] Publisher :: Flujos con datos de prueba', $salida );
		$this->assertSame( array(), $GLOBALS['hc_test']['borrados'] ?? array(), 'en modo safe no se crea ni borra nada' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_sin_politica_previa_se_borra_la_opcion(): void {
		$this->definir_dobles();
		unset( $GLOBALS['hc_test']['opciones']['convoca_publisher_account_policy'] );

		ob_start();
		hc_publisher();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[PASS] Publisher :: Cuenta en observar deja fila observado (filas=1)', $salida );
		$this->assertArrayNotHasKey( 'convoca_publisher_account_policy', $GLOBALS['hc_test']['opciones'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_si_llama_al_canal_es_fallo(): void {
		$this->definir_dobles();
		$GLOBALS['hc_test']['simular_llamada'] = true;

		ob_start();
		hc_publisher();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[FAIL] Publisher :: Cuenta en observar no llama al canal (llamadas=1)', $salida );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_sin_fila_ni_historial_es_fallo(): void {
		$this->definir_dobles();
		$GLOBALS['hc_test']['filas_obs'] = '0';
		$GLOBALS['hc_test']['opciones']['convoca_publisher_publish_log'] = array();

		ob_start();
		hc_publisher();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( '[FAIL] Publisher :: Cuenta en observar deja fila observado (filas=0)', $salida );
		$this->assertStringContainsString( '[FAIL] Publisher :: Cuenta en observar en el historial (filas=0)', $salida );
		$this->assertSame( array( '*' => 'manual' ), $GLOBALS['hc_test']['opciones']['convoca_publisher_account_policy'] );
	}
}
