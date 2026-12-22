<?php
/**
 * README y documentación describen lo que el código y los workflows hacen de verdad (H-092).
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Contratos de documentación.
 */
final class DocumentacionTest extends TestCase {

	/**
	 * Lee un fichero del repo.
	 *
	 * @param string $relativa Ruta relativa.
	 * @return string
	 */
	private function leer( string $relativa ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relativa );
	}

	/**
	 * README describe el CI real de Forgejo, sin cron ni secrets que no existen.
	 */
	public function test_readme_ci_real(): void {
		$readme = $this->leer( 'README.md' );

		$this->assertStringContainsString( '.forgejo/workflows/tests.yml', $readme );
		$this->assertStringNotContainsString( '.github/workflows', $readme );
		$this->assertStringNotContainsString( 'cron 06:30 UTC', $readme );
		$this->assertStringNotContainsString( 'ANDROMEDA_KNOWN_HOSTS', $readme );
	}

	/**
	 * README no promete una descripción de Migraciones que el check no hace.
	 */
	public function test_readme_descripcion_de_migraciones(): void {
		$readme = $this->leer( 'README.md' );

		$this->assertStringNotContainsString( 'versión de esquema y migraciones pendientes', $readme );
		$this->assertStringContainsString( 'migraciones fallidas', $readme );
	}

	/**
	 * El smoke vive en `.forgejo/workflows` y el release es manual.
	 */
	public function test_readme_smoke_y_release_reales(): void {
		$readme = $this->leer( 'README.md' );

		$this->assertStringContainsString( '.forgejo/workflows/smoke-release-plugin.yml', $readme );
		$this->assertStringNotContainsString( '.github/workflows/release.yml', $readme );
		$this->assertStringContainsString( 'workflow_dispatch', $readme );
	}

	/**
	 * Los generadores de documentación se llaman por su script real.
	 */
	public function test_docs_api_generadores_reales(): void {
		$doc = $this->leer( 'docs/api-v3.0.md' );

		$this->assertStringContainsString( 'scripts/build-openapi.py', $doc );
		$this->assertStringContainsString( 'scripts/build-hooks-inventory-doc.py', $doc );
		$this->assertStringNotContainsString( 'generador OpenAPI', $doc );
		$this->assertStringNotContainsString( 'generador de hooks', $doc );
	}

	/**
	 * El roadmap no niega las instalaciones con prefijos legacy que Publisher vigila.
	 */
	public function test_roadmap_legacy_coherente_con_publisher(): void {
		$roadmap = $this->leer( 'docs/v3.0-roadmap.md' );

		$this->assertStringNotContainsString( 'no hay instalaciones antiguas', $roadmap );
		$this->assertStringContainsString( 'cp_', $roadmap );
	}

	/**
	 * La puerta de calidad se publica desde `.forgejo`.
	 */
	public function test_quality_readme_workflow_real(): void {
		$doc = $this->leer( 'quality/README.md' );

		$this->assertStringContainsString( '.forgejo/workflows/quality.yml', $doc );
		$this->assertStringNotContainsString( '.github/workflows/quality.yml', $doc );
	}
}
