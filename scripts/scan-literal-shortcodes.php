<?php
/**
 * scan-literal-shortcodes.php — Criba de shortcodes literales en el contenido.
 *
 * Busca en páginas, entradas y CPTs del sitio corchetes que el visitante ve
 * como texto porque ningún plugin activo registra ese shortcode (el caso de
 * `[mi_panel]` en la página «Mi Panel de Socio»: se publicó con el texto
 * literal a la vista hasta que alguien lo vio).
 *
 * Un shortcode huérfano no deja rastro en los logs: la única comprobación fiable
 * es `shortcode_exists()` sobre los tags hallados en el contenido.
 *
 * Uso:
 *   wp eval-file scan-literal-shortcodes.php
 *   wp --path=<sitio> eval-file scan-literal-shortcodes.php
 *
 * Salida: lista de contenido afectado con estado, ID, slug y shortcode, más un
 * resumen por shortcode y el estado de las páginas del sistema.
 */

$post_types = array( 'page', 'post', 'actividad', 'miembro', 'centro_turno' );

// El contenido se recorre **por lotes** (health-check#59). Con `posts_per_page => -1` este script
// cargaba todos los contenidos del sitio en memoria de golpe: en un sitio con miles de entradas, el
// escaneo se lleva el proceso por delante. De 200 en 200, con los metas sin primar —aquí solo hace falta
// el contenido—, el consumo no depende del tamaño del sitio.
$lote = 200;
$pagina = 1;
$total  = 0;
$tags   = array();

do {
	$posts = get_posts(
		array(
			'post_type'              => $post_types,
			'post_status'            => 'any',
			'posts_per_page'         => $lote,
			'paged'                  => $pagina,
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
		)
	);

	foreach ( $posts as $p ) {
		scan_literal_shortcodes_en_post( $p, $total, $tags );
	}

	++$pagina;
} while ( count( $posts ) === $lote );

/**
 * Busca shortcodes sin registrar en el contenido de una entrada.
 *
 * Usa `get_shortcode_regex()` y no una regex propia (health-check#60): la de antes no sabía de
 * `[[tag]]` —que WordPress trata como escape y **no** ejecuta— ni de los bloques de Gutenberg, que
 * llevan sus atributos en JSON y ahí aparecen corchetes que no son shortcodes. De ahí salían falsos
 * positivos que mandaban a revisar páginas que estaban bien.
 *
 * @param WP_Post            $p     Entrada.
 * @param int                $total Contador, por referencia.
 * @param array<string,bool> $tags  Etiquetas vistas, por referencia.
 * @return void
 */
function scan_literal_shortcodes_en_post( $p, &$total, &$tags ) {
	$contenido = (string) $p->post_content;

	// Los corchetes escapados (`[[tag]]`) fuera antes de mirar: WordPress no los ejecuta.
	$contenido = str_replace( array( '[[', ']]' ), array( '  ', '  ' ), $contenido );

	if ( ! preg_match_all( '/' . get_shortcode_regex() . '/', $contenido, $m, PREG_SET_ORDER ) ) {
		return;
	}

	foreach ( $m as $hit ) {
		$tag = isset( $hit[2] ) ? (string) $hit[2] : '';
		if ( '' === $tag ) {
			continue;
		}
		if ( shortcode_exists( $tag ) ) {
			continue;
		}
		++$total;
		$tags[ $tag ][] = $p->ID;

		$snippet = trim( (string) $p->post_content );
		if ( strlen( $snippet ) > 90 ) {
			$snippet = substr( $snippet, 0, 90 ) . '…';
		}

		printf(
			"%-9s #%-6d %-28s [%s]   contenido: %s\n",
			$p->post_status,
			$p->ID,
			substr( $p->post_name, 0, 28 ),
			$tag,
			str_replace( "\n", ' ', $snippet )
		);
	}
}

echo "\n--- RESUMEN ---\n";
if ( ! $total ) {
	echo "Sin shortcodes huérfanos en el contenido.\n";
} else {
	foreach ( $tags as $tag => $ids ) {
		printf( "[%s]: %d uso(s) en %s\n", $tag, count( $ids ), implode( ',', array_slice( $ids, 0, 10 ) ) );
	}
	printf( "TOTAL: %d usos huérfanos\n", $total );
}

// Páginas del sistema: las que crea el asistente y a las que apuntan los emails.
echo "\n--- PÁGINAS DEL SISTEMA ---\n";
$system_slugs = array( 'alta-socios', 'panel-socio', 'pago', 'pago-completado', 'pago-error', 'renovar', 'panel-reservas' );
foreach ( $system_slugs as $slug ) {
	$page = get_page_by_path( $slug );
	if ( ! $page ) {
		printf( "%-18s NO EXISTE\n", $slug );
		continue;
	}
	preg_match_all( '/\[([a-zA-Z][a-zA-Z0-9_\-]*)/', (string) $page->post_content, $mm );
	$found = array();
	foreach ( $mm[1] as $t ) {
		$found[] = '[' . $t . ( shortcode_exists( $t ) ? '] ok' : '] SIN REGISTRAR' );
	}
	printf( "%-18s #%-6d %-9s %s\n", $slug, $page->ID, $page->post_status, implode( ' ', $found ) );
}

// El check-in NO es una página con shortcode: es la ruta /checkin/, servida por Checkin_PWA de
// convoca-enroll (manifest, start_url, scope y la regla de reescritura convoca_enroll_checkin_page).
// Buscar una página con ese slug daba un falso positivo, y peor: invitaba a crear una página /checkin/
// que taparía la ruta. Se comprueba la ruta, no la página.
echo "\n--- RUTA DE CHECK-IN ---\n";
$regla = false;
foreach ( (array) $GLOBALS['wp_rewrite']->wp_rewrite_rules() as $patron => $destino ) {
	if ( false !== strpos( (string) $destino, 'convoca_enroll_checkin' ) || false !== strpos( (string) $patron, 'checkin' ) ) {
		$regla = true;
		break;
	}
}
if ( $regla ) {
	echo "checkin (ruta /checkin/)   regla de reescritura presente  ok\n";
} elseif ( post_type_exists( 'convoca_inscripcion' ) ) {
	echo "checkin (ruta /checkin/)   SIN regla de reescritura  AVISO\n";
} else {
	echo "checkin (ruta /checkin/)   no aplica: convoca-enroll no está activo\n";
}

echo "\n(Leyenda: [tag] SIN REGISTRAR = nadie lo registra; el visitante ve los corchetes)\n";
