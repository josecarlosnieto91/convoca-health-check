<?php
/**
 * Convoca Observability — Panel de estado en vivo.
 *
 * Consolida el estado de producción:
 *   - Cron programados (eventos `convoca*`)
 *   - Licencias (License_Manager)
 *   - Logs por nivel (Logger::get_stats)
 *   - Memoria PHP
 *   - Errores PHP recientes (debug.log)
 *   - Tiempo de respuesta REST (2 endpoints de referencia)
 *
 * Uso:
 *   wp eval-file observability.php --path=/ruta/al/wp
 *   CONVOCA_OBS_LOCAL=1 wp eval-file observability.php --path=/ruta/al/wp   (modo local)
 * Exit 0 = OK, 1 = hay errores críticos (para CI).
 *
 * Cada sección es una FUNCIÓN que devuelve cuántos problemas ha encontrado; el MAIN solo las suma y pinta el
 * resumen. Antes todo el panel estaba a nivel superior y terminaba en `exit()`, así que incluir el fichero lo
 * ejecutaba entero y no se podía probar ninguna comprobación (0 de 89 sentencias cubiertas).
 *
 * Licencia: GPL-2.0-or-later (ver LICENSE). Es una herramienta de desarrollo,
 * no un plugin distribuible: se ejecuta con `wp eval-file`.
 *
 * @package Convoca\HealthCheck
 */

/**
 * Diferencia de segundos en algo legible.
 *
 * @param int $seconds Segundos (pueden ser negativos: retraso).
 * @return string
 */
function human_readable_diff( $seconds ) {
	$abs = abs( $seconds );
	if ( $abs < 60 ) {
		return $seconds . 's';
	}
	if ( $abs < 3600 ) {
		return round( $seconds / 60 ) . 'm';
	}
	if ( $abs < 86400 ) {
		return round( $seconds / 3600 ) . 'h';
	}
	return round( $seconds / 86400 ) . 'd';
}

/**
 * Quita caracteres de control (incluidos CR y LF) antes de pintar datos no confiables (H-095).
 *
 * @param mixed $texto Texto.
 * @return string
 */
function hco_texto( $texto ) {
	return (string) preg_replace( '/[\x00-\x08\x0A\x0B\x0C\x0D\x0E-\x1F\x7F]/', '', (string) $texto );
}

/**
 * ¿Modo local? `CONVOCA_OBS_LOCAL=1` (o `--local` en argv) reescribe la dirección como la batería.
 *
 * @return bool
 */
function hco_es_local(): bool {
	return getenv( 'CONVOCA_OBS_LOCAL' ) === '1'
		|| in_array( '--local', $_SERVER['argv'] ?? array(), true );
}

/**
 * La misma reescritura de URL que health-check.php en modo local: el contenedor escucha en el 80.
 *
 * @param string $url URL.
 * @return string
 */
function hco_reescribe_direccion( $url ) {
	return str_replace( 'localhost:8080', 'localhost', (string) $url );
}

if ( hco_es_local() ) {
	add_filter( 'home_url', 'hco_reescribe_direccion' );
	add_filter( 'site_url', 'hco_reescribe_direccion' );
}

/**
 * Cron de Convoca: cuántos hay y cuáles van atrasados.
 *
 * Un evento atrasado más de una hora es un problema: el cron del sitio no está corriendo.
 *
 * @return int Problemas encontrados.
 */
