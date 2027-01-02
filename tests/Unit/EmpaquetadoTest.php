<?php
/**
 * El ZIP de release se valida antes de publicarse.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Empaquetado.
 */
final class EmpaquetadoTest extends TestCase {

	/**
	 * Directorio de trabajo.
	 *
	 * @var string
	 */
	private string $dir;

	/**
	 * Temporal.
	 */
	protected function setUp(): void {
		$this->dir = sys_get_temp_dir() . '/hc-zip-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir, 0700, true );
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
	 * Construye un ZIP.
	 *
	 * @param array<string,string> $ficheros Ficheros.
	 * @return string
	 */
	private function zip( array $ficheros ): string {
		$ruta = $this->dir . '/prueba.zip';
		$z    = new ZipArchive();
		$z->open( $ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		foreach ( $ficheros as $n => $c ) {
			$z->addFromString( $n, $c );
		}
		$z->close();
		return $ruta;
	}

	/**
	 * Ejecuta el validador.
	 *
	 * @param string $zip ZIP.
	 * @return int
	 */
	private function validar( string $zip ): int {
		exec( 'python3 ' . escapeshellarg( dirname( __DIR__, 2 ) . '/scripts/validate-release-zip.py' ) . ' ' . escapeshellarg( $zip ) . ' 2>&1', $o, $c );
		return (int) $c;
	}

	/**
	 * Un ZIP limpio con LICENSE pasa.
	 */
	public function test_zip_limpio_pasa(): void {
		$zip = $this->zip( array( 'convoca-core/convoca-core.php' => '<?php', 'convoca-core/LICENSE' => 'GPL' ) );
		$this->assertSame( 0, $this->validar( $zip ) );
	}

	/**
	 * Estado de sesión o pruebas dentro del ZIP: código 1.
	 */
	public function test_artefactos_de_sesion_o_pruebas_fallan(): void {
		$zip = $this->zip(
			array(
				'convoca-core/convoca-core.php' => '<?php',
				'convoca-core/LICENSE'          => 'GPL',
				'convoca-core/auth.json'        => '{}',
				'convoca-core/tests/x.php'      => '<?php',
			)
		);
		$this->assertSame( 1, $this->validar( $zip ) );
	}

	/**
	 * Herramientas y artefactos internos dentro del ZIP: código 1.
	 */
	public function test_artefactos_de_herramientas_fallan(): void {
		$zip = $this->zip(
			array(
				'convoca-core/convoca-core.php'        => '<?php',
				'convoca-core/LICENSE'                 => 'GPL',
				'convoca-core/cliff.toml'              => 'x',
				'convoca-core/assets-wporg/leeme.txt'  => 'x',
				'convoca-core/Makefile'                => 'x',
				'convoca-core/.commitlintrc.json'      => '{}',
			)
		);
		$this->assertSame( 1, $this->validar( $zip ) );
	}

	/**
	 * El reusable release-plugin.yml aplica las mismas exclusiones duras que release.yml.
	 */
	public function test_el_reusable_excluye_artefactos(): void {
		$wf = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.forgejo/workflows/release-plugin.yml' );
		foreach ( array( 'assets-wporg', 'cliff.toml', 'deploy', 'Makefile', '.code-review-graph', '.coverage-floor' ) as $a ) {
			$this->assertStringContainsString( "--exclude='$a'", $wf, $a );
		}
	}

	/**
	 * Sin LICENSE tampoco se publica.
	 */
	public function test_sin_licencia_falla(): void {
		$zip = $this->zip( array( 'convoca-core/convoca-core.php' => '<?php' ) );
		$this->assertSame( 1, $this->validar( $zip ) );
	}

	/**
	 * El workflow empaqueta con la receta inline (el empaquetador externo es privado y el
	 * runner no lo puede clonar) y valida antes de subir.
	 */
	public function test_el_workflow_empaqueta_inline_y_valida(): void {
		$wf = (string) file_get_contents( dirname( __DIR__, 2 ) . '/.forgejo/workflows/release.yml' );
		$this->assertStringContainsString( 'composer install --no-dev', $wf, 'vendor de producción' );
		$this->assertStringContainsString( 'git -C "$SLUG" archive HEAD', $wf, 'árbol de HEAD, no del directorio de trabajo' );
		$this->assertStringContainsString( 'rsync -a --exclude-from="$OUT/excluir.txt"', $wf, '.distignore' );
		$this->assertStringContainsString( 'validate-release-zip.py', $wf );
		$this->assertStringNotContainsString( 'convoca-release.git', $wf, 'el empaquetador privado no se clona desde el runner' );
		$this->assertStringNotContainsString( 'build-release.sh', $wf, 'no puede quedar el empaquetador antiguo' );
	}
}
