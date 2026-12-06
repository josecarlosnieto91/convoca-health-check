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
		file_put_contents(
			$wp,
			"#!/usr/bin/env bash\nprintf '%s\\n' \"SAFE=\${CONVOCA_HC_SAFE:-0} UNSAFE=\${CONVOCA_HC_UNSAFE:-0}\" > \"$this->dir/entorno\"\n" .
			"printf '%s\\n' '== Convoca Health Check =='\n" .
			"printf '%s\\n' '  [PASS] Núcleo :: Constantes (ok)'\n" .
			"printf '%s\\n' '  [FAIL] Pagos :: Clave (rota)'\n" .
			"exit 1\n"
		);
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
	 * El modo con efectos exige opt-in explícito.
	 */
	public function test_unsafe_se_pasa(): void {
		$this->ejecutar( '--local --unsafe' );
		$this->assertSame( 'SAFE=0 UNSAFE=1', trim( (string) file_get_contents( $this->dir . '/entorno' ) ) );
	}
}