function hco_cron(): int {
	echo "\n== CRON ==\n";

	$convoca_events = array();

	// Un solo «ahora» para todos los eventos (health-check#58). Restar `time()` dentro del bucle da
	// una base distinta a cada uno: con una lista larga, dos eventos del mismo instante salen con
	// diferencias que no existen.
	$ahora = time();

	foreach ( (array) _get_cron_array() as $timestamp => $hooks ) {
		foreach ( (array) $hooks as $hook => $data ) {
			if ( 0 !== strpos( (string) $hook, 'convoca' ) ) {
				continue;
			}

			foreach ( (array) $data as $entrada ) {
				// Un evento **único** (`schedule === false`) con la hora pasada no es «atrasado»: o se
				// ejecutó, o se perdió y WordPress ya lo ha quitado de la lista. Mientras siga ahí, es
				// una tarea que nunca va a correr, y eso se dice con su nombre.
				$unico = isset( $entrada['schedule'] ) && false === $entrada['schedule'];

				$convoca_events[] = array(
					'hook'    => (string) $hook,
					'delta'   => (int) $timestamp - $ahora,
					'unico'   => $unico,
					'repeticiones' => count( (array) $data ),
				);
			}
		}
	}

	usort( $convoca_events, static fn( $a, $b ) => $a['delta'] <=> $b['delta'] );

	$fails = 0;

	foreach ( $convoca_events as $ev ) {
		$delta = (int) $ev['delta'];
		$nota  = '';

		if ( $ev['unico'] && $delta < -3600 ) {
			// Un único que debería haber corrido hace más de una hora y sigue en la lista.
			$status = 'FALLO';
			$nota   = 'ÚNICO PERDIDO';
			++$fails;
		} elseif ( $delta < -3600 ) {
			$status = 'FALLO';
			$nota   = 'ATRASADO';
			++$fails;
		} elseif ( $delta < 0 ) {
			$status = 'AVISO';
			$nota   = 'RETRASO';
		} else {
			$status = 'OK';
		}

		printf( "  [%s] %s%-42s next=%s\n", $status, '' !== $nota ? $nota . ' ' : '', hco_texto( $ev['hook'] ), human_readable_diff( $delta ) );
	}

	echo '  Total eventos cron Convoca: ' . count( $convoca_events ) . "\n";

	return $fails;
}

/**
 * Licencia del núcleo, si está disponible.
 *
 * @return int Problemas encontrados (aquí solo se informa).
 */
function hco_licencias(): int {
	echo "\n== LICENCIAS ==\n";

	if ( ! class_exists( 'Convoca\\Core\\License_Manager' ) ) {
		echo "  License_Manager no disponible\n";
		return 0;
	}

	echo '  Estado: ' . esc_html( hco_texto( \Convoca\Core\License_Manager::get_status_label() ) ) . "\n";

	$license = \Convoca\Core\License_Manager::get_license();

	if ( is_array( $license ) ) {
		foreach ( $license as $k => $v ) {
			if ( is_array( $v ) || is_object( $v ) ) {
				continue;
			}

			$clave = strtolower( hco_texto( (string) $k ) );
			if ( in_array( $clave, array( 'key', 'clave', 'license_key', 'licencia' ), true ) ) {
				$texto = (string) $v;
				$v     = '' === $texto ? '' : substr( $texto, 0, 4 ) . '…';
			} elseif ( in_array( $clave, array( 'email', 'correo', 'titular_email' ), true ) ) {
				$v = '***';
			}

			$valor = is_bool( $v ) ? hco_texto( var_export( $v, true ) ) : esc_html( hco_texto( (string) $v ) );
			echo '  ' . hco_texto( $k ) . ': ' . $valor . "\n";
		}
	}

	return 0;
}

/**
 * Logs por nivel: un solo `error` ya es un problema.
 *
 * @return int Problemas encontrados.
 */
function hco_logs(): int {
	echo "\n== LOGS ==\n";

	if ( ! class_exists( 'Convoca\\Core\\Logger' ) ) {
		return 0;
	}

	$stats = \Convoca\Core\Logger::get_stats();

	echo '  Total logs: ' . ( $stats['total'] ?? 0 ) . "\n";

	$fails = 0;

	foreach ( (array) ( $stats['by_level'] ?? array() ) as $level => $count ) {
		$nivel = hco_texto( $level );
		$mark  = 'error' === $nivel ? '[FALLO] ' : '';
		echo "  {$mark}{$nivel}: " . (int) $count . "\n";

		if ( 'error' === $nivel && (int) $count > 0 ) {
			++$fails;
		}
	}

	echo '  Tamaño tabla: ' . ( $stats['size_kb'] ?? 0 ) . " KB\n";

	// Top contextos de error: ayuda a distinguir pruebas de producción.
	if ( ! empty( $stats['by_context'] ) && is_array( $stats['by_context'] ) ) {
		echo "  Top contextos:\n";

		foreach ( array_slice( $stats['by_context'], 0, 5 ) as $ctx ) {
			if ( is_array( $ctx ) && isset( $ctx['context'] ) ) {
				echo '    ' . hco_texto( $ctx['context'] ) . ': ' . (int) ( $ctx['count'] ?? 0 ) . "\n";
			}
		}
	}

	return $fails;
}

