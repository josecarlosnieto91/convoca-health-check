<?php
/**
 * Los arneses que crean y borran datos de prueba.
 *
 * Un arnés que limpia de más es peor que uno que no limpia: se lleva por delante datos reales mientras
 * dice «limpio». Aquí se fija que el borrado del verificador de concurrencia esté acotado (clave del
 * meta y marca de la actividad) y que la sonda del gateway no rompa la clave sin permiso ni sin copia.
 *
 * @package ConvocaHealthCheck
 */

use PHPUnit\Framework\TestCase;

/**
 * Contratos de los scripts de verificación.
 */
final class ArnesesDePruebaTest extends TestCase {

	/**
	 * `borrar` no se lleva inscripciones ajenas: acota la clave del meta y exige la marca de prueba
	 * (health-check#44).
	 */
	public function test_el_borrado_de_concurrencia_esta_acotado(): void {
		$fuente = (string) file_get_contents( dirname( __DIR__, 2 ) . '/scripts/verificar-concurrencia-inscripcion.php' );

		$this->assertStringContainsString( "'_convoca_hc_prueba'", $fuente, 'la actividad se marca al crearla' );
		$this->assertStringContainsString(
			"meta_key = '_convoca_email' AND meta_value LIKE",
			$fuente,
			'el barrido de restos acota la clave del meta'
		);
		$this->assertStringNotContainsString(
			"WHERE meta_value LIKE 'qa-concurrencia-%'",
			$fuente,
			'no se borra por cualquier meta con ese prefijo'
		);
		$this->assertStringContainsString( 'no está marcada como de pruebas', $fuente );
		$this->assertStringContainsString( 'if ( $actividad <= 0 )', $fuente, 'un id ausente no se convierte en el post 0' );
	}
}
