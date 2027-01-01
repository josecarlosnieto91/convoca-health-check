<?php
/**
 * Bootstrap de las pruebas unitarias.
 *
 * `lib/` es lógica pura y se carga siempre. A partir de aquí se doblan además las pocas funciones de WordPress que
 * necesita `health-check.php` para poder cargarse como **biblioteca** (`CONVOCA_HC_LIBRARY`) y probar sus 27
 * funciones: hasta hoy el repo medía solo `lib/` (78 sentencias) porque incluir el fichero ejecutaba la batería
 * entera y terminaba en `exit()`.
 *
 * Los dobles son de INTEGRACIÓN (funciones de WordPress), no del producto: ninguna función del health check se
 * sustituye.
 *
 * @package Convoca\HealthCheck
 */

require_once dirname( __DIR__ ) . '/lib/cobertura.php';
require_once dirname( __DIR__ ) . '/lib/capacidades.php';

// Doble de integración del núcleo (historial de migraciones): en su propio fichero porque declara namespace.
require_once __DIR__ . '/stubs/class-migration-history.php';
require_once __DIR__ . '/stubs/class-logger-license.php';
require_once __DIR__ . '/stubs/class-utils.php';
require_once __DIR__ . '/stubs/class-core-vacias.php';
require_once __DIR__ . '/stubs/funciones-shifts.php';
require_once __DIR__ . '/stubs/class-redsys-client.php';
require_once __DIR__ . '/stubs/class-payment-handler.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wp/' );
}

if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', '/tmp/wp/wp-content/plugins' );
}

/**
 * Almacén de la prueba.
 *
 * @return void
 */
function hc_test_store(): void {
	if ( ! isset( $GLOBALS['hc_test'] ) ) {
		$GLOBALS['hc_test'] = array(
			'plugins_activos' => array(),
			'filtros'         => array(),
			'opciones'        => array(),
			'rutas_rest'      => array(),
			'entorno'         => 'local',
			'home'            => 'https://sitio.example.test',
		);
	}
}

if ( ! function_exists( 'home_url' ) ) {
	/**
	 * URL del sitio.
	 *
	 * @param string $ruta Ruta.
	 * @return string
	 */
	function home_url( $ruta = '' ) {
		hc_test_store();
		return $GLOBALS['hc_test']['home'] . $ruta;
	}
}

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	/**
	 * Entorno de WordPress.
	 *
	 * @return string
	 */
	function wp_get_environment_type() {
		hc_test_store();
		return $GLOBALS['hc_test']['entorno'];
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * Engancha un filtro (se apunta).
	 *
	 * @param string   $hook     Gancho.
	 * @param callable $callback Devolución.
	 * @param int      $prio     Prioridad.
	 * @param int      $args     Argumentos.
	 * @return bool
	 */
	function add_filter( $hook, $callback, $prio = 10, $args = 1 ) {
		hc_test_store();
		$GLOBALS['hc_test']['filtros'][ $hook ][] = array( $callback, $prio, $args );
		return true;
	}
}