/**
 * Memoria PHP: informativo.
 *
 * @return int Siempre 0.
 */
function hco_memoria(): int {
	echo "\n== MEMORIA ==\n";

	printf( "  Uso actual: %.1f MB\n", memory_get_usage( true ) / 1048576 );
	printf( "  Pico: %.1f MB\n", memory_get_peak_usage( true ) / 1048576 );
	printf( "  Límite: %s\n", ini_get( 'memory_limit' ) );

	return 0;
}

/**
 * Las últimas líneas de un fichero, sin cargarlo entero.
 *
 * Abre, se coloca a `$bytes` del final y lee. La primera línea suele estar cortada por la mitad, así
 * que se descarta: media línea de log no se puede interpretar.
 *
 * @param string $ruta  Fichero.
 * @param int    $bytes Cuántos bytes del final se leen.
 * @return array<int, string>
 */
function hco_leer_cola( string $ruta, int $bytes = 262144 ): array {
	$manejador = @fopen( $ruta, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- el fallo se trata abajo.

	if ( false === $manejador ) {
		return array();
	}

	$tamano = (int) filesize( $ruta );
	$desde  = max( 0, $tamano - $bytes );

	fseek( $manejador, $desde );
	$contenido = (string) stream_get_contents( $manejador );
	fclose( $manejador );

	$lineas = preg_split( '/\r\n|\n|\r/', $contenido );

	if ( ! is_array( $lineas ) ) {
		return array();
	}

	// Si empezamos a mitad de fichero, la primera línea está cortada.
	if ( $desde > 0 ) {
		array_shift( $lineas );
	}

	return array_values( array_filter( $lineas, static fn( $l ) => '' !== trim( (string) $l ) ) );
}

/**
 * Errores PHP recientes en `debug.log`.
 *
 * @return int Problemas encontrados.
 */
function hco_errores(): int {
	echo "\n== ERRORES PHP (debug.log) ==\n";

	$debug_log = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) . '/debug.log';

	if ( ! file_exists( $debug_log ) || filesize( $debug_log ) <= 0 ) {
		echo "  debug.log: vacío o no existe [OK]\n";
		return 0;
	}

	$size_mb = round( filesize( $debug_log ) / 1048576, 2 );
	echo "  debug.log: {$size_mb} MB\n";

	// La cola del fichero, no el fichero (health-check#56).
	//
	// `file()` carga el log entero en memoria para quedarse con diez líneas. Un `debug.log` de
	// producción puede tener cientos de MB —y solo se avisaba a partir de 10—, así que la propia
	// comprobación podía agotar el `memory_limit` del proceso.
	$lineas = hco_leer_cola( $debug_log, 262144 );

	$fatales    = 0;
	$avisos     = 0;

	foreach ( $lineas as $line ) {
		if ( preg_match( '/PHP (Fatal|Parse|Core)/', $line ) ) {
			++$fatales;
			continue;
		}

		if ( preg_match( '/PHP (Warning|Notice|Deprecated)/', $line ) ) {
			++$avisos;
		}
	}

	printf( "  Últimas %d líneas: %d fatales, %d avisos\n", count( $lineas ), $fatales, $avisos );

	$fails = 0;

	// Un fatal reciente es un problema, sin matices: la petición murió.
	if ( $fatales > 0 ) {
		echo "  [FALLO] {$fatales} error(es) fatal(es) en la cola del log\n";
		$fails = 1;
	}

	// Los avisos cuentan, pero con umbral: un `Deprecated` suelto de un plugin de terceros no puede
	// poner el sitio en rojo, y cinco en las últimas líneas sí dicen que algo está roto.
	if ( $avisos >= 5 ) {
		echo "  [FALLO] {$avisos} avisos en la cola del log\n";
		$fails = 1;
	}

	if ( $size_mb > 10 ) {
		echo "  [AVISO] debug.log supera 10 MB ({$size_mb} MB)\n";
		$fails = 1;
	}

	return $fails;
}

