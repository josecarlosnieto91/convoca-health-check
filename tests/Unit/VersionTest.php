<?php
/**
 * La versión declarada no puede desfasarse de CHANGELOG/tag (H-091).
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * `package.json` y `bin/verificar-version.sh`.
 */
final class VersionTest extends TestCase {

	/**
	 * Directorio temporal del caso.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Crea el directorio temporal.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/hc-version-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir, 0777, true );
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
	 * Ejecuta el verificador sobre un directorio.
	 *
	 * @param string $dir Directorio.
	 * @return array{salida:string,codigo:int}
	 */
	private function verificar( string $dir ): array {
		$script = escapeshellarg( dirname( __DIR__, 2 ) . '/bin/verificar-version.sh' );
		exec( 'bash ' . $script . ' ' . escapeshellarg( $dir ) . ' 2>&1', $lineas, $codigo );
		return array( 'salida' => implode( "\n", $lineas ), 'codigo' => (int) $codigo );
	}

	/**
	 * Escribe package.json y CHANGELOG.md con las versiones dadas.
	 *
	 * @param string $package   Versión en package.json.
	 * @param string $changelog Versión en CHANGELOG.md.
	 */
	private function sembrar( string $package, string $changelog ): void {
		file_put_contents( $this->dir . '/package.json', json_encode( array( 'name' => 'demo', 'version' => $package ) ) );
		file_put_contents( $this->dir . '/CHANGELOG.md', "## {$changelog} — 2026-12-07\n" );
	}

	/**
	 * Un package.json desfasado del CHANGELOG es un fallo del verificador, no un «nada que comprobar».
	 */
	public function test_un_package_desfasado_del_changelog_es_un_fallo(): void {
		$this->sembrar( '1.0.0', '1.0.9' );

		$r = $this->verificar( $this->dir );

		$this->assertSame( 1, $r['codigo'], $r['salida'] );
		$this->assertStringContainsString( '1.0.9', $r['salida'] );
		$this->assertStringContainsString( 'package.json', $r['salida'] );
	}

	/**
	 * Con package.json y CHANGELOG sincronizados, pasa.
	 */
	public function test_el_package_sincronizado_pasa(): void {
		$this->sembrar( '1.0.9', '1.0.9' );

		$r = $this->verificar( $this->dir );

		$this->assertSame( 0, $r['codigo'], $r['salida'] );
		$this->assertStringContainsString( 'coherente', $r['salida'] );
	}

	/**
	 * El repositorio declara la versión del último tag y del CHANGELOG.
	 */
	public function test_el_repo_declara_la_version_del_changelog(): void {
		$raiz = dirname( __DIR__, 2 );
		$json = json_decode( (string) file_get_contents( $raiz . '/package.json' ), true );
		$chan = (string) file_get_contents( $raiz . '/CHANGELOG.md' );

		$this->assertIsArray( $json );
		preg_match( '/^## \[?([0-9]+\.[0-9]+\.[0-9]+)/m', $chan, $m );

		$this->assertSame( $m[1] ?? '', $json['version'] ?? '', 'package.json y CHANGELOG tienen que ir en la misma versión' );
	}
}
