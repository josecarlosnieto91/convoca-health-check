<?php
/**
 * El wrapper: formatos, argumentos y código de salida.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * `bin/convoca-health`.
 */
final class WrapperTest extends TestCase {

	/**
	 * Directorio temporal.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Prepara un `wp` falso que imprime una batería mínima y sale 1.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/hc-wrapper-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir, 0700, true );
		$wp = $this->dir . '/wp';
		$guion = "#!/usr/bin/env bash\n"
			. "printf '%s\\n' \"SAFE=\${CONVOCA_HC_SAFE:-0} UNSAFE=\${CONVOCA_HC_UNSAFE:-0}\" > \"" . $this->dir . "/entorno\"\n"
			. "printf '%s\\n' \"LOCAL=\${CONVOCA_HC_LOCAL:-0} INSECURE=\${CONVOCA_HC_INSECURE:-0} JSON=\${CONVOCA_HC_JSON_RESUMEN:-0}\" > \"" . $this->dir . "/entorno_extra\"\n"
			. "printf '%s\\n' '== Convoca Health Check =='\n"
			. "printf '%s\\n' '  [PASS] Núcleo :: Constantes (ok)'\n"
			. "printf '%s\\n' '  [FAIL] Pagos :: Clave (rota)'\n"
			. "exit 1\n";
		file_put_contents( $wp, $guion );
		chmod( $wp, 0755 );
	}

	/**
	 * Limpia.
	 */
	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			unlink( (string) $f );
		}
		rmdir( $this->dir );
	}

	/**
	 * Ejecuta el wrapper.
	 *
	 * @param string $args Argumentos.
	 * @return array{salida:string,codigo:int}
	 */
	private function ejecutar( string $args ): array {
		$cmd = 'PATH=' . escapeshellarg( $this->dir ) . ':$PATH bash ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/convoca-health' ) . ' ' . $args . ' 2>&1';
		exec( $cmd, $lineas, $codigo );
		return array( 'salida' => implode( "\n", $lineas ), 'codigo' => (int) $codigo );
	}

	/**
	 * Texto por defecto y código de la batería.
	 */
	public function test_texto_y_codigo(): void {
		$r = $this->ejecutar( '--local' );
		$this->assertSame( 1, $r['codigo'] );
		$this->assertStringContainsString( '[PASS] Núcleo :: Constantes', $r['salida'] );
	}

	/**
	 * JSON válido, con estados y conteos, y el mismo código.
	 */
	public function test_json_valido_y_mismo_codigo(): void {
		$r   = $this->ejecutar( '--local --format=json' );
		$j   = json_decode( $r['salida'], true );
		$this->assertSame( 1, $r['codigo'] );
		$this->assertIsArray( $j, $r['salida'] );
		$this->assertSame( 1, $j['counts']['PASS'] );
		$this->assertSame( 1, $j['counts']['FAIL'] );
		$this->assertSame( 'Pagos', $j['checks'][1]['component'] );
	}

	/**
	 * Argumento desconocido y formato desconocido.
	 */
	public function test_argumentos_desconocidos(): void {
		$this->assertSame( 2, $this->ejecutar( '--loquesea' )['codigo'] );
		$this->assertSame( 2, $this->ejecutar( '--local --format=xml' )['codigo'] );
	}

	/**
	 * El modo seguro es el de por defecto: `--safe` ya no enciende nada.
	 */
	public function test_el_modo_seguro_es_el_de_por_defecto(): void {
		$this->ejecutar( '--local --safe' );
		$this->assertSame( 'SAFE=0 UNSAFE=0', trim( (string) file_get_contents( $this->dir . '/entorno' ) ) );
	}

	/**
	 * El wrapper reenvía las banderas documentadas como variables de entorno.
	 */
	public function test_local_e_insecure_se_reenvian_al_wp(): void {
		$r = $this->ejecutar( '--local --insecure' );

		$this->assertSame( 1, $r['codigo'], $r['salida'] );
		$extra = trim( (string) file_get_contents( $this->dir . '/entorno_extra' ) );
		$this->assertStringContainsString( 'LOCAL=1', $extra );
		$this->assertStringContainsString( 'INSECURE=1', $extra );
		$this->assertStringContainsString( 'JSON=0', $extra );
	}

	/**
	 * Con `--format=json` se pide el resumen serializado desde PHP.
	 */
	public function test_json_pide_el_resumen_al_php(): void {
		$this->ejecutar( '--local --format=json' );
		$extra = trim( (string) file_get_contents( $this->dir . '/entorno_extra' ) );
		$this->assertStringContainsString( 'JSON=1', $extra );
	}

	/**
	 * Un nombre con paréntesis no se trunca en `--format=json`.
	 */
	public function test_json_no_trunca_nombres_con_parentesis(): void {
		$wp = $this->dir . '/wp';
		file_put_contents(
			$wp,
			"#!/usr/bin/env bash\n" .
			"printf '%s\\n' '  [PASS] Members :: Estados definidos (6)'\n" .
			"exit 0\n"
		);
		chmod( $wp, 0755 );

		$r = $this->ejecutar( '--local --format=json' );
		$j = json_decode( $r['salida'], true );

		$this->assertSame( 0, $r['codigo'], $r['salida'] );
		$this->assertIsArray( $j, $r['salida'] );
		$this->assertSame( 'Estados definidos (6)', $j['checks'][0]['name'] ?? '', $r['salida'] );
		$this->assertSame( '', $j['checks'][0]['detail'] ?? 'x', $r['salida'] );
	}

	/**
	 * Si el PHP manda el resumen delimitado, el wrapper lo usa tal cual.
	 */
	public function test_json_usa_el_resumen_delimitado_de_php(): void {
		$wp = $this->dir . '/wp';
		file_put_contents(
			$wp,
			"#!/usr/bin/env bash\n" .
			"printf '%s\\n' '  [PASS] Members :: algo raro (x) y (y)'\n" .
			"printf '%s\\n' '__CONVOCA_HC_JSON__{\"checks\":[{\"status\":\"PASS\",\"component\":\"Members\",\"name\":\"Nombre (con paréntesis) y (más)\",\"detail\":\"d\"}],\"counts\":{\"PASS\":1,\"WARN\":0,\"SKIP\":0,\"FAIL\":0}}'\n" .
			"exit 0\n"
		);
		chmod( $wp, 0755 );

		$r = $this->ejecutar( '--local --format=json' );
		$j = json_decode( $r['salida'], true );

		$this->assertIsArray( $j, $r['salida'] );
		$this->assertSame( 'Nombre (con paréntesis) y (más)', $j['checks'][0]['name'] ?? '' );
		$this->assertSame( 'd', $j['checks'][0]['detail'] ?? '' );
	}

	/**
	 * El modo con efectos exige opt-in explícito.
	 */
	public function test_unsafe_se_pasa(): void {
		$this->ejecutar( '--local --unsafe' );
		$this->assertSame( 'SAFE=0 UNSAFE=1', trim( (string) file_get_contents( $this->dir . '/entorno' ) ) );
	}

	/**
	 * Ejecuta el wrapper separando stdout y stderr.
	 *
	 * @param string      $args Argumentos.
	 * @param string|null $path PATH alternativo (o null para el de la prueba con el `wp` falso).
	 * @return array{salida:string,error:string,codigo:int}
	 */
	private function ejecutar_canales( string $args, ?string $path = null ): array {
		$out  = $this->dir . '/stdout.txt';
		$err  = $this->dir . '/stderr.txt';
		$ruta = null === $path ? escapeshellarg( $this->dir ) . ':$PATH' : escapeshellarg( $path );
		$cmd  = 'PATH=' . $ruta . ' /bin/bash ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/convoca-health' ) . ' ' . $args
			. ' >' . escapeshellarg( $out ) . ' 2>' . escapeshellarg( $err );
		exec( $cmd, $lineas, $codigo );
		return array(
			'salida' => (string) file_get_contents( $out ),
			'error'  => (string) file_get_contents( $err ),
			'codigo' => (int) $codigo,
		);
	}

	/**
	 * `-h`/`--help` sale 0 y documenta todos los modos (health-check#84).
	 */
	public function test_help_documenta_los_modos(): void {
		foreach ( array( '--help', '-h' ) as $bandera ) {
			$r = $this->ejecutar( $bandera );
			$this->assertSame( 0, $r['codigo'], $r['salida'] );
			foreach ( array( '--path=', '--ssh=', '--format=text|json', '--local', '--safe', '--unsafe', '--insecure', 'Código de salida' ) as $opcion ) {
				$this->assertStringContainsString( $opcion, $r['salida'], $r['salida'] );
			}
		}

		$readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/README.md' );
		$this->assertStringContainsString( 'Opciones y modos', $readme );
		$this->assertStringContainsString( '--format=text\\|json', $readme );
		$this->assertStringContainsString( '--unsafe', $readme );
	}

	/**
	 * El título de la cabecera sale una sola vez (health-check#91).
	 */
	public function test_no_duplica_la_cabecera(): void {
		$r = $this->ejecutar( '--local' );
		$this->assertSame( 1, substr_count( $r['salida'], '== Convoca Health Check ==' ), $r['salida'] );
	}

	/**
	 * Sin resultados de la batería, `--format=json` reporta el error y no emite counts (health-check#85).
	 */
	public function test_json_sin_resultados_reporta_error_sin_counts(): void {
		$wp = $this->dir . '/wp';
		file_put_contents(
			$wp,
			"#!/usr/bin/env bash\n" .
			"printf '%s\\n' 'Error: This does not seem to be a WordPress installation.'\n" .
			"exit 1\n"
		);
		chmod( $wp, 0755 );

		$r = $this->ejecutar_canales( '--local --format=json --path=/tmp/no-existe-wp' );

		$this->assertNotSame( 0, $r['codigo'], $r['salida'] . $r['error'] );
		$this->assertStringNotContainsString( 'counts', $r['salida'] );
		$this->assertStringContainsString( 'ERROR: la batería no devolvió resultados', $r['error'] );
		$this->assertStringContainsString( 'WordPress installation', $r['error'] );
	}

	/**
	 * Sin `wp` (o sin `ssh`/`scp` en modo remoto) se avisa por stderr y sale 2 antes del banner.
	 */
	public function test_sin_wp_ni_ssh_avisa_antes_del_banner(): void {
		$sin = sys_get_temp_dir() . '/hc-sinwp-' . bin2hex( random_bytes( 4 ) );
		mkdir( $sin, 0700, true );
		symlink( '/usr/bin/dirname', $sin . '/dirname' );
		try {
			$r = $this->ejecutar_canales( '--local', $sin );
			$this->assertSame( 2, $r['codigo'], $r['error'] );
			$this->assertStringContainsString( 'ERROR: falta wp (WP-CLI)', $r['error'] );
			$this->assertStringNotContainsString( '== Convoca Health Check ==', $r['salida'] . $r['error'] );

			$r = $this->ejecutar_canales( '--ssh=servidor.example', $sin );
			$this->assertSame( 2, $r['codigo'], $r['error'] );
			$this->assertStringContainsString( 'ERROR: falta ssh', $r['error'] );
		} finally {
			unlink( $sin . '/dirname' );
			rmdir( $sin );
		}
	}
}
