<?php
/**
 * El workflow de release publica en Forgejo, no en GitHub (health-check#77).
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Publicación del workflow release.yml.
 */
final class ReleaseWorkflowTest extends TestCase {

	/**
	 * Lee el workflow.
	 *
	 * @return string
	 */
	private function workflow(): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/.forgejo/workflows/release.yml' );
	}

	/**
	 * Ni `gh` contra GitHub ni el token de GitHub: el job corre en Forgejo.
	 */
	public function test_publica_por_la_api_de_forgejo(): void {
		$wf = $this->workflow();

		$this->assertStringNotContainsString( 'gh release create', $wf );
		$this->assertStringNotContainsString( 'secrets.GITHUB_TOKEN', $wf );
		$this->assertStringNotContainsString( 'api.github.com', $wf );
		$this->assertStringNotContainsString( 'josecarlosnieto91/convoca-health-check', $wf, 'la API usa github.repository' );
		$this->assertStringContainsString( 'github.server_url }}/api/v1', $wf );
		$this->assertStringContainsString( 'github.token', $wf );
		$this->assertStringContainsString( '/releases', $wf );
		$this->assertStringContainsString( '/assets?name=', $wf, 'los ZIP y .commit se suben como assets' );
	}

	/**
	 * Los artifact actions de GitHub (@actions/artifact v2) fallan en Forgejo con
	 * GHESNotSupportedError antes de enviar nada: el release usa los forks de Forgejo.
	 */
	public function test_los_artefactos_usan_los_forks_de_forgejo(): void {
		$wf = $this->workflow();

		$this->assertStringNotContainsString( 'uses: actions/upload-artifact@', $wf );
		$this->assertStringNotContainsString( 'uses: actions/download-artifact@', $wf );
		$this->assertStringContainsString( 'https://code.forgejo.org/forgejo/upload-artifact@v5', $wf );
		$this->assertSame( 2, substr_count( $wf, 'https://code.forgejo.org/forgejo/download-artifact@v5' ), 'publish y svn-deploy' );
		$this->assertSame( 2, substr_count( $wf, 'merge-multiple: true' ), 'el layout plano de dist/ depende de merge-multiple' );
	}
}
