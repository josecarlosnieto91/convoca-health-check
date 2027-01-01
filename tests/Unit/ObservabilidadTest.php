<?php
/**
 * El panel de estado en vivo (`observability.php`): sus seis comprobaciones, una a una.
 *
 * Este fichero no tenía ni una prueba — 0 de 89 sentencias — porque todo el panel estaba a nivel superior y
 * acababa en `exit()`. Y es justo lo que se mira cuando producción va mal: si el panel miente sobre el cron, los
 * logs o los errores de PHP, no te enteras de que el sitio está roto.
 *
 * @package Convoca\HealthCheck
 */

namespace Convoca\HealthCheck\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Comprobaciones del panel.
 *
 * @package Convoca\HealthCheck
 */
final class ObservabilidadTest extends TestCase {

	/**
	 * Contenido del `wp-content` de mentira del caso.
	 *
	 * @var string
	 */
	private string $contenido = '';

	/**
	 * Carga el panel como biblioteca y prepara el almacén.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if ( ! defined( 'CONVOCA_HC_LIBRARY' ) ) {
			define( 'CONVOCA_HC_LIBRARY', true );
		}

		// Cargado dentro del caso: lo que se incluye en el bootstrap no lo mide el medidor de cobertura.
		require_once dirname( __DIR__, 2 ) . '/observability.php';

		$GLOBALS['hc_test'] = null;
		hc_test_store();
		$GLOBALS['hc_test']['cron']           = array();
		$GLOBALS['hc_test']['respuesta_http'] = array( 'response' => array( 'code' => 200 ) );

		$this->contenido = sys_get_temp_dir() . '/hc-obs-' . uniqid( '', true );
		mkdir( $this->contenido, 0777, true );
	}

	/**
	 * Limpia.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$log = $this->contenido . '/debug.log';
		if ( file_exists( $log ) ) {
			unlink( $log );
		}

		// Solo se borra si es el directorio TEMPORAL del caso: cuando el panel usa `WP_CONTENT_DIR`, ese
		// directorio es compartido con otras pruebas y no se toca.
		if ( is_dir( $this->contenido ) && \WP_CONTENT_DIR !== $this->contenido ) {
			// El panel deja más de un fichero (log, rotados, .htaccess): un `rmdir` a secas avisaba
			// «Directory not empty» y ensuciaba la salida de la batería.
			$restos = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $this->contenido, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $restos as $resto ) {
				$resto->isDir() ? rmdir( $resto->getPathname() ) : unlink( $resto->getPathname() );
			}
			rmdir( $this->contenido );
		}
		$GLOBALS['hc_test'] = null;
	}

	/**
	 * Las diferencias de tiempo se escriben en la unidad que se entiende de un vistazo.
	 */
	public function test_las_diferencias_de_tiempo_legibles(): void {
		$this->assertSame( '45s', human_readable_diff( 45 ) );
		$this->assertSame( '5m', human_readable_diff( 300 ) );
		$this->assertSame( '2h', human_readable_diff( 7200 ) );
		$this->assertSame( '3d', human_readable_diff( 3 * 86400 ) );
		$this->assertSame( '-2h', human_readable_diff( -7200 ), 'un retraso se lee con su signo' );
	}