/**
 * Tiempo de respuesta de los dos endpoints de referencia.
 *
 * Un 200 o un 401 son respuesta viva (401 = pide autenticación, el endpoint existe). Más de 2 s es problema.
 *
 * @return int Problemas encontrados.
 */
function hco_rest(): int {
	echo "\n== REST (tiempo de respuesta) ==\n";

	$pruebas = array(
		array( 'enroll', home_url( '/wp-json/convoca-enroll/v1/actividades' ) ),
		array( 'core', home_url( '/wp-json/convoca/v1/admin/metrics' ) ),
	);

	$fails = 0;

	foreach ( $pruebas as $rt ) {
		$start = microtime( true );
		$r     = wp_remote_get( $rt[1], array( 'timeout' => 10 ) );
		$ms    = round( ( microtime( true ) - $start ) * 1000 );

		// Un fallo de transporte no es «HTTP 0»: es que no hubo respuesta (health-check#57). Antes se
		// pintaba un aviso y **no** contaba como fallo, así que un endpoint inalcanzable dejaba la
		// comprobación en verde.
		if ( is_wp_error( $r ) ) {
			printf( "  [FALLO] %-8s sin respuesta: %s  %d ms\n", hco_texto( $rt[0] ), hco_texto( $r->get_error_message() ), $ms );
			++$fails;
			continue;
		}

		$code = (int) wp_remote_retrieve_response_code( $r );
		$tipo = (string) wp_remote_retrieve_header( $r, 'content-type' );
		$cuerpo = json_decode( (string) wp_remote_retrieve_body( $r ), true );

		// Un 401 con cuerpo JSON de WordPress REST (`rest_not_logged_in`) es un endpoint **protegido**.
		// Un 401 con HTML es un WAF, un proxy o el servidor rechazando todo: no dice nada del endpoint,
		// y antes se daba por bueno.
		$protegido_de_verdad = in_array( $code, array( 401, 403 ), true )
			&& false !== stripos( $tipo, 'application/json' )
			&& is_array( $cuerpo )
			&& isset( $cuerpo['code'] );

		$ok = 200 === $code || $protegido_de_verdad;

		$detalle = $protegido_de_verdad ? ' (protegido)' : '';

		printf( "  [%s] %-8s HTTP %s%s  %d ms\n", $ok ? 'OK' : 'FALLO', hco_texto( $rt[0] ), $code, $detalle, $ms );

		if ( ! $ok ) {
			++$fails;
		}

		if ( $ms > 2000 ) {
			echo "  [AVISO] Respuesta lenta (>2s)\n";
			++$fails;
		}
	}

	return $fails;
}

/*
 * ── MAIN ──
 *
 * Se salta al cargar el fichero como BIBLIOTECA (`CONVOCA_HC_LIBRARY`), que es como lo hace la suite. Al
 * ejecutarse con `wp eval-file` el comportamiento es idéntico: la constante no está definida.
 */
if ( ! defined( 'CONVOCA_HC_LIBRARY' ) ) {
	echo "══════════════════════════════════════════\n";
	echo "  CONVOCA OBSERVABILITY\n";
	echo '  ' . home_url() . "\n";
	echo '  ' . date( 'Y-m-d H:i:s' ) . "\n";
	echo "══════════════════════════════════════════\n";

	$fails = hco_cron()
		+ hco_licencias()
		+ hco_logs()
		+ hco_memoria()
		+ hco_errores()
		+ hco_rest();

	echo "\n══════════════════════════════════════════\n";
	printf( "  RESUMEN: %d problemas detectados\n", $fails );
	echo "══════════════════════════════════════════\n";

	if ( $fails > 0 ) {
		exit( 1 );
	}
}