if ( ! function_exists( 'add_action' ) ) {
	/**
	 * Registra una acción de prueba.
	 *
	 * @param string   $hook Hook.
	 * @param callable $callback Callback.
	 * @param int      $prio Prioridad.
	 * @param int      $args Argumentos.
	 * @return bool
	 */
	function add_action( $hook, $callback, $prio = 10, $args = 1 ) {
		hc_test_store();
		unset( $prio, $args );
		$GLOBALS['hc_test']['acciones'][ $hook ] = $callback;
		return true;
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	/**
	 * Si hay filtro.
	 *
	 * @param string $hook Hook.
	 * @return bool
	 */
	function has_filter( $hook ) {
		hc_test_store();
		return ! empty( $GLOBALS['hc_test']['filtros'][ $hook ] );
	}
}

if ( ! function_exists( 'has_action' ) ) {
	/**
	 * Si hay acción.
	 *
	 * @param string $hook Hook.
	 * @return bool
	 */
	function has_action( $hook ) {
		hc_test_store();
		return ! empty( $GLOBALS['hc_test']['acciones'][ $hook ] );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Aplica los filtros enganchados.
	 *
	 * @param string $hook  Gancho.
	 * @param mixed  $valor Valor.
	 * @return mixed
	 */
	function apply_filters( $hook, $valor ) {
		hc_test_store();
		foreach ( (array) ( $GLOBALS['hc_test']['filtros'][ $hook ] ?? array() ) as $filtro ) {
			$valor = call_user_func( $filtro[0], $valor );
		}
		return $valor;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Opción del sitio (o el valor por defecto, como WordPress).
	 *
	 * @param string $nombre  Nombre.
	 * @param mixed  $defecto Valor por defecto.
	 * @return mixed
	 */
	function get_option( $nombre, $defecto = false ) {
		hc_test_store();
		return array_key_exists( $nombre, $GLOBALS['hc_test']['opciones'] ) ? $GLOBALS['hc_test']['opciones'][ $nombre ] : $defecto;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Guarda una opción en el almacén de la prueba.
	 *
	 * @param string $nombre Nombre.
	 * @param mixed  $valor  Valor.
	 * @return bool
	 */
	function update_option( $nombre, $valor, $autoload = false ) {
		hc_test_store();
		unset( $autoload );
		$GLOBALS['hc_test']['opciones'][ $nombre ] = $valor;
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * Borra una opción del almacén de la prueba.
	 *
	 * @param string $nombre Nombre.
	 * @return bool
	 */
	function delete_option( $nombre ) {
		hc_test_store();
		unset( $GLOBALS['hc_test']['opciones'][ $nombre ] );
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	/**
	 * Desprograma todos los eventos de un gancho (se apunta).
	 *
	 * @param string $hook Gancho.
	 * @param array  $args Argumentos.
	 * @return int
	 */
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		hc_test_store();
		$GLOBALS['hc_test']['desprogramados'][] = array( 'hook' => (string) $hook, 'args' => $args );
		return 1;
	}
}

if ( ! function_exists( 'is_plugin_active' ) ) {
	/**
	 * ¿Está activo el plugin?
	 *
	 * @param string $fichero Fichero del plugin.
	 * @return bool
	 */
	function is_plugin_active( $fichero ) {
		hc_test_store();
		return in_array( $fichero, (array) $GLOBALS['hc_test']['plugins_activos'], true );
	}
}

if ( ! function_exists( 'rest_get_server' ) ) {
	/**
	 * Servidor REST con las rutas de la prueba.
	 *
	 * @return object
	 */
	function rest_get_server() {
		hc_test_store();
		$rutas = array();
		foreach ( (array) $GLOBALS['hc_test']['rutas_rest'] as $ruta ) {
			$rutas[ $ruta ] = array();
		}
		return new class( $rutas ) {
			/**
			 * Rutas.
			 *
			 * @var array
			 */
			private array $rutas;

			/**
			 * Constructor.
			 *
			 * @param array $rutas Rutas.
			 */
			public function __construct( array $rutas ) {
				$this->rutas = $rutas;
			}

			/**
			 * Rutas registradas.
			 *
			 * @return array
			 */
			public function get_routes(): array {
				return $this->rutas;
			}
		};
	}
}

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/hc-wp-content' );
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * Escapa HTML.
	 *
	 * @param string $texto Texto.
	 * @return string
	 */
	function esc_html( $texto ) {
		return htmlspecialchars( (string) $texto, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( '_get_cron_array' ) ) {
	/**
	 * Cron del sitio (lo fija la prueba).
	 *
	 * @return array
	 */
	function _get_cron_array() {
		hc_test_store();
		return (array) ( $GLOBALS['hc_test']['cron'] ?? array() );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	/**
	 * GET HTTP apuntado, sin red.
	 *
	 * @param string $url  URL.
	 * @param array  $args Argumentos.
	 * @return array
	 */
	function wp_remote_get( $url, $args = array() ) {
		hc_test_store();
		$GLOBALS['hc_test']['http'][] = array( 'url' => $url, 'args' => $args );
		$respuesta                     = $GLOBALS['hc_test']['respuesta_http'] ?? array( 'response' => array( 'code' => 200 ) );
		return $respuesta instanceof WP_Error ? $respuesta : (array) $respuesta;
	}

	/**
	 * Código de respuesta.
	 *
	 * @param array $r Respuesta.
	 * @return int
	 */
	function wp_remote_retrieve_response_code( $r ) {
		if ( is_wp_error( $r ) ) {
			return 0;
		}
		return (int) ( $r['response']['code'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	/**
	 * Una cabecera de la respuesta, como en WordPress.
	 *
	 * @param array  $r      Respuesta.
	 * @param string $nombre Cabecera.
	 * @return string
	 */
	function wp_remote_retrieve_header( $r, $nombre ) {
		$buscada = strtolower( (string) $nombre );

		foreach ( (array) ( $r['headers'] ?? array() ) as $clave => $valor ) {
			if ( strtolower( (string) $clave ) === $buscada ) {
				return (string) $valor;
			}
		}

		return '';
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	/**
	 * Contraseña aleatoria: aquí, un identificador único para que las claves no choquen entre casos.
	 *
	 * @param int  $len          Longitud.
	 * @param bool $especiales   Especiales.
	 * @param bool $extra        Extra.
	 * @return string
	 */
	function wp_generate_password( $len = 12, $especiales = true, $extra = false ) {
		unset( $len, $especiales, $extra );
		return substr( uniqid( '', true ), -8 );
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/**
	 * Borra de la caché (se apunta).
	 *
	 * @param string $clave Clave.
	 * @param string $grupo Grupo.
	 * @return bool
	 */
	function wp_cache_delete( $clave, $grupo = '' ) {
		hc_test_store();
		$GLOBALS['hc_test']['cache_borrada'][] = array( 'clave' => $clave, 'grupo' => $grupo );
		return true;
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Base de datos de mentira: apunta las consultas.
	 */
	class wpdb {

		/**
		 * Tabla de opciones.
		 *
		 * @var string
		 */
		public string $options = 'wp_options';

		/**
		 * Prefijo de las tablas (WordPress lo declara; sin él, leer `$wpdb->prefix` avisa).
		 *
		 * @var string
		 */
		public string $prefix = 'wp_';

		/**
		 * Consultas ejecutadas.
		 *
		 * @var array
		 */
		public array $consultas = array();

		/**
		 * Último error de la base de datos (WordPress lo rellena; el health check lo mira).
		 *
		 * @var string
		 */
		public string $last_error = '';

		/**
		 * Prepara una consulta.
		 *
		 * @param string $sql    Consulta.
		 * @param mixed  ...$args Argumentos.
		 * @return string
		 */
		/**
		 * Escapa un literal para `LIKE`, como en WordPress: `_` y `%` dejan de ser comodines.
		 *
		 * @param string $texto Texto.
		 * @return string
		 */
		public function esc_like( $texto ) {
			return addcslashes( (string) $texto, '_%\\' );
		}

		public function prepare( $sql, ...$args ) {
			return $sql . ' /* ' . implode( ',', array_map( 'strval', $args ) ) . ' */';
		}

		/**
		 * Valor de una consulta (lo fija la prueba).
		 *
		 * @param string $sql Consulta.
		 * @return string|null
		 */
		public function get_var( $sql = '' ) {
			$this->consultas[] = (string) $sql;
			if ( isset( $GLOBALS['hc_test']['get_var'] ) ) {
				return $GLOBALS['hc_test']['get_var'];
			}
			return null;
		}

		/**
		 * Ejecuta y apunta.
		 *
		 * @param string $sql Consulta.
		 * @return int
		 */
		public function query( $sql ) {
			$this->consultas[] = $sql;
			return 1;
		}

		/**
		 * Borra filas y apunta (lo usa el check de observar al limpiar su fila).
		 *
		 * @param string $tabla Tabla.
		 * @param array  $where Condiciones.
		 * @return int
		 */
		public function delete( $tabla, $where ) {
			$this->consultas[] = 'DELETE ' . $tabla;
			return 1;
		}
	}
}

/* ── WordPress: contenido, meta, transitorios y HTTP ─────────────── */

if ( ! function_exists( 'post_type_exists' ) ) {
	/**
	 * ¿Existe el tipo de contenido?
	 *
	 * @param string $tipo Tipo.
	 * @return bool
	 */
	function post_type_exists( $tipo ) {
		hc_test_store();
		return in_array( (string) $tipo, (array) ( $GLOBALS['hc_test']['post_types'] ?? array() ), true );
	}
}

if ( ! function_exists( 'taxonomy_exists' ) ) {
	/**
	 * ¿Existe la taxonomía?
	 *
	 * @param string $tax Taxonomía.
	 * @return bool
	 */
	function taxonomy_exists( $tax ) {
		hc_test_store();
		return in_array( (string) $tax, (array) ( $GLOBALS['hc_test']['taxonomias'] ?? array() ), true );
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	/**
	 * Inserta contenido y devuelve su id (0 si se fuerza el fallo).
	 *
	 * @param array $args Argumentos.
	 * @return int
	 */
	function wp_insert_post( $args = array() ) {
		hc_test_store();

		if ( ! empty( $GLOBALS['hc_test']['insert_falla'] ) ) {
			return 0;
		}

		$id = (int) ( $GLOBALS['hc_test']['siguiente_id'] ?? 1000 ) + 1;
		$GLOBALS['hc_test']['siguiente_id'] = $id;
		$tipo = (string) ( $args['post_type'] ?? 'post' );
		$GLOBALS['hc_test']['posts'][ $id ] = array(
			'post_type'   => $tipo,
			'post_title'  => (string) ( $args['post_title'] ?? '' ),
			'post_status' => (string) ( $args['post_status'] ?? 'draft' ),
		);

		// Meta que el PRODUCTO pone al crear el contenido (p. ej. el usuario vinculado a un socio). Sin esto no
		// se puede probar que la herramienta borra lo que el producto creó.
		foreach ( (array) ( $GLOBALS['hc_test']['meta_auto'][ $tipo ] ?? array() ) as $clave => $valor ) {
			$GLOBALS['hc_test']['meta'][ $id ][ $clave ] = (string) $valor;
		}

		return $id;
	}

	/**
	 * Borra contenido (se apunta qué se borró).
	 *
	 * @param int  $id    Id.
	 * @param bool $fuerza Fuerza.
	 * @return bool
	 */
	function wp_delete_post( $id, $fuerza = false ) {
		hc_test_store();
		$GLOBALS['hc_test']['borrados'][] = array( 'id' => (int) $id, 'fuerza' => (bool) $fuerza );
		unset( $GLOBALS['hc_test']['posts'][ (int) $id ] );
		return true;
	}

	/**
	 * Tipo de contenido de un id.
	 *
	 * @param int $id Id.
	 * @return string|false
	 */
	function get_post_type( $id ) {
		hc_test_store();
		return $GLOBALS['hc_test']['posts'][ (int) $id ]['post_type'] ?? false;
	}

	/**
	 * Enlace permanente de un id.
	 *
	 * @param int $id Id.
	 * @return string|false
	 */
	function get_permalink( $id ) {
		hc_test_store();
		if ( ! isset( $GLOBALS['hc_test']['posts'][ (int) $id ] ) ) {
			return false;
		}
		return 'https://sitio.example.test/?p=' . (int) $id;
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	/**
	 * Guarda meta (los escalares se leen como texto, como la base).
	 *
	 * @param int    $id    Id.
	 * @param string $clave Clave.
	 * @param mixed  $valor Valor.
	 * @return bool
	 */
	function update_post_meta( $id, $clave, $valor ) {
		hc_test_store();
		$GLOBALS['hc_test']['meta'][ (int) $id ][ (string) $clave ] = is_scalar( $valor ) ? (string) $valor : $valor;
		return true;
	}

	/**
	 * Lee meta.
	 *
	 * @param int    $id    Id.
	 * @param string $clave Clave.
	 * @param bool   $unico Único.
	 * @return mixed
	 */
	function get_post_meta( $id, $clave = '', $unico = false ) {
		hc_test_store();
		$valor = $GLOBALS['hc_test']['meta'][ (int) $id ][ (string) $clave ] ?? '';
		return $unico ? $valor : array( $valor );
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * Guarda un transitorio.
	 *
	 * @param string $clave Clave.
	 * @param mixed  $valor Valor.
	 * @param int    $ttl   Segundos.
	 * @return bool
	 */
	function set_transient( $clave, $valor, $ttl = 0 ) {
		hc_test_store();
		$GLOBALS['hc_test']['transients'][ (string) $clave ] = $valor;
		return true;
	}

	/**
	 * Lee un transitorio.
	 *
	 * @param string $clave Clave.
	 * @return mixed
	 */
	function get_transient( $clave ) {
		hc_test_store();
		return $GLOBALS['hc_test']['transients'][ (string) $clave ] ?? false;
	}

	/**
	 * Borra un transitorio.
	 *
	 * @param string $clave Clave.
	 * @return bool
	 */
	function delete_transient( $clave ) {
		hc_test_store();
		unset( $GLOBALS['hc_test']['transients'][ (string) $clave ] );
		return true;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	/**
	 * Cuerpo de la respuesta.
	 *
	 * @param array $r Respuesta.
	 * @return string
	 */
	function wp_remote_retrieve_body( $r ) {
		if ( is_wp_error( $r ) ) {
			return '';
		}
		return (string) ( $r['body'] ?? '' );
	}
}

if ( ! function_exists( 'get_privacy_policy_url' ) ) {
	/**
	 * URL de la política de privacidad del sitio.
	 *
	 * @return string
	 */
	function get_privacy_policy_url() {
		hc_test_store();
		return (string) ( $GLOBALS['hc_test']['privacidad_url'] ?? 'https://sitio.example.test/privacidad/' );
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	/**
	 * POST HTTP apuntado, sin red.
	 *
	 * @param string $url  URL.
	 * @param array  $args Argumentos.
	 * @return array
	 */
	function wp_remote_post( $url, $args = array() ) {
		hc_test_store();
		$GLOBALS['hc_test']['http_post'][] = array( 'url' => $url, 'args' => $args );

		// La misma función sirve a varias rutas (búsqueda, rebuild, webhook): la prueba puede dar una respuesta
		// distinta por fragmento de URL. Sin esto, el `200` de la búsqueda haría pasar por «protegido» al rebuild.
		foreach ( (array) ( $GLOBALS['hc_test']['respuesta_post_por_url'] ?? array() ) as $aguja => $respuesta ) {
			if ( false !== strpos( (string) $url, (string) $aguja ) ) {
				return (array) $respuesta;
			}
		}

		$respuesta = $GLOBALS['hc_test']['respuesta_post'] ?? array( 'response' => array( 'code' => 400 ) );
		return $respuesta instanceof WP_Error ? $respuesta : (array) $respuesta;
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	/**
	 * Búsqueda de contenido (devuelve los ids que fija la prueba).
	 *
	 * @param array $args Argumentos.
	 * @return array
	 */
	function get_posts( $args = array() ) {
		hc_test_store();
		$GLOBALS['hc_test']['buscados'][] = $args;
		return (array) ( $GLOBALS['hc_test']['posts_encontrados'] ?? array() );
	}
}

if ( ! function_exists( 'get_post' ) ) {
	/**
	 * Contenido por id.
	 *
	 * @param int $id Id.
	 * @return object|null
	 */
	function get_post( $id ) {
		hc_test_store();
		if ( ! isset( $GLOBALS['hc_test']['posts'][ (int) $id ] ) ) {
			return null;
		}
		$post = $GLOBALS['hc_test']['posts'][ (int) $id ];
		return (object) array(
			'ID'           => (int) $id,
			'post_type'    => $post['post_type'],
			'post_title'   => $post['post_title'],
			'post_content' => (string) ( $GLOBALS['hc_test']['contenido'][ (int) $id ] ?? '' ),
		);
	}
}

if ( ! function_exists( 'has_shortcode' ) ) {
	/**
	 * ¿El contenido lleva ese shortcode?
	 *
	 * @param string $contenido Contenido.
	 * @param string $tag       Shortcode.
	 * @return bool
	 */
	function has_shortcode( $contenido, $tag ) {
		return false !== strpos( (string) $contenido, '[' . $tag );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	/**
	 * Cuándo está programado un evento (lo fija la prueba).
	 *
	 * @param string $hook Gancho.
	 * @param array  $args Argumentos.
	 * @return int|false
	 */
	function wp_next_scheduled( $hook, $args = array() ) {
		hc_test_store();
		$programados = (array) ( $GLOBALS['hc_test']['programados'] ?? array() );
		return $programados[ (string) $hook ] ?? false;
	}

	/**
	 * Desprograma un evento (se apunta).
	 *
	 * @param int    $marca Marca de tiempo.
	 * @param string $hook  Gancho.
	 * @param array  $args  Argumentos.
	 * @return bool
	 */
	function wp_unschedule_event( $marca, $hook, $args = array() ) {
		hc_test_store();
		$GLOBALS['hc_test']['desprogramados'][] = array( 'hook' => (string) $hook, 'marca' => $marca );
		return true;
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	/**
	 * Directorio de subidas.
	 *
	 * @return array
	 */
	function wp_upload_dir() {
		hc_test_store();
		return (array) ( $GLOBALS['hc_test']['uploads'] ?? array( 'basedir' => WP_CONTENT_DIR . '/uploads' ) );
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	/**
	 * Tema activo.
	 *
	 * @param string $slug Slug.
	 * @return object
	 */
	function wp_get_theme( $slug = '' ) {
		hc_test_store();
		$nombre = (string) ( $GLOBALS['hc_test']['tema'] ?? 'Convoca' );
		unset( $slug );
		return new class( $nombre ) {
			/**
			 * Nombre del tema.
			 *
			 * @var string
			 */
			private string $nombre;

			/**
			 * Constructor.
			 *
			 * @param string $nombre Nombre.
			 */
			public function __construct( string $nombre ) {
				$this->nombre = $nombre;
			}

			/**
			 * Un campo del tema.
			 *
			 * @param string $campo Campo.
			 * @return string
			 */
			public function get( $campo ) {
				return 'Name' === $campo ? $this->nombre : '';
			}
		};
	}
}

if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	define( 'WPMU_PLUGIN_DIR', '/tmp/wp/wp-content/mu-plugins' );
}

if ( ! function_exists( 'get_template' ) ) {
	/**
	 * Slug del tema activo.
	 *
	 * @return string
	 */
	function get_template() {
		hc_test_store();
		return (string) ( $GLOBALS['hc_test']['slug_tema'] ?? 'convoca' );
	}
}

if ( ! function_exists( 'wp_is_block_theme' ) ) {
	/**
	 * Si el tema activo es de bloques.
	 *
	 * @return bool
	 */
	function wp_is_block_theme() {
		hc_test_store();
		return (bool) ( $GLOBALS['hc_test']['tema_bloques'] ?? true );
	}
}

if ( ! function_exists( 'get_stylesheet_directory' ) ) {
	/**
	 * Directorio del tema activo.
	 *
	 * @return string
	 */
	function get_stylesheet_directory() {
		hc_test_store();
		return (string) ( $GLOBALS['hc_test']['dir_tema'] ?? WP_CONTENT_DIR . '/themes/convoca' );
	}
}

if ( ! function_exists( 'get_post_types' ) ) {
	/**
	 * Tipos de contenido registrados (los fija la prueba como objetos con sus capacidades).
	 *
	 * @param array  $args Argumentos.
	 * @param string $salida Formato de salida.
	 * @return array
	 */
	function get_post_types( $args = array(), $salida = 'names' ) {
		hc_test_store();
		unset( $args );
		$tipos = (array) ( $GLOBALS['hc_test']['post_types_objetos'] ?? array() );
		return 'objects' === $salida ? $tipos : array_keys( $tipos );
	}
}

if ( ! function_exists( 'get_users' ) ) {
	/**
	 * Usuarios que cumplen el filtro.
	 *
	 * @param array $args Argumentos.
	 * @return array
	 */
	function get_users( $args = array() ) {
		hc_test_store();
		unset( $args );
		return (array) ( $GLOBALS['hc_test']['usuarios'] ?? array() );
	}
}

if ( ! function_exists( 'map_meta_cap' ) ) {
	/**
	 * Mapa de capacidades.
	 *
	 * @param string $cap Capacidad.
	 * @param int    $id  Usuario.
	 * @return array
	 */
	function map_meta_cap( $cap, $id = 0 ) {
		hc_test_store();
		unset( $id );
		return (array) ( $GLOBALS['hc_test']['mapa_caps'][ (string) $cap ] ?? array( $cap ) );
	}
}

if ( ! function_exists( 'user_can' ) ) {
	/**
	 * ¿Puede el usuario?
	 *
	 * @param int    $id  Usuario.
	 * @param string $cap Capacidad.
	 * @return bool
	 */
	function user_can( $id, $cap ) {
		hc_test_store();
		unset( $id );
		return (bool) ( $GLOBALS['hc_test']['puede'][ (string) $cap ] ?? true );
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	/**
	 * Usuario por id.
	 *
	 * @param int $id Id.
	 * @return object|false
	 */
	function get_userdata( $id ) {
		hc_test_store();
		$usuario = $GLOBALS['hc_test']['usuarios_wp'][ (int) $id ] ?? null;
		return null === $usuario ? false : (object) $usuario;
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	/**
	 * Busca un usuario por correo entre los que YA existían antes del run.
	 *
	 * `usuarios_wp` son las cuentas creadas durante la prueba; `usuarios_previos` las que estaban en el
	 * sitio antes. La batería solo puede borrar las primeras (health-check#43).
	 *
	 * @param string $field Campo.
	 * @param mixed  $value Valor.
	 * @return object|false
	 */
	function get_user_by( $field, $value ) {
		if ( 'email' !== $field ) {
			return false;
		}
		foreach ( (array) ( $GLOBALS['hc_test']['usuarios_previos'] ?? array() ) as $usuario ) {
			if ( ( $usuario['user_email'] ?? '' ) === $value ) {
				return (object) $usuario;
			}
		}
		return false;
	}
}

if ( ! function_exists( 'wp_delete_user' ) ) {
	/**
	 * Borra un usuario (se apunta cuál).
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	function wp_delete_user( $id ) {
		hc_test_store();
		$GLOBALS['hc_test']['usuarios_borrados'][] = (int) $id;
		return true;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Error de WordPress.
	 */
	class WP_Error {

		/**
		 * Código.
		 *
		 * @var string
		 */
		private string $codigo;

		/**
		 * Mensaje.
		 *
		 * @var string
		 */
		private string $mensaje;

		/**
		 * Constructor.
		 *
		 * @param string $codigo  Código.
		 * @param string $mensaje Mensaje.
		 */
		public function __construct( $codigo = '', $mensaje = '' ) {
			$this->codigo  = (string) $codigo;
			$this->mensaje = (string) $mensaje;
		}

		/**
		 * Código del error.
		 *
		 * @return string
		 */
		public function get_error_code() {
			return $this->codigo;
		}

		/**
		 * Mensaje del error.
		 *
		 * @return string
		 */
		public function get_error_message() {
			return $this->mensaje;
		}
	}

	/**
	 * ¿Es un error de WordPress?
	 *
	 * @param mixed $cosa Cosa.
	 * @return bool
	 */
	function is_wp_error( $cosa ) {
		return $cosa instanceof WP_Error;
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Petición REST mínima: método y ruta.
	 */
	class WP_REST_Request {

		/**
		 * Método.
		 *
		 * @var string
		 */
		private string $metodo;

		/**
		 * Ruta.
		 *
		 * @var string
		 */
		private string $ruta;

		/**
		 * Constructor.
		 *
		 * @param string $metodo Método HTTP.
		 * @param string $ruta   Ruta.
		 */
		public function __construct( $metodo = 'GET', $ruta = '' ) {
			$this->metodo = (string) $metodo;
			$this->ruta   = (string) $ruta;
		}

		/**
		 * Método.
		 *
		 * @return string
		 */
		public function get_method() {
			return $this->metodo;
		}

		/**
		 * Ruta.
		 *
		 * @return string
		 */
		public function get_route() {
			return $this->ruta;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Respuesta REST mínima: el código de estado.
	 */
	class WP_REST_Response {

		/**
		 * Código.
		 *
		 * @var int
		 */
		private int $estado;

		/**
		 * Constructor.
		 *
		 * @param int $estado Código HTTP.
		 */
		public function __construct( $estado = 200 ) {
			$this->estado = (int) $estado;
		}

		/**
		 * Código.
		 *
		 * @return int
		 */
		public function get_status() {
			return $this->estado;
		}
	}
}

if ( ! function_exists( 'rest_do_request' ) ) {
	/**
	 * Despacha la petición dentro de WordPress y devuelve lo que diga `respuesta_rest`.
	 *
	 * @param WP_REST_Request $peticion Petición.
	 * @return WP_REST_Response
	 */
	function rest_do_request( $peticion ) {
		hc_test_store();
		$GLOBALS['hc_test']['rest'][] = array(
			'method' => $peticion->get_method(),
			'route'  => $peticion->get_route(),
		);

		$respuesta = $GLOBALS['hc_test']['respuesta_rest'] ?? 401;

		if ( $respuesta instanceof WP_Error ) {
			return $respuesta;
		}

		return new WP_REST_Response( (int) $respuesta );
	}
}