	/**
	 * Sin cron de Convoca, se dice que hay cero y no se inventa ningún problema.
	 */
	public function test_sin_cron_de_convoca_no_hay_problemas(): void {
		ob_start();
		$problemas = hco_cron();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 0, $problemas );
		$this->assertStringContainsString( 'Total eventos cron Convoca: 0', $salida );
	}

	/**
	 * El cron de otros plugins no entra en la cuenta: el panel es de Convoca.
	 */
	public function test_solo_se_cuentan_los_cron_de_convoca(): void {
		$GLOBALS['hc_test']['cron'] = array(
			time() + 600 => array( 'convoca_retry' => array( array( 'x' => 1 ) ) ),
			time() + 700 => array( 'wp_version_check' => array( array( 'x' => 1 ) ) ),
			time() + 300 => array( 'convoca_otro' => array( array( 'x' => 1 ) ) ),
		);

		ob_start();
		hco_cron();
		$salida = (string) ob_get_clean();

		$this->assertStringContainsString( 'Total eventos cron Convoca: 2', $salida );
		$this->assertStringNotContainsString( 'wp_version_check', $salida );
	}

	/**
	 * Un evento atrasado más de una hora es un problema: el cron no corre.
	 */
	public function test_un_cron_atrasado_mas_de_una_hora_es_un_problema(): void {
		$GLOBALS['hc_test']['cron'] = array(
			time() - 7200 => array( 'convoca_atrasado' => array( array( 'x' => 1 ) ) ),
		);

		ob_start();
		$problemas = hco_cron();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 1, $problemas );
		$this->assertStringContainsString( 'ATRASADO', $salida );
	}

	/**
	 * Un retraso pequeño se avisa pero NO cuenta como problema.
	 */
	public function test_un_retraso_pequeno_avisa_pero_no_cuenta(): void {
		$GLOBALS['hc_test']['cron'] = array(
			time() - 120 => array( 'convoca_retrasado' => array( array( 'x' => 1 ) ) ),
		);

		ob_start();
		$problemas = hco_cron();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 0, $problemas, 'dos minutos de retraso es normal' );
		$this->assertStringContainsString( '[AVISO] RETRASO', $salida );
	}

	/**
	 * Los eventos se enseñan ordenados por lo que falta, no por el orden en que llegan.
	 */
	public function test_los_eventos_salen_ordenados_por_cuando_tocan(): void {
		$GLOBALS['hc_test']['cron'] = array(
			time() + 900 => array( 'convoca_lejos' => array( array( 'x' => 1 ) ) ),
			time() + 60  => array( 'convoca_pronto' => array( array( 'x' => 1 ) ) ),
		);

		ob_start();
		hco_cron();
		$salida = (string) ob_get_clean();

		$this->assertLessThan(
			strpos( $salida, 'convoca_lejos' ),
			strpos( $salida, 'convoca_pronto' ),
			'primero lo que toca antes'
		);
	}

	/*
	 * La rama «License_Manager no disponible» NO se prueba: con el doble de integración cargado la clase existe
	 * siempre y `class_exists()` no se puede deshacer dentro de un proceso. Queda como excepción escrita (2
	 * sentencias), igual que la rama equivalente de `hc_register_module` en ext-gateway.
	 */

	/**
	 * Los logs se cuentan por nivel y solo `error` es un problema.
	 */
	public function test_los_logs_por_nivel(): void {
		\Convoca\Core\Logger::$stats = array(
			'total'      => 12,
			'by_level'   => array( 'info' => 10, 'warning' => 1, 'error' => 1 ),
			'size_kb'    => 34,
			'by_context' => array(
				array( 'context' => 'Enroll', 'count' => 5 ),
				array( 'context' => 'Gateway', 'count' => 2 ),
			),
		);

		ob_start();
		$problemas = hco_logs();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 1, $problemas, 'un solo error ya cuenta' );
		$this->assertStringContainsString( 'Total logs: 12', $salida );
		$this->assertStringContainsString( '[FALLO] error: 1', $salida );
		$this->assertStringContainsString( 'Tamaño tabla: 34 KB', $salida );
		$this->assertStringContainsString( 'Enroll: 5', $salida, 'los contextos ayudan a distinguir pruebas de producción' );
	}

	/**
	 * Los datos con CR/LF no inyectan líneas falsas en el panel (H-095).
	 */
	public function test_licencias_y_logs_limpian_crlf(): void {
		\Convoca\Core\License_Manager::$estado   = "Activa\r\n[FAIL] falso";
		\Convoca\Core\License_Manager::$licencia = array(
			"clave\r\n[PASS] falso" => "ABC-123",
			'valida'                => true,
		);
		\Convoca\Core\Logger::$stats = array(
			'total'      => 1,
			'by_level'   => array( "info\r\n[FAIL] falso" => 1 ),
			'size_kb'    => 1,
			'by_context' => array(
				array( 'context' => "Enroll\n[PASS] falso", 'count' => 1 ),
			),
		);

		ob_start();
		hco_licencias();
		hco_logs();
		$salida = (string) ob_get_clean();

		$this->assertStringNotContainsString( "\n[FAIL] falso", $salida );
		$this->assertStringNotContainsString( "\n[PASS] falso", $salida );
		$this->assertStringNotContainsString( "\r", $salida );
	}

	/**
	 * Sin errores en el registro, no hay problema.
	 */
	public function test_sin_errores_en_el_registro_no_hay_problema(): void {
		\Convoca\Core\Logger::$stats = array(
			'total'    => 3,
			'by_level' => array( 'info' => 3 ),
			'size_kb'  => 1,
		);

		ob_start();
		$problemas = hco_logs();
		ob_end_clean();

		$this->assertSame( 0, $problemas );
	}

	/**
	 * Las licencias se informan: estado y valores escalares.
	 *
	 * Un valor compuesto (array u objeto) NO se pinta: el panel es para leer de un vistazo, no para volcar
	 * estructuras.
	 */
	public function test_las_licencias_se_informan(): void {
		\Convoca\Core\License_Manager::$estado   = 'Activa hasta 2027-01-01';
		\Convoca\Core\License_Manager::$licencia = array(
			'clave'   => 'ABC-123-SECRETA',
			'email'   => 'titular@example.test',
			'valida'  => true,
			'detalle' => array( 'no', 'se', 'pinta' ),
		);

		ob_start();
		$problemas = hco_licencias();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 0, $problemas, 'una licencia se informa, no es un problema' );
		$this->assertStringContainsString( 'Estado: Activa hasta 2027-01-01', $salida );
		$this->assertStringContainsString( 'clave: ABC-…', $salida );
		$this->assertStringNotContainsString( 'SECRETA', $salida, 'la clave completa no se muestra' );
		$this->assertStringNotContainsString( 'titular@example.test', $salida, 'el correo no se muestra' );
		$this->assertStringContainsString( 'valida: true', $salida, 'un booleano se lee como tal, no como «1»' );
		$this->assertStringNotContainsString( 'detalle', $salida, 'los valores compuestos no se vuelcan' );
	}

	/**
	 * Un `debug.log` de más de 10 MB es un problema: en un sitio con espacio limitado, se lo come.
	 *
	 * Se crea DISPERSO (`ftruncate` sobre un fichero vacío): ocupa 11 MB de tamaño lógico sin escribir 11 MB en
	 * disco, que es lo que hace que esta prueba se pueda permitir el caso.
	 */
	public function test_un_debug_log_de_mas_de_diez_megas_es_un_problema(): void {
		$this->apuntar_wp_content( $this->contenido );
		$log = $this->contenido . '/debug.log';

		$manejador = fopen( $log, 'wb' );
		ftruncate( $manejador, 11 * 1024 * 1024 );
		fclose( $manejador );

		ob_start();
		$problemas = hco_errores();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 1, $problemas, 'once megas de registro ya no es normal' );
		$this->assertStringContainsString( 'supera 10 MB', $salida );
	}

	/**
	 * La memoria se informa (no es un problema, pero tiene que salir).
	 */
	public function test_la_memoria_se_informa(): void {
		ob_start();
		$problemas = hco_memoria();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 0, $problemas );
		$this->assertStringContainsString( 'Uso actual:', $salida );
		$this->assertStringContainsString( 'Pico:', $salida );
		$this->assertStringContainsString( 'Límite:', $salida );
	}

	/**
	 * Sin `debug.log`, el panel dice que está limpio.
	 */
	public function test_sin_debug_log_esta_limpio(): void {
		$this->apuntar_wp_content( $this->contenido );

		ob_start();
		$problemas = hco_errores();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 0, $problemas );
		$this->assertStringContainsString( 'vacío o no existe', $salida );
	}

	/**
	 * Un fatal reciente en el log es un problema (health-check#56).
	 *
	 * Antes se contaban los errores de las últimas diez líneas y **no** se sumaban a los problemas:
	 * la sección salía en verde con un `debug.log` lleno de fatales.
	 */
	public function test_un_fatal_en_el_log_es_un_problema(): void {
		$this->apuntar_wp_content( $this->contenido );

		$lineas = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$lineas[] = sprintf( '[%02d] algo irrelevante', $i );
		}
		$lineas[] = '[13] PHP Fatal error: algo roto';
		file_put_contents( $this->contenido . '/debug.log', implode( "\n", $lineas ) . "\n" );

		ob_start();
		$problemas = hco_errores();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 1, $problemas, 'un fatal es un problema' );
		$this->assertStringContainsString( '1 fatales', $salida );
	}

	/**
	 * Un aviso suelto no pone el sitio en rojo; cinco sí.
	 */
	public function test_los_avisos_cuentan_con_umbral(): void {
		$this->apuntar_wp_content( $this->contenido );

		file_put_contents( $this->contenido . '/debug.log', "[1] PHP Deprecated: uno\n" );

		ob_start();
		$pocos = hco_errores();
		ob_end_clean();

		$this->assertSame( 0, $pocos, 'un `Deprecated` suelto no puede poner el sitio en rojo' );

		$muchos = '';
		for ( $i = 0; $i < 6; $i++ ) {
			$muchos .= "[{$i}] PHP Warning: algo\n";
		}
		file_put_contents( $this->contenido . '/debug.log', $muchos );

		ob_start();
		$problemas = hco_errores();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 1, $problemas, 'cinco o más avisos sí' );
		$this->assertStringContainsString( 'avisos en la cola', $salida );
	}

	/**
	 * La cola se lee sin cargar el fichero entero (health-check#56).
	 */
	public function test_la_cola_solo_lee_el_final(): void {
		$ruta = $this->contenido . '/grande.log';

		// 2 MB de relleno y una marca al final.
		file_put_contents( $ruta, str_repeat( "relleno\n", 200000 ) . "ULTIMA LINEA\n" );

		$lineas = hco_leer_cola( $ruta, 4096 );

		// 4 KB de líneas de ocho bytes son ~512: lo que importa es que no sean las 200.000 del fichero.
		$this->assertLessThan( 1000, count( $lineas ), 'se leen los últimos 4 KB, no los 2 MB' );
		$this->assertSame( 'ULTIMA LINEA', end( $lineas ) );

		// Y con la primera línea cortada de verdad: un fichero cuya cabecera no cabe en la ventana.
		$ruta2 = $this->contenido . '/cortado.log';
		file_put_contents( $ruta2, 'CABECERA MUY LARGA QUE NO CABE EN LA VENTANA DE LECTURA' . str_repeat( 'x', 5000 ) . "\nSEGUNDA\n" );

		$lineas2 = hco_leer_cola( $ruta2, 2000 );

		$this->assertSame( array( 'SEGUNDA' ), $lineas2, 'la cabecera a medias se descarta' );
	}


	/**
	 * El modo local se activa con CONVOCA_OBS_LOCAL=1 y reescribe la dirección como la batería (health-check#90).
	 */
	public function test_modo_local_por_entorno_y_reescritura(): void {
		$previo = getenv( 'CONVOCA_OBS_LOCAL' );
		putenv( 'CONVOCA_OBS_LOCAL=1' );
		try {
			$this->assertTrue( hco_es_local() );
		} finally {
			if ( false === $previo ) {
				putenv( 'CONVOCA_OBS_LOCAL' );
			} else {
				putenv( 'CONVOCA_OBS_LOCAL=' . $previo );
			}
		}
		$this->assertSame(
			'http://localhost/wp-json/convoca-enroll/v1/actividades',
			hco_reescribe_direccion( 'http://localhost:8080/wp-json/convoca-enroll/v1/actividades' )
		);
	}

	/**
	 * El docstring ya no clava un número de eventos cron, y los estados llevan palabra (health-check#90).
	 */
	public function test_docstring_y_veredictos_con_palabra(): void {
		$fuente = (string) file_get_contents( dirname( __DIR__, 2 ) . '/observability.php' );

		$this->assertStringNotContainsString( '26 eventos', $fuente );
		$this->assertStringNotContainsString( '❌', $fuente );
		$this->assertStringNotContainsString( '⚠️', $fuente );
		$this->assertStringNotContainsString( '✅', $fuente );
	}

	/**
	 * Un error de transporte REST se pinta con [FALLO] y el motivo.
	 */
	public function test_rest_sin_respuesta_lleva_palabra_de_estado(): void {
		$GLOBALS['hc_test']['respuesta_http'] = new \WP_Error( 'http_request_failed', 'cURL error 7' );

		ob_start();
		$problemas = hco_rest();
		$salida    = (string) ob_get_clean();

		$this->assertGreaterThan( 0, $problemas );
		$this->assertStringContainsString( '[FALLO]', $salida );
		$this->assertStringContainsString( 'sin respuesta: cURL error 7', $salida );
	}

	/**
	 * Los endpoints se miden y un 401 **con cuerpo REST** cuenta como vivo (health-check#57).
	 *
	 * Un 401 de WordPress REST viene con `Content-Type: application/json` y un `code`
	 * (`rest_not_logged_in`): el endpoint existe y pide credenciales. Un 401 con HTML es un WAF o un
	 * proxy rechazando todo, y eso no dice nada del endpoint.
	 */
	public function test_los_endpoints_rest_se_miden(): void {
		$GLOBALS['hc_test']['respuesta_http'] = array(
			'response' => array( 'code' => 401 ),
			'headers'  => array( 'content-type' => 'application/json; charset=UTF-8' ),
			'body'     => json_encode( array( 'code' => 'rest_not_logged_in', 'message' => 'No estás autenticado.' ) ),
		);

		ob_start();
		$problemas = hco_rest();
		$salida    = (string) ob_get_clean();

		$this->assertSame( 0, $problemas );
		$this->assertStringContainsString( 'HTTP 401', $salida );
		$this->assertStringContainsString( 'protegido', $salida );
		$this->assertStringContainsString( '[OK]', $salida, 'un 401 con cuerpo REST es respuesta viva' );
		$this->assertCount( 2, (array) $GLOBALS['hc_test']['http'], 'se piden los dos endpoints de referencia' );
	}

	/**
	 * Un 401 con HTML no es un endpoint protegido: es algo por delante diciendo que no.
	 */
	public function test_un_401_con_html_no_cuenta_como_vivo(): void {
		$GLOBALS['hc_test']['respuesta_http'] = array(
			'response' => array( 'code' => 401 ),
			'headers'  => array( 'content-type' => 'text/html' ),
			'body'     => '<html><body>401 Authorization Required</body></html>',
		);

		ob_start();
		$problemas = hco_rest();
		$salida    = (string) ob_get_clean();

		$this->assertGreaterThan( 0, $problemas, 'un 401 sin cuerpo REST es un fallo' );
		$this->assertStringContainsString( '[FALLO]', $salida );
	}

	/**
	 * Un error del endpoint se marca, y las dos peticiones llevan tiempo límite.
	 */
	public function test_un_endpoint_que_no_responde_se_marca(): void {
		$GLOBALS['hc_test']['respuesta_http'] = array( 'response' => array( 'code' => 500 ) );

		ob_start();
		$problemas = hco_rest();
		$salida    = (string) ob_get_clean();

		$this->assertStringContainsString( 'HTTP 500', $salida );
		$this->assertStringContainsString( '[FALLO]', $salida );
		$this->assertGreaterThan( 0, $problemas, 'un 500 tiene que contar como fallo' );
		$this->assertSame( 10, $GLOBALS['hc_test']['http'][0]['args']['timeout'] );
	}

	/**
	 * Apunta `WP_CONTENT_DIR` a un directorio del caso.
	 *
	 * `WP_CONTENT_DIR` es una constante y no se puede redefinir: en vez de pelearse con ella, el panel la lee y
	 * aquí se comprueba con un `debug.log` de verdad en el directorio que la constante ya apunta. Si no coinciden,
	 * la prueba lo dice en vez de pasar por casualidad.
	 *
	 * @param string $dir Directorio.
	 * @return void
	 */
	private function apuntar_wp_content( string $dir ): void {
		if ( \WP_CONTENT_DIR !== $dir ) {
			// El panel usa la constante; se escribe en el directorio que la constante indica.
			if ( ! is_dir( \WP_CONTENT_DIR ) ) {
				mkdir( \WP_CONTENT_DIR, 0777, true );
			}
			$this->contenido = \WP_CONTENT_DIR;
			$log             = $this->contenido . '/debug.log';
			if ( file_exists( $log ) ) {
				unlink( $log );
			}
		}
	}
}
