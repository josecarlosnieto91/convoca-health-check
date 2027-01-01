<?php

$hc_lib = __DIR__ . '/lib/cobertura.php';
if ( ! file_exists( $hc_lib ) ) {
	// Distinguible de una caída del SITIO, que es lo que se leía antes: con `wp eval-file`, __DIR__ es el
	// directorio de evaluación (/tmp en el modo remoto), así que un ejecutor que suba solo el script deja un
	// fatal («Failed opening required /tmp/lib/cobertura.php») que parece que el sitio se ha roto (issue #16).
	//
	// Y se lanza una excepción en vez de `exit` (health-check#61): con `wp eval-file`, `exit` corta el
	// proceso de WordPress a media carga y se salta lo que otros plugins tengan pendiente al cerrar
	// —tareas diferidas, cierres de transacción—. WP-CLI captura la excepción, imprime el mensaje y
	// sale con 1, que para quien mira el resultado es lo mismo y no deja nada a medias.
	throw new RuntimeException(
		"EJECUTOR INCOMPLETO: falta {$hc_lib}\n" .
		"  El script no viaja solo: su lib/ tiene que ir al lado. Usa bin/convoca-health (sube los dos)\n" .
		'  o ejecútalo en local con --path=/ruta/al/wp.'
	);
}
require_once $hc_lib;

$hc_caps = __DIR__ . '/lib/capacidades.php';
if ( file_exists( $hc_caps ) ) {
	require_once $hc_caps;
}
/**
 * Convoca Health Check — batería de validación permanente.
 *
 * Uso:
 *   wp eval-file health-check.php --path=/ruta/al/wp
 *   wp convoca-health --format=json (si se instala como comando)
 *
 * Valida: API REST, hooks, shortcodes, CPTs, taxonomías, integraciones,
 * flujos Members→Gateway, Enroll→Gateway, Assistant, Publisher, Theme.
 * Exit code 0 = todo PASS. Exit code 1 = hay FAILs (para CI).
 *
 * Cada check se ejecuta contra la instalación real. Los datos de prueba
 * se crean y se limpian dentro del mismo check (no deja residuos).
  *
 * Licencia: GPL-2.0-or-later (ver LICENSE). Es una herramienta de desarrollo,
 * no un plugin distribuible: se ejecuta con `wp eval-file`.
 */

// ── Salida y contadores ──
$GLOBALS['hc_pass'] = 0;
$GLOBALS['hc_fail'] = 0;
$GLOBALS['hc_warn'] = 0;
$GLOBALS['hc_skip'] = 0;
$GLOBALS['hc_results'] = [];
// Modo local (CI sin demo): los checks de configuración del sitio (páginas,
// credenciales, índice, tema) pasan a WARN en vez de FAIL. La lógica
// funcional (shortcodes, CPTs, REST, rate limiter, flujos) sigue estricta.
// Se activa con variable de entorno CONVOCA_HC_LOCAL=1 o arg --local.
$GLOBALS['hc_local'] = getenv('CONVOCA_HC_LOCAL') === '1'
    || in_array('--local', $_SERVER['argv'] ?? [], true);

// URL original del sitio ANTES de reescribir direcciones: la cabecera y los detalles deben enseñar
// la dirección real (http://localhost:8080), no la reescrita para las llamadas internas (health-check#91).
$GLOBALS['hc_url_original'] = function_exists('home_url') ? (string) home_url() : '';

// En el entorno de desarrollo la direccion canonica del sitio lleva el puerto con el que
// se entra desde el anfitrion (8080), pero dentro del contenedor el sitio escucha en el 80.
// Sin esto, todas las comprobaciones HTTP fallan por la direccion y no por el codigo, que
// es justo lo contrario de lo que esta bateria debe medir. Solo en modo local.
if ($GLOBALS['hc_local'] && !function_exists('hc_reescribe_direccion')) {
    function hc_reescribe_direccion($url) {
        return str_replace('localhost:8080', 'localhost', (string) $url);
    }
    add_filter('home_url', 'hc_reescribe_direccion');
    add_filter('site_url', 'hc_reescribe_direccion');
}

/**
 * Dirección que se enseña en cabecera y detalles: la original del sitio, no la reescrita de `--local`.
 *
 * En `--local` los filtros de `home_url`/`site_url` quitan el puerto para que las llamadas internas
 * lleguen al contenedor; pero el informe tiene que decir la URL del sitio (health-check#91).
 *
 * @param string $url URL (posiblemente reescrita).
 * @return string
 */
function hc_url_mostrada($url) {
    $url      = (string) $url;
    $original = (string) ($GLOBALS['hc_url_original'] ?? '');
    if ('' === $original) {
        return $url;
    }
    $filtrada = function_exists('home_url') ? (string) home_url() : '';
    if ('' !== $filtrada && $filtrada !== $original && 0 === strpos($url, $filtrada)) {
        return $original . substr($url, strlen($filtrada));
    }
    return $url;
}

// Modo sin efectos secundarios: POR DEFECTO. NO crea miembros/posts de prueba y los
// checks de integración (Members→Gateway, Enroll→Gateway) pasan a WARN. El modo con
// efectos solo se activa con opt-in explícito (`--unsafe` o CONVOCA_HC_UNSAFE=1):
// antes se deducía de la URL e invertía el fallo, porque un sitio de producción con
// «demo.» en el host se trataba como demo y ejecutaba los flujos reales.
$GLOBALS['hc_safe'] = ! (getenv('CONVOCA_HC_UNSAFE') === '1'
    || in_array('--unsafe', $_SERVER['argv'] ?? [], true));

// El bloqueo de correo va SIEMPRE, también en el modo con efectos: es la red de
// seguridad que impide que una comprobación mande correos reales a personas reales.
add_filter('pre_wp_mail', function ($null, $atts) {
    // El destinatario se enmascara (health-check#54). Esto corre en producción y la salida del
    // health-check acaba en un log de CI, en una consola o pegada en un chat: una dirección real de
    // un socio ahí es un dato personal fuera de su sitio, y para saber **que** se bloqueó un correo
    // no hace falta saber a quién iba.
    $destinos = is_array($atts['to']) ? $atts['to'] : array((string) ($atts['to'] ?? '?'));
    $to       = implode(',', array_map('hc_enmascarar_email', $destinos));

    hc_warn('Seguridad', 'Email bloqueado', "para=$to asunto=" . substr((string) ($atts['subject'] ?? ''), 0, 40));
    return true; // wp_mail devuelve true sin enviar
}, 10, 2);

/**
 * Deja de una dirección solo lo justo para reconocerla: la primera letra y el dominio.
 *
 * `ana@asociacion.example` → `a***@asociacion.example`. El dominio se queda porque suele ser el del
 * propio sitio y es lo que dice si el correo iba a un socio o a un buzón interno.
 *
 * @param string $email Dirección.
 * @return string
 */
function hc_enmascarar_email($email) {
    $email = (string) $email;
    $arroba = strrpos($email, '@');

    if (false === $arroba || 0 === $arroba) {
        return $email;
    }

    $usuario = substr($email, 0, $arroba);
    $dominio = substr($email, $arroba + 1);

    return substr($usuario, 0, 1) . '***@' . $dominio;
}

// TLS de las llamadas HTTP internas. Se verifica POR DEFECTO: un certificado caducado o inválido
// tiene que salir en rojo, no dar un falso verde (health-check#46). En local con certificado propio
// se desactiva explícitamente con --insecure o CONVOCA_HC_INSECURE=1, y se dice en el resumen.
function hc_tls_verify(): bool {
    return ! (getenv('CONVOCA_HC_INSECURE') === '1'
        || in_array('--insecure', $_SERVER['argv'] ?? [], true));
}

/**
 * Detalle legible de una respuesta HTTP para los checks.
 *
 * Sin esto, cuando no hubo respuesta `wp_remote_retrieve_response_code()` devolvía vacío y el detalle
 * salía como «(HTTP )»: ni decía el error de transporte ni servía para diagnosticar (health-check#87).
 *
 * @param mixed $r Respuesta de wp_remote_get/post.
 * @return string «sin respuesta: <error>» o «HTTP <código>».
 */
function hc_detalle_http($r): string {
    if (is_wp_error($r)) {
        return 'sin respuesta: ' . $r->get_error_message();
    }
    return 'HTTP ' . (int) wp_remote_retrieve_response_code($r);
}

/**
 * Quita los caracteres de control de un texto antes de pintarlo.
 *
 * Esto sale por un terminal y acaba en los registros del CI (health-check#64). Un `\r` o una secuencia
 * ANSI dentro de un título de licencia o de una línea de log puede **reescribir la línea**: un `FAIL`
 * que se pinta y luego se borra deja el registro diciendo PASS. El contenido no es de fiar —viene de la
 * base de datos y de ficheros de log—, así que se limpia al imprimir, en un solo sitio.
 *
 * @param mixed $texto Texto.
 * @return string
 */
function hc_texto($texto) {
    return (string) preg_replace('/[\x00-\x08\x0A\x0B\x0C\x0D\x0E-\x1F\x7F]/', '', (string) $texto);
}

function hc_out($component, $name, $ok, $detail = '') {
    $status = $ok ? 'PASS' : 'FAIL';
    $component = hc_texto($component);
    $name      = hc_texto($name);
    $detail    = hc_texto($detail);
    echo "  [$status] $component :: $name" . ($detail ? " ($detail)" : '') . "\n";
    $GLOBALS['hc_results'][] = ['component' => $component, 'name' => $name, 'status' => $status, 'detail' => $detail];
    $ok ? $GLOBALS['hc_pass']++ : $GLOBALS['hc_fail']++;
}

// Check de configuración de sitio: en modo local, un fallo es WARN (no FAIL).
function hc_cfg($component, $name, $ok, $detail = '') {
    if (!$ok && $GLOBALS['hc_local']) {
        hc_warn($component, $name, $detail . ' [config sitio]');
        return;
    }
    hc_out($component, $name, $ok, $detail);
}

function hc_warn($component, $name, $detail = '') {
    $component = hc_texto($component);
    $name      = hc_texto($name);
    $detail    = hc_texto($detail);
    echo "  [WARN] $component :: $name" . ($detail ? " ($detail)" : '') . "\n";
    $GLOBALS['hc_results'][] = ['component' => $component, 'name' => $name, 'status' => 'WARN', 'detail' => $detail];
    $GLOBALS['hc_warn']++;
}

// No aplicable: el componente no está en este sitio, así que no se mide.
// NO es un maquillaje de FAIL: un plugin que no está instalado no puede fallar
// (medirlo daría un FAIL falso, y un FAIL falso invalida el veredicto entero).
// Los SKIP se cuentan y se listan aparte en el resumen, con su motivo.
function hc_skip($component, $name, $detail = '') {
    $component = hc_texto($component);
    $name      = hc_texto($name);
    $detail    = hc_texto($detail);
    echo "  [SKIP] $component :: $name" . ($detail ? " ($detail)" : '') . "\n";
    $GLOBALS['hc_results'][] = ['component' => $component, 'name' => $name, 'status' => 'SKIP', 'detail' => $detail];
    $GLOBALS['hc_skip']++;
}

/**
 * Resultados de la batería serializados en JSON (H-094).
 *
 * El wrapper lo pide con CONVOCA_HC_JSON_RESUMEN=1 para no tener que adivinar desde texto plano si un
 * paréntesis pertenece al nombre de la comprobación o al detalle.
 *
 * @return string
 */
function hc_resultados_json() {
    return (string) json_encode(
        [
            'checks' => array_values((array) $GLOBALS['hc_results']),
            'counts' => [
                'PASS' => (int) $GLOBALS['hc_pass'],
                'WARN' => (int) $GLOBALS['hc_warn'],
                'SKIP' => (int) $GLOBALS['hc_skip'],
                'FAIL' => (int) $GLOBALS['hc_fail'],
            ],
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
}

// ¿Está activo el plugin? Un componente cuyo plugin no está activo se salta.
function hc_plugin_active($slug) {
    if (!function_exists('is_plugin_active')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if (is_plugin_active("$slug/$slug.php")) {
        return true;
    }
    // Nombre de fichero principal distinto del slug.
    $found = glob(WP_PLUGIN_DIR . "/$slug/*.php") ?: [];
    foreach ($found as $file) {
        if (is_plugin_active("$slug/" . basename($file))) {
            return true;
        }
    }
    return false;
}

// Ejecuta un componente solo si su plugin está activo; si no, lo declara SKIP.
function hc_component($label, $slug, $fn) {
    if (!hc_plugin_active($slug)) {
        hc_section($label);
        hc_skip($label, 'Plugin no activo en este sitio', $slug);
        return;
    }
    $fn();
}

// En modo seguro: los checks que crean posts/miembros de prueba (y pueden
// disparar emails/notificaciones) se saltan. Devuelve true si hay que saltar.
function hc_skip_side_effects($component) {
    if (!$GLOBALS['hc_safe']) {
        return false;
    }
    hc_warn($component, 'Flujos con datos de prueba', 'modo safe: no se crean datos (usa la demo para validar flujos)');
    return true;
}

function hc_section($title) {
    echo "\n== $title ==\n";
}

/**
 * Comprueba si una ruta REST está protegida (401/403) y devuelve (protegida, detalle).
 *
 * En modo local no hay servidor web detrás de `home_url()`: se despacha la petición dentro de WordPress
 * (`rest_do_request`), que es donde vive el permiso de la ruta. Fuera del modo local se pregunta por HTTP y
 * se distingue un fallo de transporte (`WP_Error`) de una respuesta real sin protección.
 *
 * @param string $metodo Método HTTP (GET/POST).
 * @param string $ruta   Ruta REST, por ejemplo `/convoca/v1/admin/metrics`.
 * @return array{0:bool,1:string}
 */
function hc_rest_protegido($metodo, $ruta) {
    $metodo = strtoupper((string) $metodo);

    if ($GLOBALS['hc_local'] && function_exists('rest_do_request') && class_exists('WP_REST_Request')) {
        $respuesta = rest_do_request(new \WP_REST_Request($metodo, $ruta));

        if (is_wp_error($respuesta)) {
            return [false, 'ruta no registrada: ' . $respuesta->get_error_message()];
        }

        $code = (int) $respuesta->get_status();
        return [in_array($code, [401, 403], true), 'HTTP ' . $code . ' (interno)'];
    }

    $args = ['timeout' => 10, 'sslverify' => hc_tls_verify()];
    if ('POST' === $metodo) {
        $args['body'] = [];
        $r = wp_remote_post(home_url('/wp-json' . $ruta), $args);
    } else {
        $r = wp_remote_get(home_url('/wp-json' . $ruta), $args);
    }

    if (is_wp_error($r)) {
        return [false, 'sin respuesta: ' . $r->get_error_message()];
    }

    $code = (int) wp_remote_retrieve_response_code($r);
    return [in_array($code, [401, 403], true), 'HTTP ' . $code];
}

// Namespaces REST registrados
function hc_rest_namespaces() {
    $server = rest_get_server();
    $ns = [];
    foreach (array_keys($server->get_routes()) as $route) {
        if (preg_match('#^/(convoca[^/]*/v\d+)/#', $route, $m)) {
            $ns[$m[1]] = true;
        }
    }
    return array_keys($ns);
}

// Shortcodes registrados
function hc_shortcodes() {
    global $shortcode_tags;
    return array_keys($shortcode_tags);
}

// ── COMPONENTES ──

function hc_core() {
    hc_section('Convoca Core');
    $includes = WP_PLUGIN_DIR . '/convoca-core/includes';

    hc_out('Core', 'Archivos de admin', file_exists("$includes/admin-appearance.php"), 'admin-appearance.php');
    hc_out('Core', 'Backup', file_exists("$includes/Admin_Backup.php"), 'Admin_Backup.php');
    hc_out('Core', 'Wizard', file_exists("$includes/Admin_Setup_Wizard.php"), 'Admin_Setup_Wizard.php');
    hc_out('Core', 'Logger', class_exists('Convoca\Core\Logger'), '');
    hc_out('Core', 'Webhook_Manager', class_exists('Convoca\Core\Webhook_Manager'), '');
    hc_out('Core', 'Module_Registry', class_exists('Convoca\Core\Module_Registry'), '');
    hc_out('Core', 'License_Manager', class_exists('Convoca\Core\License_Manager'), '');

    // Rate limiter funcional. Mide el CONTRATO VIGENTE del núcleo (2.3.37): el tope que se pide es
    // el de la PERSONA, y el de la CONEXIÓN es max(5*max, max+20) — así abusar desde una IP
    // compartida no cierra la puerta a toda la sede. La llamada SIN identidad solo toca el contador
    // de conexión, así que comprobar con ella que «el 4.º se bloquea» da rojo con el limitador
    // funcionando bien: pasó el 16/10/2026 con core 2.3.39 en la demo, y el aviso hablaba de un
    // fallo del limitador que no existía.
    if (class_exists('Convoca\Core\Utils')) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        // Claves del núcleo para una acción: contador (y etiqueta) por identidad y por conexión.
        $claves = static function (string $action, string $quien = '') use ($ip): array {
            $base = array('convoca_rl_' . $action . '_ip_' . md5($ip));
            if ('' !== $quien) {
                $base[] = 'convoca_rl_' . $action . '_id_' . md5(strtolower(trim($quien)));
            }
            $todas = array();
            foreach ($base as $c) {
                $todas[] = $c;
                $todas[] = str_replace('convoca_rl_', 'convoca_rl_quien_', $c);
            }
            return $todas;
        };
        // La limpieza borra filas de `wp_options` a mano porque así las escribe el núcleo: `INSERT … ON
        // DUPLICATE KEY UPDATE` para que el contador sea atómico, sin pasar por `update_option()`.
        //
        // Lo que faltaba (health-check#50) es comprobarlo: si el DELETE falla —tabla bloqueada, permisos,
        // un `$wpdb` raro— la clave se queda y la ejecución siguiente mide un contador ya gastado. Se
        // comprueba el resultado y, si queda algo, se avisa en vez de seguir como si nada. Y el nombre
        // tiene que ser de este dominio: si alguna vez llega una clave que no empieza por `convoca_rl_`,
        // no se toca.
        $limpiar = static function (array $claves) {
            global $wpdb;
            $restos = array();
            foreach ($claves as $c) {
                if (0 !== strpos($c, 'convoca_rl_')) {
                    $restos[] = $c;
                    continue;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s", $c));
                wp_cache_delete($c, 'convoca_rate_limits');
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $c))) {
                    $restos[] = $c;
                }
            }
            if ($restos) {
                hc_warn('Core', 'No se pudo limpiar el contador del limitador', implode(', ', $restos));
            }
        };

        // 1) El contrato del núcleo tiene DOS comportamientos al agotar el cupo por persona, y hay que
        //    medir el que toca (decisión del 06/12/2026, core#111 + members#46). Medir solo uno da rojo
        //    con el limitador funcionando bien, que es lo que pasaba aquí hasta hoy.
        //
        //    · En el acceso (`$cerrar_por_identidad = true`) se cierra la cuenta: el atacante prueba
        //      contraseñas contra una cuenta concreta y la víctima es quien la tiene.
        //    · En un formulario público (`false`, el valor por defecto) **no** se cierra: el correo lo
        //      escribe cualquiera y cerrar por identidad dejaría que se bloqueara a un tercero. Se
        //      refuerza la conexión y se sigue.
        $accion  = 'hc_' . wp_generate_password(6, false);
        $quien   = 'health-' . wp_generate_password(6, false) . '@example.invalid';
        $limpiar($claves($accion, $quien));

        $acceso = array();
        for ($i = 1; $i <= 4; $i++) {
            $acceso[$i] = \Convoca\Core\Utils::check_rate_limit($accion, 3, 60, $quien, true);
        }

        hc_out(
            'Core',
            'Rate limiter cierra la cuenta en el acceso',
            $acceso[1] && $acceso[2] && $acceso[3] && !$acceso[4],
            'persona ' . implode(',', array_map(static fn($v) => $v ? 'P' : 'B', $acceso)) . ' · 3 permitidos y el 4.º no'
        );

        // 2) Formulario público: la persona **no** se cierra, pero la conexión se refuerza a
        //    max(2*3, 3+10) = 13, o sea que bloquea en la llamada 14 en vez de en la 24.
        $limpiar($claves($accion, $quien));
        $publico = array();
        for ($i = 1; $i <= 4; $i++) {
            $publico[$i] = \Convoca\Core\Utils::check_rate_limit($accion, 3, 60, $quien);
        }

        hc_out(
            'Core',
            'Rate limiter no cierra la cuenta en formulario publico',
            $publico[1] && $publico[2] && $publico[3] && $publico[4],
            'persona ' . implode(',', array_map(static fn($v) => $v ? 'P' : 'B', $publico))
                . ' · agotar el cupo refuerza la conexión, no bloquea la cuenta'
        );

        // 2) Tope por conexión: max(5*3, 3+20) = 23, o sea que el bloqueo llega en la llamada 24.
        $tope      = max(3 * 5, 3 + 20);
        $accion_ip = 'hc_' . wp_generate_password(6, false);
        $limpiar($claves($accion_ip));
        $bloqueo = null;
        for ($i = 1; $i <= $tope + 1; $i++) {
            if (!\Convoca\Core\Utils::check_rate_limit($accion_ip, 3, 60)) {
                $bloqueo = $i;
                break;
            }
        }

        // No dejar contadores ni etiquetas: el chequeo pasa cada día por esta instalación.
        $limpiar($claves($accion_ip));
        $limpiar($claves($accion, $quien));

        hc_out(
            'Core',
            'Rate limiter bloquea por conexión',
            $bloqueo === $tope + 1,
            'conexión bloquea en la ' . ($bloqueo ?? '-') . ' de ' . ($tope + 1)
        );

        // Locks
        //
        // Clave única por ejecución (health-check#49). Con `'hc_lock'` fijo, dos ejecuciones simultáneas
        // —el cron y alguien lanzándolo a mano— se peleaban por el mismo nombre: la segunda no lo
        // adquiría y daba un FAIL espurio en «Locks exclusivos». Y si `$l1` salía falso por un lock
        // residual de otra ejecución, no se liberaba nada y el problema se quedaba pegado 30 s.
        $clave_lock = 'hc_lock_' . str_replace('.', '', uniqid('', true));
        $l1         = \Convoca\Core\Utils::acquire_lock($clave_lock, 30);
        $l2         = \Convoca\Core\Utils::acquire_lock($clave_lock, 30);
        hc_out('Core', 'Locks exclusivos', $l1 && !$l2, '');
        // Liberar SIEMPRE lo que se haya adquirido: sin release, una 2a ejecución en <TTL encuentra el
        // lock residual y da falso positivo (intermitente).
        if ($l1) {
            \Convoca\Core\Utils::release_lock($clave_lock);
        }
    }

    // REST admin/metrics protegido (health-check#47, H-088).
    // Va como `hc_out` (fail, sin modo): que un sitio sea local no hace menos grave que sus métricas
    // estén en abierto. La lógica común despacha por dentro en local y distingue `WP_Error` de transporte.
    [$protegido, $detalle] = hc_rest_protegido('GET', '/convoca/v1/admin/metrics');
    hc_out('Core', 'REST /admin/metrics protegido', $protegido, $detalle);
}

function hc_members() {
    hc_section('Convoca Members');
    $dir = WP_PLUGIN_DIR . '/convoca-members';

    // CPTs
    hc_out('Members', 'CPT miembro', post_type_exists('miembro'), '');
    hc_out('Members', 'CPT convoca_documento', post_type_exists('convoca_documento'), '');
    hc_out('Members', 'Taxonomía tipo_miembro', taxonomy_exists('tipo_miembro'), '');

    // Shortcodes
    $scs = hc_shortcodes();
    foreach (['convoca_mi_area', 'convoca_mi_perfil', 'convoca_renovar', 'convoca_alta_socio', 'convoca_voluntariado'] as $sc) {
        hc_out('Members', "Shortcode $sc", in_array($sc, $scs), '');
    }

    // REST protegido (H-088): hc_out, no hc_cfg, para que un endpoint abierto no degrade a WARN en local.
    [$protegido, $detalle] = hc_rest_protegido('GET', '/convoca-members/v1/me');
    hc_out('Members', 'REST /me protegido', $protegido, $detalle);

    // Estados válidos
    if (class_exists('Convoca\Members\Estados')) {
        $states = \Convoca\Members\Estados::STATES;
        hc_out('Members', 'Estados definidos (6)', count($states) === 6, implode(',', $states));
        hc_out('Members', 'Estados sin "expirado"', !in_array('expirado', $states), '');
    }

    // Flujo: alta → edición → renovación (con plan correcto)
    if (hc_skip_side_effects('Members')) { return; }
    $member_id = wp_insert_post(['post_type' => 'miembro', 'post_status' => 'publish', 'post_title' => 'HC Member']);
    if (is_wp_error($member_id) || !$member_id) {
        hc_out('Members', 'Alta de socio', false, is_wp_error($member_id) ? $member_id->get_error_message() : 'wp_insert_post devolvió 0');
        return;
    }

    $token   = '';
    $pago_id = 0;

    // El socio, su pago y la sesión de prueba se limpian en el finally, también si un flujo lanza
    // una excepción a mitad (health-check#42).
    try {
    update_post_meta($member_id, '_convoca_email', 'hc@example.com');
    update_post_meta($member_id, '_convoca_plan', 'bronze');
    update_post_meta($member_id, '_convoca_estado_miembro', 'pendiente_pago');
    hc_out('Members', 'Alta de socio', $member_id > 0 && get_post_type($member_id) === 'miembro', "ID $member_id");

    update_post_meta($member_id, '_convoca_direccion', 'Calle HC 1');
    hc_out('Members', 'Edición dirección', get_post_meta($member_id, '_convoca_direccion', true) === 'Calle HC 1', '');

    if (class_exists('Convoca\Members\Rest_API')) {
        $token = wp_generate_password(32, false);
        set_transient('convoca_member_session_' . $token, ['id' => $member_id, 'last_renewal' => time(), 'pending_cookie' => false], DAY_IN_SECONDS);
        $_COOKIE['convoca_member_session'] = $token;
        $api = new \Convoca\Members\Rest_API();

        // Renovación
        $req = new \WP_REST_Request('POST', '/convoca-members/v1/me/renovar');
        $resp = $api->renew_membership($req);
        $data = $resp->get_data();
        hc_out('Members', 'Renovación genera payment_url', $resp->get_status() === 200 && !empty($data['payment_url']), 'HTTP ' . $resp->get_status());
        if (!empty($data['pago_id'])) {
            $pago_id = (int) $data['pago_id'];
        }

        // Baja: la máquina de estados solo permite solicitarla desde activo o suspendido.
        // El socio de prueba nace pendiente_pago para probar la renovación; para la baja se activa.
        update_post_meta($member_id, '_convoca_estado_miembro', 'activo');

        $req = new \WP_REST_Request('POST', '/convoca-members/v1/me/unsubscribe');
        $resp = $api->unsubscribe_request($req);
        hc_out('Members', 'Solicitud de baja', $resp->get_status() === 200, 'HTTP ' . $resp->get_status());
        }
    } finally {
        if ('' !== $token) {
            delete_transient('convoca_member_session_' . $token);
        }
        if ($pago_id > 0) {
            wp_delete_post($pago_id, true);
        }
        wp_delete_post($member_id, true);
    }
}

function hc_enroll() {
    hc_section('Convoca Enroll');
    $dir = WP_PLUGIN_DIR . '/convoca-enroll';

    // CPTs
    hc_out('Enroll', 'CPT actividad', post_type_exists('actividad'), '');
    hc_out('Enroll', 'CPT inscripcion', post_type_exists('inscripcion'), '');
    hc_out('Enroll', 'CPT convoca_evaluacion', post_type_exists('convoca_evaluacion'), '');

    // Shortcodes
    $scs = hc_shortcodes();
    foreach (['convoca_inscripcion_page', 'convoca_form_inscripcion', 'convoca_panel_reservas', 'convoca_evaluacion', 'convoca_actividad_meta', 'convoca_inscripcion_actual'] as $sc) {
        hc_out('Enroll', "Shortcode $sc", in_array($sc, $scs), '');
    }

    // REST público
    $r = wp_remote_get(home_url('/wp-json/convoca-enroll/v1/actividades'), ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
    hc_cfg('Enroll', 'REST /actividades público', !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200, hc_detalle_http($r));

    // Motor inscripción
    hc_out('Enroll', 'Motor_Inscripcion', class_exists('Convoca\Enroll\Motor_Inscripcion') || file_exists("$dir/includes/Motor_Inscripcion.php"), '');

    // Google Calendar / Photos
    hc_out('Enroll', 'Google_Calendar', file_exists("$dir/includes/Google_Calendar.php"), '');
    hc_out('Enroll', 'Google_Photos', file_exists("$dir/includes/Google_Photos.php"), '');

    // Cron
    $crons = _get_cron_array();
    $enroll_crons = [];
    foreach ((array)$crons as $ts => $events) {
        foreach ((array)$events as $hook => $data) {
            if (strpos($hook, 'convoca_enroll') === 0) {
                $enroll_crons[$hook] = true;
            }
        }
    }
    hc_out('Enroll', 'Cron programados', count($enroll_crons) >= 3, count($enroll_crons) . ' hooks');

    // Poster engine
    hc_out('Enroll', 'Poster engine', file_exists("$dir/media/class-poster-engine.php"), '');

    // Flujo: actividad + inscripción + JSON-LD
    if (hc_skip_side_effects('Enroll')) { return; }
    $act_id = wp_insert_post(['post_type' => 'actividad', 'post_status' => 'publish', 'post_title' => 'HC Actividad']);
    update_post_meta($act_id, '_convoca_fecha_inicio', date('Y-m-d', strtotime('+7 days')) . ' 10:00');
    update_post_meta($act_id, '_convoca_plazas_totales', 10);
    update_post_meta($act_id, '_convoca_plazas_disponibles', 10);
    update_post_meta($act_id, '_convoca_requires_payment', 1);
    hc_out('Enroll', 'Crear actividad', $act_id > 0, "ID $act_id");

    $ins_id = wp_insert_post(['post_type' => 'inscripcion', 'post_status' => 'publish', 'post_title' => 'HC Insc']);
    update_post_meta($ins_id, '_convoca_actividad_id', $act_id);
    update_post_meta($ins_id, '_convoca_estado', 'pendiente_pago');
    hc_out('Enroll', 'Inscripción creada', $ins_id > 0, "ID $ins_id");

    // JSON-LD en página de actividad y placeholders %% sin resolver.
    //
    // Un solo GET (health-check#66). Eran dos peticiones idénticas a la misma URL, una detrás de otra:
    // el doble de latencia para mirar dos cosas del mismo HTML, y dos oportunidades de que la segunda
    // falle por un timeout y el check mienta.
    $url = get_permalink($act_id);
    if ($url) {
        $html = wp_remote_get($url, ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
        $body = wp_remote_retrieve_body($html);

        hc_cfg('Enroll', 'JSON-LD Event', strpos($body, 'application/ld+json') !== false, 'ld+json');

        preg_match_all('/%%[A-Z_]+%%/', $body, $tokens);
        hc_out('Enroll', 'Sin placeholders %%', empty($tokens[0]), implode(',', array_unique($tokens[0])));
    }

    wp_delete_post($ins_id, true);
    wp_delete_post($act_id, true);
}

/**
 * Decide si la clave del Gateway es utilizable y cómo decirlo (H-096).
 *
 * Una clave `enc:` no se da por buena por el prefijo: si falta `Redsys_Client` no se puede descifrar
 * (autoload roto) y se dice; si está, se mide lo que devuelve `secret_key()`.
 *
 * @param mixed $key         Clave guardada.
 * @param bool  $clase_existe Si está cargada `\Convoca\Gateway\Redsys_Client`.
 * @param mixed $descifrada  Lo que devuelve `secret_key()`.
 * @return array{0:bool,1:string}
 */
function hc_gateway_clave_utilizable($key, $clase_existe, $descifrada) {
    $key = (string) $key;
    $efectiva = '';

    if (strpos($key, 'enc:') === 0) {
        if (!$clase_existe) {
            return [false, 'no se puede descifrar: clase Redsys_Client ausente'];
        }
        $efectiva = (string) $descifrada;
    }

    // Sin muestras de la clave (health-check#53): solo si sirve y cuánto mide.
    return [
        '' !== $efectiva,
        sprintf(
            'longitud efectiva %d%s',
            strlen($efectiva),
            $key ? ', hay una clave guardada' : ', sin guardar'
        ),
    ];
}

function hc_gateway() {
    hc_section('Convoca Gateway');
    $settings = get_option('convoca_gateway_settings', []);

    // El código de comercio no se imprime (health-check#53): identifica al comercio en Redsys y este
    // volcado acaba en los registros del CI. Se informa de si está y de cuánto mide.
    hc_cfg(
        'Gateway',
        'Merchant code',
        !empty($settings['merchant_code']),
        empty($settings['merchant_code']) ? 'sin configurar' : 'configurado, ' . strlen((string) $settings['merchant_code']) . ' caracteres'
    );
    // Entorno coherente con el SITIO, no con una preferencia fija: en la demo se
    // espera `test`, y en un sitio real `production`. Antes se
    // exigía `test` en todas partes y un sitio real en producción daba FAIL.
    $env = $settings['environment'] ?? '?';
    $es_demo = stripos((string) home_url(), 'demo.') !== false;
    $esperado = $es_demo ? 'test' : 'production';
    hc_cfg('Gateway', "Entorno coherente con el sitio (esperado: $esperado)", $env === $esperado, $env);
    // Aviso de privacidad del formulario de pago (deber de información, art. 13 RGPD). Si nadie lo ha
    // configurado, el formulario muestra un texto genérico con el nombre del sitio: cumple el expediente,
    // pero el responsable del tratamiento es de cada entidad, así que se avisa. NO es un FAIL: un sitio
    // que informa con el texto por defecto no está roto, está pendiente de revisión.
    $priv_texto = trim((string) ($settings['privacidad_texto'] ?? ''));
    $priv_url   = trim((string) ($settings['privacidad_url'] ?? ''));
    if ('' === $priv_url) {
        $priv_url = (string) get_privacy_policy_url();
    }
    if ('' === $priv_texto || '' === $priv_url) {
        hc_warn(
            'Gateway',
            'Aviso de privacidad configurado',
            '' === $priv_texto ? 'sin texto propio: se usa el de por defecto' : 'texto puesto pero sin enlace a la política'
        );
    } else {
        hc_out('Gateway', 'Aviso de privacidad configurado', true, 'texto propio + enlace');
    }

    $key = (string) ($settings['secret_key'] ?? '');
    // La clave tiene que PODER DESCIFRARSE, no solo empezar por «enc:». Antes este check miraba el
    // prefijo, así que daba PASS en la demo sobre una clave con longitud efectiva 0 —imposible de
    // descifrar, pagos bloqueados— mientras el propio plugin lo avisaba en su registro. Un check que
    // mira la FORMA y no la CAPACIDAD deja pasar justo el fallo que debería cazar: es el mismo defecto
    // que el de los números de la documentación, en otra ropa.
    //
    // Y si falta la clase `Redsys_Client` (autoload roto), una clave `enc:` NO se mide por su prefijo:
    // no se puede descifrar y eso es un fallo explícito. Va con `hc_out`, no `hc_cfg`, para que en
    // modo local tampoco se degrade a WARN (H-096).
    $clase_redsys = class_exists('\\Convoca\\Gateway\\Redsys_Client');
    $descifrada   = $clase_redsys ? (string) \Convoca\Gateway\Redsys_Client::secret_key() : '';
    [$key_ok, $key_detalle] = hc_gateway_clave_utilizable($key, $clase_redsys, $descifrada);
    hc_out('Gateway', 'Clave secreta utilizable (se descifra)', $key_ok, $key_detalle);

    $scs = hc_shortcodes();
    foreach (['convoca_pago', 'convoca_pago_ok', 'convoca_pago_ko'] as $sc) {
        hc_out('Gateway', "Shortcode $sc", in_array($sc, $scs), '');
    }

    // Webhook real
    //
    // La condición era `$code !== 404` (health-check#48), así que pasaban 500, 200 y hasta 0 (error de
    // transporte: `wp_remote_retrieve_response_code()` devuelve 0, y 0 !== 404 es `true`). Un webhook
    // roto salía verde, y uno que **acepta peticiones sin firma** también.
    //
    // Lo que se quiere saber es si existe y si exige firma, así que se mira el código de verdad:
    // 401/403 es lo correcto (rechaza una petición sin firma); 404 es que no está; 2xx es que la acepta.
    $r    = wp_remote_post(home_url('/wp-json/convoca-gateway/v1/notify'), ['timeout' => 10, 'sslverify' => hc_tls_verify(), 'body' => []]);
    $code = (int) wp_remote_retrieve_response_code($r);

    if (is_wp_error($r) || 0 === $code) {
        hc_warn('Gateway', 'Webhook /notify: no se pudo comprobar', 'sin respuesta HTTP');
    } elseif (404 === $code) {
        hc_out('Gateway', 'Webhook /notify existe', false, 'HTTP 404');
    } elseif ($code >= 200 && $code < 300) {
        hc_out('Gateway', 'Webhook /notify rechaza las peticiones sin firma', false, "HTTP $code · acepta un POST sin firma");
    } elseif ($code >= 500) {
        hc_out('Gateway', 'Webhook /notify responde', false, "HTTP $code · error del servidor");
    } else {
        // 400, 401, 403, 422: rechaza el POST sin firma. Es lo que tiene que hacer.
        hc_out('Gateway', 'Webhook /notify existe y rechaza sin firma', true, "HTTP $code");
    }

    // Páginas de retorno: se RESUELVEN como el sitio las tenga. Comprobarlas por
    // slug fijo (`/pago-ok/`) da FAIL falso en un sitio que las llama distinto,
    // y el FAIL falso es peor que no medir. Orden: ajuste del plugin →
    // página publicada con el shortcode correspondiente.
    foreach (['ok' => 'convoca_pago_ok', 'ko' => 'convoca_pago_ko'] as $tipo => $sc) {
        $page_id = 0;
        foreach ([$tipo . '_page_id', $tipo . '_page'] as $k) {
            if (!empty($settings[$k]) && is_numeric($settings[$k])) {
                $page_id = (int) $settings[$k];
                break;
            }
        }
        $url = $page_id ? get_permalink($page_id) : '';
        if (!$url) {
            $found = get_posts([
                'post_type'      => 'page',
                'post_status'    => 'publish',
                'posts_per_page' => 1,
                's'              => "[$sc]",
                'fields'         => 'ids',
            ]);
            foreach ($found as $pid) {
                $p = get_post($pid);
                if ($p && has_shortcode($p->post_content, $sc)) {
                    $url = get_permalink($pid);
                    break;
                }
            }
        }
        if (!$url) {
            hc_skip('Gateway', "Página de retorno [$sc]", 'el sitio no tiene página para este shortcode');
            continue;
        }
        $r = wp_remote_get($url, ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
        hc_cfg('Gateway', "Página de retorno [$sc]", !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200, hc_detalle_http($r) . ' ' . hc_url_mostrada($url));
    }

    // CPT pago
    hc_out('Gateway', 'CPT pago', post_type_exists('pago'), '');

    // Flujo create_payment con validaciones
    if (class_exists('Convoca\Gateway\Payment_Handler')) {
        $handler = new \Convoca\Gateway\Payment_Handler();
        $bad = $handler->create_payment(['origin' => 'members', 'origin_id' => 0, 'amount_cents' => 0]);
        hc_out('Gateway', 'Valida importe 0', is_wp_error($bad), is_wp_error($bad) ? $bad->get_error_code() : 'sin error');
        $bad2 = $handler->create_payment(['origin' => 'invalido', 'origin_id' => 1, 'amount_cents' => 100]);
        hc_out('Gateway', 'Valida origin inválido', is_wp_error($bad2), is_wp_error($bad2) ? $bad2->get_error_code() : 'sin error');
    }
}

function hc_shifts() {
    hc_section('Convoca Shifts');
    hc_out('Shifts', 'CPT centro_turno', post_type_exists('centro_turno'), '');
    hc_out('Shifts', 'Taxonomía actividad', taxonomy_exists('convoca_shifts_actividad'), '');

    $scs = hc_shortcodes();
    foreach (['convoca_calendario', 'convoca_proximos_turnos', 'convoca_resumen_turnos', 'convoca_boton_apuntarse'] as $sc) {
        hc_out('Shifts', "Shortcode $sc", in_array($sc, $scs), '');
    }

    // El rango es OBLIGATORIO desde shifts#54: sin `start`/`end` la ruta responde 400 a propósito
    // (un anónimo descargaba todo el histórico). Pedirla sin parámetros daba un rojo falso en el
    // chequeo diario de la demo; con una semana por delante se mide la consulta de verdad.
    $consulta = http_build_query(
        array(
            'start' => gmdate( 'Y-m-d' ),
            'end'   => gmdate( 'Y-m-d', strtotime( '+7 days' ) ),
        )
    );
    $r = wp_remote_get(home_url('/wp-json/convoca-shifts/v1/turnos?' . $consulta), ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
    hc_cfg('Shifts', 'REST /turnos', !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200, hc_detalle_http($r));

    hc_out('Shifts', 'duplicar_semana', file_exists(WP_PLUGIN_DIR . '/convoca-shifts/includes/cpt-turno.php'), 'cpt-turno.php');

    // Las estadísticas de voluntarios: la consulta tiene que EJECUTARSE, no solo existir.
    // Un alias usado en el SELECT sin su JOIN no da error de PHP: da error de BASE DE DATOS
    // (que con WP_DEBUG_DISPLAY en false no se pinta), la función devuelve vacío y la pantalla
    // sale sin datos. Por eso se mira $wpdb->last_error, que es lo único que lo delata.
    $fn_stats = 'Convoca\\Shifts\\convoca_shifts_preload_voluntario_stats';
    if (function_exists($fn_stats)) {
        global $wpdb;
        $previo = $wpdb->last_error;
        $wpdb->last_error = '';
        $stats = call_user_func($fn_stats);
        $err = $wpdb->last_error;
        $wpdb->last_error = $previo;
        hc_out(
            'Shifts',
            'Estadísticas de voluntarios se ejecutan (sin error de BD)',
            '' === $err,
            $err ? $err : count((array) $stats) . ' voluntario(s) con turnos'
        );
    }

    // Flujo CRUD + estados
    if (hc_skip_side_effects('Shifts')) { return; }
    $turno_id = wp_insert_post(['post_type' => 'centro_turno', 'post_status' => 'publish', 'post_title' => 'HC Turno']);
    update_post_meta($turno_id, '_fecha_inicio', date('Y-m-d', strtotime('+3 days')));
    update_post_meta($turno_id, '_estado', 'abierto_disponible');
    $ok = $turno_id > 0 && in_array(get_post_meta($turno_id, '_estado', true), ['abierto_disponible', 'abierto_ocupado', 'cerrado']);
    hc_out('Shifts', 'CRUD turno + estado válido', $ok, 'ID ' . $turno_id);
    wp_delete_post($turno_id, true);
}

function hc_publisher() {
    hc_section('Convoca Publisher');
    $dir = WP_PLUGIN_DIR . '/convoca-publisher';

    // Canales
    $channels = ['Facebook', 'LinkedIn', 'Twitter', 'TikTok', 'GoogleMyBusiness', 'Telegram', 'Mastodon'];
    $found = 0;
    foreach ($channels as $ch) {
        $file = "$dir/includes/channels/class-" . strtolower($ch) . ".php";
        if (file_exists($file)) $found++;
    }
    hc_out('Publisher', "Canales ($found/7)", $found === 7, '');

    // Prefijo coherente. Se mira el CODIGO **y los EVENTOS PROGRAMADOS**: mirar solo el
    // codigo dejaba pasar el defecto entero. Medido en la demo (auditoria a ciegas del
    // 12/10/2026): seguian programados `cp_scheduled_publish`, `cp_retry_failed_posts` y
    // `cp_retry_process`, disparandose cada pocos minutos sin hacer nada, y este check
    // decia PASS porque el prefijo viejo solo aparecia en la base, no en los ficheros.
    $pub = file_exists("$dir/includes/class-publisher.php") ? file_get_contents("$dir/includes/class-publisher.php") : '';
    hc_out('Publisher', 'Prefijo convoca_publisher_', strpos($pub, 'convoca_publisher_async_publish') !== false, 'async hook');
    hc_out('Publisher', 'Sin prefijo cp_ en el codigo', strpos($pub, 'cp_async_publish') === false, '');

    $cp_programados = [];
    foreach ((array) _get_cron_array() as $marca => $hooks) {
        foreach (array_keys((array) $hooks) as $hook) {
            if (strpos((string) $hook, 'cp_') === 0) {
                $cp_programados[] = $hook;
            }
        }
    }
    $cp_programados = array_values(array_unique($cp_programados));
    hc_out(
        'Publisher',
        'Sin eventos cp_ programados',
        empty($cp_programados),
        $cp_programados ? 'programados: ' . implode(', ', $cp_programados) : 'ninguno'
    );

    // Tabla retry
    global $wpdb;
    $table = $wpdb->prefix . 'convoca_publisher_retry_queue';
    // `_` es comodín de LIKE (health-check#51): una instalación con prefijo no estándar daba falsos
    // positivos, y el `'$table'` interpolado es el anti-patrón que el propio health-check prohíbe en
    // otros sitios. `esc_like` escapa el `_` y `prepare` pone las comillas.
    $tabla_encontrada = $wpdb->get_var(
        $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
    );

    hc_cfg('Publisher', 'Tabla retry_queue', $tabla_encontrada === $table, '');

    // REST protegido (H-088): hc_out para que un endpoint abierto no degrade a WARN en modo local.
    [$protegido, $detalle] = hc_rest_protegido('GET', '/convoca-publisher/v1/status');
    hc_out('Publisher', 'REST /status protegido', $protegido, $detalle);

    // Async al publicar (solo si auto_publish)
    if (get_option('convoca_publisher_auto_publish') && !hc_skip_side_effects('Publisher')) {
        $post_id = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'HC Publisher']);
        $scheduled = wp_next_scheduled('convoca_publisher_async_publish', [$post_id]);
        hc_out('Publisher', 'Publicación automática async', $scheduled !== false, $scheduled ? 'programado' : 'no');
        if ($scheduled) wp_unschedule_event($scheduled, 'convoca_publisher_async_publish', [$post_id]);
        wp_delete_post($post_id, true);
    } else {
        hc_warn('Publisher', 'Publicación automática', 'auto_publish desactivado (no testeado)');
    }

    // Cuenta en `observar`: publicar no llama al canal y deja fila `observado` en el historial.
    // Crea una entrada y toca la politica de cuentas, asi que solo corre fuera de modo safe.
    if (!class_exists('\\ConvocaPublisher\\Publisher') || !class_exists('\\ConvocaPublisher\\Retry') || !interface_exists('\\ConvocaPublisher\\Channels\\ChannelInterface')) {
        hc_warn('Publisher', 'Cuenta en observar', 'plugin no cargado en este contexto');
    } elseif (hc_skip_side_effects('Publisher')) {
        // El aviso de modo safe ya lo puso hc_skip_side_effects.
    } else {
        $politica_antes = get_option('convoca_publisher_account_policy', null);
        $politica_obs   = is_array($politica_antes) ? $politica_antes : [];
        $politica_obs['hc-doble'] = 'observar';
        update_option('convoca_publisher_account_policy', $politica_obs);

        $obs_post = wp_insert_post([
            'post_type'   => 'post',
            'post_status' => 'publish',
            'post_title'  => 'HC Observar',
        ]);

        $contador = new class() {
            public int $llamadas = 0;
        };
        $doble = new class($contador) implements \ConvocaPublisher\Channels\ChannelInterface {
            public function __construct(private object $contador) {}
            public function get_id(): string { return 'hc-doble'; }
            public function get_name(): string { return 'HC doble (observar)'; }
            public function is_available(): bool { return true; }
            public function publish(int $post_id, string $message, string $url, string $image_url = ''): array {
                $this->contador->llamadas++;
                return ['success' => true, 'post_id' => 'hc'];
            }
            public function get_settings_fields(): array { return []; }
            public function validate_settings(array $settings): array { return $settings; }
            public function verify_connection(): array { return ['success' => true]; }
        };

        $publisher = new \ConvocaPublisher\Publisher(['hc-doble' => $doble]);
        $publisher->publish_post((int) $obs_post);

        $tabla_obs = $wpdb->prefix . 'convoca_publisher_retry_queue';
        $filas_obs = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$tabla_obs} WHERE post_id = %d AND channel = %s AND status = %s",
            (int) $obs_post,
            'hc-doble',
            \ConvocaPublisher\Retry::STATUS_OBSERVED
        ));

        $log_obs   = (array) get_option('convoca_publisher_publish_log', []);
        $en_log    = 0;
        $limpio    = [];
        foreach ($log_obs as $fila) {
            if (is_array($fila) && 'hc-doble' === (string) ($fila['channel'] ?? '') && (int) ($fila['post_id'] ?? 0) === (int) $obs_post) {
                if (!empty($fila['observed'])) {
                    $en_log++;
                }
                continue; // Traza del check: se retira al limpiar.
            }
            $limpio[] = $fila;
        }

        hc_out('Publisher', 'Cuenta en observar no llama al canal', 0 === $contador->llamadas, 'llamadas=' . $contador->llamadas);
        hc_out('Publisher', 'Cuenta en observar deja fila observado', 1 === $filas_obs, 'filas=' . $filas_obs);
        hc_out('Publisher', 'Cuenta en observar en el historial', $en_log >= 1, 'filas=' . $en_log);

        // Limpieza: el check no deja entrada, fila, historial ni politica cambiada.
        if ($obs_post) {
            wp_clear_scheduled_hook('convoca_publisher_async_publish', [(int) $obs_post]);
            wp_delete_post((int) $obs_post, true);
        }
        $wpdb->delete($tabla_obs, [
            'post_id' => (int) $obs_post,
            'channel' => 'hc-doble',
            'status'  => \ConvocaPublisher\Retry::STATUS_OBSERVED,
        ]);
        update_option('convoca_publisher_publish_log', $limpio);
        if (null === $politica_antes) {
            delete_option('convoca_publisher_account_policy');
        } else {
            update_option('convoca_publisher_account_policy', $politica_antes);
        }
    }
}

function hc_assistant() {
    hc_section('Convoca Assistant');
    $scs = hc_shortcodes();
    hc_out('Assistant', 'Shortcode convoca_assistant', in_array('convoca_assistant', $scs), '');

    hc_out('Assistant', 'CPT convoca_faq', post_type_exists('convoca_faq'), '');
    hc_out('Assistant', 'CPT convoca_kb', post_type_exists('convoca_kb'), '');
    hc_out('Assistant', 'Taxonomía convoca_faq_cat', taxonomy_exists('convoca_faq_cat'), '');
    hc_out('Assistant', 'Taxonomía convoca_kb_cat', taxonomy_exists('convoca_kb_cat'), '');

    // Búsqueda funcional
    $r = wp_remote_post(home_url('/wp-json/convoca/v1/assistant/search'), [
        'timeout' => 15, 'sslverify' => hc_tls_verify(),
        'body' => json_encode(['query' => 'voluntariado horas']),
        'headers' => ['Content-Type' => 'application/json'],
    ]);
    $body = json_decode(wp_remote_retrieve_body($r), true);
    hc_cfg('Assistant', 'REST search 200', !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200, hc_detalle_http($r));
    hc_cfg('Assistant', 'Búsqueda devuelve resultados', !empty($body['results'] ?? []), 'results=' . count($body['results'] ?? []));

    // Índice
    $upload = wp_upload_dir();
    hc_cfg('Assistant', 'Índice JSON', file_exists($upload['basedir'] . '/convoca-assistant/index.json'), 'index.json');

    // Rebuild protegido (H-088): hc_out y despacho interno en modo local.
    [$protegido, $detalle] = hc_rest_protegido('POST', '/convoca/v1/assistant/rebuild-index');
    hc_out('Assistant', 'Rebuild protegido', $protegido, $detalle);
}

// El tema solo se mide si el sitio usa el tema Convoca. Un sitio que a propósito
// usa otro tema (una instalacion real usa `sculpt`) no puede dar FAIL por no ser el nuestro:
// lo que hay que demostrar ahí es la independencia del tema (N3.21), no la marca.
function hc_theme_component() {
    $theme = wp_get_theme();
    $slug  = function_exists('get_template') ? (string) get_template() : '';
    $es_convoca = 0 === strpos($slug, 'convoca');
    if (!$es_convoca) {
        hc_section('Convoca Theme');
        hc_skip('Theme', 'Tema activo no es Convoca: checks del tema no aplican', $theme->get('Name'));
        // Lo que SÍ se puede medir en un sitio con tema de tercero: que el sitio
        // sirva y que el contenido de los plugins se pinte con ese tema.
        $r = wp_remote_get(home_url('/'), ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
        $code = wp_remote_retrieve_response_code($r);
        $body = (string) wp_remote_retrieve_body($r);
        hc_out('Theme', 'Home 200 + HTML (tema de tercero)', $code === 200 && strpos($body, '<!DOCTYPE') !== false, "tema={$theme->get('Name')} HTTP $code");
        return;
    }
    if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
        hc_theme();
        return;
    }
    hc_theme_clasico();
}

/**
 * Comprobaciones del tema clasico `convoca-brand`: no es FSE y no tiene parts/ ni patterns/.
 */
function hc_theme_clasico() {
    hc_section('Convoca Theme (clasico)');
    $dir = get_stylesheet_directory();
    hc_out('Theme', 'Tema activo Convoca (clasico)', true, (string) get_template());
    foreach (array('style.css', 'header.php', 'footer.php', 'functions.php') as $f) {
        hc_out('Theme', "Tema clasico: {$f}", file_exists($dir . '/' . $f), $f);
    }
    $r = wp_remote_get(home_url('/'), ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
    $body = wp_remote_retrieve_body($r);
    hc_cfg('Theme', 'Home 200 + HTML', !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200 && strpos($body, '<!DOCTYPE') !== false, hc_detalle_http($r));
}

function hc_theme() {
    hc_section('Convoca Theme');
    $theme = wp_get_theme();
    hc_cfg('Theme', 'Tema activo Convoca', 0 === strpos((string) get_template(), 'convoca'), $theme->get('Name'));
    // El shortcode de dark mode se eliminó en la auditoría wp.org (convoca-theme 9019288):
    // los shortcodes son territorio de plugins. El toggle vive como bloque
    // wp:html con clase dark-mode-toggle en parts/header.html.
    $header_file = get_stylesheet_directory() . '/parts/header.html';
    $header_html = file_exists($header_file) ? (string) file_get_contents($header_file) : '';
    hc_out('Theme', 'Dark mode toggle en header (wp:html)', strpos($header_html, 'dark-mode-toggle') !== false, '');

    $patterns = is_dir(get_stylesheet_directory() . '/patterns') ? glob(get_stylesheet_directory() . '/patterns/*.php') : [];
    hc_out('Theme', 'Block patterns', count($patterns) >= 15, count($patterns));
    hc_out('Theme', 'theme.json', file_exists(get_stylesheet_directory() . '/theme.json'), '');
    hc_out('Theme', 'dark-mode.js', file_exists(get_stylesheet_directory() . '/assets/js/dark-mode.js'), '');

    // Home 200
    $r = wp_remote_get(home_url('/'), ['timeout' => 10, 'sslverify' => hc_tls_verify()]);
    $body = wp_remote_retrieve_body($r);
    hc_cfg('Theme', 'Home 200 + HTML', !is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200 && strpos($body, '<!DOCTYPE') !== false, hc_detalle_http($r));
}

/**
 * Mu-plugins: la capa que no se puede desactivar desde el panel.
 *
 * No se imprimen valores: solo presencia y capacidad.
 */
function hc_mu() {
    hc_section('Mu-plugins');
    $dir = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
    $files = is_dir($dir) ? glob($dir . '/*.php') : array();
    if (empty($files)) {
        hc_skip('Mu-plugins', 'Sin mu-plugins en este sitio', $dir);
        return;
    }

    $rotos = array();
    foreach ($files as $file) {
        try {
            token_get_all((string) file_get_contents($file), TOKEN_PARSE);
        } catch (ParseError $e) {
            $rotos[] = basename($file);
        }
    }
    // Se llama «sintaxis» y no «cargan» a propósito (health-check#63): `token_get_all( …, TOKEN_PARSE )`
    // solo detecta lo que el analizador no sabe leer. No ejecuta nada, así que no ve un `new` de una
    // clase que no existe, un método que falta ni un `Error` en el arranque. Antes el nombre prometía más
    // de lo que medía y un mu-plugin que revienta al cargar salía verde.
    hc_out('Mu-plugins', 'Sintaxis de los MU activos (no comprueba que carguen)', empty($rotos), $rotos ? implode(', ', $rotos) : count($files) . ' ficheros');

    if (file_exists($dir . '/convoca-csp-report.php')) {
        $r = wp_remote_post(home_url('/csp-report'), array(
            'timeout' => 10, 'sslverify' => hc_tls_verify(),
            'headers' => array('Content-Type' => 'application/csp-report'),
            'body' => '{}',
        ));
        $code = wp_remote_retrieve_response_code($r);
        hc_out('Mu-plugins', 'Endpoint CSP responde', in_array($code, array(200, 204), true), 'HTTP ' . $code);
    }

    if (function_exists('convoca_mailcatcher_log_file')) {
        $log = (string) convoca_mailcatcher_log_file();
        $logdir = dirname($log);

        // Comparar rutas con `strpos` a secas da dos falsos (health-check#55):
        //
        // - `realpath()` de un directorio que no existe es `false`; `strpos('', …)` da `false` y
        //   `0 !== false` es `true`, así que un directorio inexistente salía «fuera del webroot».
        // - `/var/www/html2` **contiene** el prefijo `/var/www/html`, así que un directorio fuera
        //   salía «DENTRO».
        //
        // Se resuelven las dos rutas, se descarta el caso sin resolver y se compara con el separador
        // final para que `html` no case con `html2`.
        $real_log   = realpath($logdir);
        $real_raiz  = realpath(ABSPATH);

        $fuera   = false;
        $detalle = 'no se puede resolver la ruta: ' . $logdir;

        if (false !== $real_log && false !== $real_raiz) {
            $raiz    = rtrim($real_raiz, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            $fuera   = 0 !== strpos($real_log . DIRECTORY_SEPARATOR, $raiz);
            $detalle = $fuera ? 'fuera' : 'DENTRO del webroot';
        }

        hc_out('Mu-plugins', 'Registro de correo fuera del webroot', $fuera, $detalle);

        $puede = is_dir($logdir) ? is_writable($logdir) : is_writable(dirname($logdir));
        hc_out('Mu-plugins', 'Registro de correo escribible', $puede, $puede ? 'sí' : 'no');
    }

    if (file_exists($dir . '/convoca-mailgun.php')) {
        $ok = defined('CONVOCA_MAILGUN_KEY') && '' !== (string) CONVOCA_MAILGUN_KEY
            && defined('CONVOCA_MAILGUN_DOMAIN') && '' !== (string) CONVOCA_MAILGUN_DOMAIN
            && defined('CONVOCA_MAILGUN_FROM') && '' !== (string) CONVOCA_MAILGUN_FROM;
        hc_out('Mu-plugins', 'Constantes de Mailgun completas', $ok, $ok ? 'clave, dominio y remitente' : 'falta alguna constante');
    }

    if (function_exists('has_filter') && has_filter('convoca_license_create_api_token')) {
        $token = (string) apply_filters('convoca_license_create_api_token', '');

        // El nombre decía «Token de licencia no vacío» y eso es **todo** lo que comprueba
        // (health-check#62): una cadena inventada o caducada pasaba igual. Verificarlo de verdad exige
        // llamar al servidor de licencias con credenciales, y eso no es un health check —un fallo de red
        // pintaría el sitio en rojo—. Así que el check dice lo que mide, y si la forma no cuadra se
        // avisa sin suspender.
        hc_out('Mu-plugins', 'Token de licencia configurado (sin verificar)', '' !== $token, '' !== $token ? 'presente' : 'vacío');

        if ('' !== $token && strlen($token) < 20) {
            hc_warn('Mu-plugins', 'El token de licencia parece incompleto', strlen($token) . ' caracteres');
        }
    }

    if (function_exists('has_action') && has_action('woocommerce_email_order_details')) {
        hc_out('Mu-plugins', 'Bloque de licencia en el correo', true, 'enganchado a WooCommerce');
    }
}

// ── Contratos de hooks ──
// Un nombre de hook es un contrato entre DOS ficheros: quien lo lanza y quien lo
// escucha. `Utils::do_action($nuevo, $viejo, ...)` marca $viejo como deprecado y
// avisa por PHP cada vez que queda algún oyente en el nombre viejo. Ese aviso no
// lo ve ningún lint ni ningún test de un solo plugin: hay que cruzar los dos lados.
// Aquí se deriva el mapa del propio código desplegado (no se escribe a mano, que
// se quedaría desactualizado) y se comprueba que ningún fichero de un plugin
// activo registra un oyente sobre el nombre viejo.
function hc_hooks_contratos() {
    hc_section('Contratos de hooks');

    $dirs = [];
    foreach ((array) get_option('active_plugins', []) as $plugin) {
        $slug = dirname($plugin);
        if (0 === strpos($slug, 'convoca-')) {
            $dirs[$slug] = WP_PLUGIN_DIR . '/' . $slug;
        }
    }
    if (!$dirs) {
        hc_skip('Contratos', 'Oyentes de hooks deprecados', 'sin plugins de Convoca activos');
        return;
    }

    $pares   = []; // viejo => nuevo
    $oyentes = []; // hook  => [fichero:linea]
    foreach ($dirs as $slug => $dir) {
        foreach (hc_php_files($dir) as $file) {
            $src = hc_strip_php_comments((string) file_get_contents($file));
            if (preg_match_all('/Utils::\s*do_action\(\s*\'([^\']+)\'\s*,\s*\'([^\']+)\'/', $src, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $pares[$x[2]] = $x[1];
                }
            }
            if (preg_match_all('/add_(?:action|filter)\(\s*\'([^\']+)\'/', $src, $m2, PREG_SET_ORDER)) {
                foreach ($m2 as $x) {
                    $oyentes[$x[1]][] = str_replace(WP_PLUGIN_DIR . '/', '', $file);
                }
            }
        }
    }

    if (!$pares) {
        hc_skip('Contratos', 'Oyentes de hooks deprecados', 'no se encontró ningún lanzador con nombre deprecado en este sitio');
        return;
    }

    $malos = [];
    foreach ($oyentes as $hook => $ficheros) {
        if (isset($pares[$hook])) {
            $malos[$hook] = $pares[$hook] . ' ← ' . implode(',', array_unique($ficheros));
        }
    }

    hc_out(
        'Contratos',
        'Sin oyentes internos de hooks deprecados (' . count($pares) . ' pares revisados)',
        empty($malos),
        $malos ? implode(' | ', $malos) : ''
    );
}

// Ficheros PHP de un plugin, sin vendor ni node_modules.
function hc_php_files($dir) {
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $path = $f->getPathname();
        if (substr($path, -4) !== '.php') {
            continue;
        }
        if (strpos($path, '/vendor/') !== false || strpos($path, '/node_modules/') !== false || strpos($path, '/tests/') !== false) {
            continue;
        }
        $out[] = $path;
    }
    sort($out);
    return $out;
}

// Quita comentarios del fuente antes de buscar texto: el comentario que explica
// el defecto nombra justo lo que se quiere prohibir (regla anti-trampa 7).
function hc_strip_php_comments($src) {
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
}

function hc_migrations() {
    hc_section('Migraciones');

    if ( ! class_exists( 'Convoca\\Core\\Migration_History' ) ) {
        hc_out( 'Migraciones', 'Migration_History disponible', false, 'clase no encontrada' );
        return;
    }

    $history = \Convoca\Core\Migration_History::get_all();
    $fails   = 0;
    foreach ( $history as $h ) {
        if ( ( $h['status'] ?? '' ) === 'failed' ) {
            $fails++;
        }
    }
    hc_out( 'Migraciones', 'Sin migraciones fallidas', $fails === 0, $fails ? "{$fails} fallidas" : count( $history ) . ' en historial' );

    // Mostrar últimas 3 entradas
    $recent = array_slice( $history, -3 );
    foreach ( $recent as $h ) {
        $mark = ( $h['status'] ?? '' ) === 'failed' ? '⚠️' : '✅';
        printf(
            "  %s %s %s→%s (%s)\n",
            $mark,
            hc_texto( $h['plugin'] ?? '?' ),
            hc_texto( $h['from'] ?? '?' ),
            hc_texto( $h['to'] ?? '?' ),
            hc_texto( $h['status'] ?? '?' )
        );
    }
}

/**
 * Nombres de clientes e instalaciones reales que no deben aparecer en el producto.
 *
 * Fuera del repositorio a proposito: este fichero se ejecuta EN instalaciones de cliente y el
 * repositorio es publico. Fuentes, por orden:
 *   1. CONVOCA_HYGIENE_CLIENTES (separados por comas o saltos de linea);
 *   2. CONVOCA_HYGIENE_CLIENTES_FILE;
 *   3. higiene-clientes.txt en la raiz del plugin o en el wp-content del sitio.
 * Sin lista no se vigilan nombres (y el check lo dice en su detalle, no se calla).
 *
 * @return array<int, string>
 */
function hc_clientes_prohibidos() {
    $textos = array();

    $env = getenv('CONVOCA_HYGIENE_CLIENTES');
    if (is_string($env) && '' !== trim($env)) {
        $textos[] = $env;
    }

    $rutas = array();
    $env_fich = getenv('CONVOCA_HYGIENE_CLIENTES_FILE');
    if (is_string($env_fich) && '' !== trim($env_fich)) {
        $rutas[] = $env_fich;
    }
    if (defined('WP_CONTENT_DIR')) {
        $rutas[] = WP_CONTENT_DIR . '/higiene-clientes.txt';
    }
    $rutas[] = dirname(__FILE__) . '/higiene-clientes.txt';

    foreach ($rutas as $ruta) {
        if (!is_file($ruta) || !is_readable($ruta)) {
            continue;
        }

        // Sin `@` (health-check#65): un fichero ilegible se saltaba en silencio, la lista salía vacía y
        // el check de higiene daba SKIP como si no hubiera nada que revisar. Un fichero que no se puede
        // leer es un problema que hay que ver.
        $leido = file_get_contents($ruta); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if (false === $leido) {
            hc_warn('Higiene', 'No se pudo leer la lista de clientes', $ruta);
            continue;
        }
        if ('' !== trim($leido)) {
            $textos[] = $leido;
            break;
        }
    }

    $lista = array();
    foreach ($textos as $texto) {
        foreach (preg_split('/[\r\n,]+/', $texto) as $pieza) {
            $pieza = strtolower(trim($pieza));
            if ('' !== $pieza && '#' !== $pieza[0]) {
                $lista[] = $pieza;
            }
        }
    }

    return array_values(array_unique($lista));
}

function hc_clean_code() {
    hc_section('Higiene de código');

    // Cadenas prohibidas: referencias a proyectos reales o datos de produccion
    // que no deben colarse en el codigo fuente. El check escanea los archivos
    // de los plugins (no la BD — el contenido de demo se audita aparte).
    //
    // La lista NO vive en este fichero: health-check corre EN instalaciones de cliente,
    // y llevar dentro los nombres de los otros clientes convierte al auditor en una fuga
    // (y este repositorio es publico). Se lee de las mismas fuentes que el guardian de
    // CI: variable CONVOCA_HYGIENE_CLIENTES, fichero apuntado por
    // CONVOCA_HYGIENE_CLIENTES_FILE, o higiene-clientes.txt del sitio.
    $prohibited = function_exists('hc_clientes_prohibidos') ? hc_clientes_prohibidos() : array();

    if ( empty( $prohibited ) ) {
        hc_skip( 'Higiene', 'Sin cadenas de proyectos reales', 'lista no configurada: no se ha buscado nada' );
        return;
    }

    $raiz = __DIR__;
    $dirs = array('convoca-core', 'convoca-members', 'convoca-enroll', 'convoca-gateway',
                  'convoca-shifts', 'convoca-publisher', 'convoca-assistant', 'convoca-theme',
                  $raiz, dirname( $raiz ) . '/convoca-brand', dirname( $raiz ) . '/convoca-mu-plugins');
    $found = array();
    foreach ($dirs as $dir) {
        $base = ( '/' === $dir[0] ) ? $dir : WP_PLUGIN_DIR . '/' . $dir;
        if (!is_dir($base)) {
            continue;
        }
        $no_leidos = array();
        // `SKIP_DOTS` y sin seguir enlaces simbólicos (health-check#52): un enlace a otro árbol —o a
        // `/`— metía en el barrido ficheros que no son del proyecto, y dos enlaces cruzados lo
        // hacían recorrer lo mismo dos veces.
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isDir()) {
                continue;
            }
            $ext = strtolower($file->getExtension());
            if (!in_array($ext, array('php', 'js', 'html', 'md', 'txt', 'json'), true)) {
                continue;
            }
            $path = $file->getPathname();
            // build-dir es el resultado de compilar el tema: no es codigo fuente, se regenera.
            // Directorios generados (health-check#52): `/dist/` y `/build/` salen del compilador igual
            // que `/build-dir/`, y escanearlos encuentra lo mismo dos veces y en versión minificada.
            if (strpos($path, '/vendor/') !== false || strpos($path, '/node_modules/') !== false
                || strpos($path, '/build-dir/') !== false || strpos($path, '/dist/') !== false
                || preg_match('#/build/#', $path) || strpos($path, '__pycache__') !== false
                || strpos($path, '/.git/') !== false || strpos($path, '/tests/') !== false) {
                continue;
            }
            // Los CHANGELOGs documentan el histórico real del proyecto
            // (incluidos fixes de dominios antiguos) — no son código reutilizable.
            if (basename($path) === 'CHANGELOG.md') {
                continue;
            }
            // La propia lista de términos no es código: si se escanea, se encuentra a sí misma.
            if (basename($path) === 'higiene-clientes.txt') {
                continue;
            }
            // Un fichero de más de 2 MB en el árbol de un plugin no es código fuente que alguien
            // escribió: es un volcado, un minificado o una exportación (health-check#52). Leerlo
            // entero para buscar cadenas es gastar memoria y tiempo para un resultado dudoso.
            $tamano = (int) filesize($path);

            if ($tamano > 2097152) {
                $no_leidos[] = str_replace(ABSPATH, '', $path) . ' (' . round($tamano / 1048576, 1) . ' MB, no se escanea)';
                continue;
            }

            $content = file_get_contents($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            if (false === $content) {
                // Sin `@`, y contado (health-check#65): los ficheros ilegibles se saltaban en silencio y
                // un barrido que no pudo leer medio árbol parecía un árbol limpio.
                $no_leidos[] = str_replace(ABSPATH, '', $path);
                continue;
            }
            // ORDEN IMPORTANTE: primero se quitan las lineas EXENTAS y despues los comentarios.
            // Al reves no funciona y no se nota: la marca `convoca-hygiene-ignore` vive en un
            // COMENTARIO, asi que quitar los comentarios primero la borra y la exencion no exime
            // nada. Se descubrio probandolo (hc#23): el fichero exento seguia dando FAIL.
            //
            // Las lineas marcadas no cuentan porque hay cadenas que son funcionales (un filtro de
            // dominios de correo, un alias publicado) y no decorativas. La marca exige motivo en la
            // misma linea.
            // La marca exime **solo si lleva motivo** (health-check#52). El comentario de arriba ya
            // decía «exige motivo en la misma línea», pero el código solo miraba si la cadena estaba:
            // una línea con `convoca-hygiene-ignore` a secas quedaba exenta, y eso es una puerta
            // abierta a saltarse el check sin explicar por qué. El formato es
            // `convoca-hygiene-ignore: <motivo>`.
            $escaneable = '';
            foreach (explode("\n", (string) $content) as $linea) {
                if (!preg_match('/convoca-hygiene-ignore:\s*\S/', $linea)) {
                    $escaneable .= $linea . "\n";
                }
            }
            // Y ahora si, los comentarios: quien lee codigo fuente los quita, o acaba fallando
            // contra el comentario que explica el defecto (medido: un comentario con el nombre de
            // la asociacion puso en rojo la bateria en dos sitios). En PHP se quitan con el
            // tokenizador; el resto de extensiones se escanean tal cual.
            if ($ext === 'php' && function_exists('hc_strip_php_comments')) {
                $escaneable = hc_strip_php_comments($escaneable);
            }
            foreach ($prohibited as $term) {
                // Insensible a mayusculas. Frontera «no alfanumerica», no `\b`: con `\b` no se
                // caza lo que de verdad viaja en el codigo (`_nombre_event_price`,
                // `convoca_theme_nombre_url`) porque `_` es caracter de palabra y no hay
                // frontera; y sin frontera ninguna, un nombre corto aparece por azar dentro de
                // un hash. Con letras y digitos a los lados no hay hallazgo; `_`, `-`, `{`, `/`
                // y `.` si separan.
                if (preg_match('/(?<![A-Za-z0-9])' . preg_quote($term, '/') . '(?![A-Za-z0-9])/i', $escaneable)) {
                    $found[] = str_replace(WP_PLUGIN_DIR . '/', '', $path) . " contiene '{$term}'";
                }
            }
        }
    }
    hc_out('Higiene', 'Sin cadenas de proyectos reales', empty($found), $found ? implode(' | ', array_slice($found, 0, 5)) : 'OK');

    // Ficheros que no se pudieron leer durante el barrido (health-check#65). Si son muchos, el
    // resultado del escaneo no vale: un arbol a medio leer parece un arbol limpio.
    if (!empty($no_leidos)) {
        hc_warn('Higiene', 'Ficheros que no se pudieron leer en el barrido', count($no_leidos) . ' (el escaneo no cubre esos ficheros)');
    }
}

function hc_integrations() {
    hc_section('Integraciones');
    $handler = null;
    if (class_exists('Convoca\Gateway\Payment_Handler')) {
        $handler = new \Convoca\Gateway\Payment_Handler();
    }

    // Namespaces conviven: se exigen SOLO los de los plugins que están activos.
    // Exigirlos todos daba FAIL en un sitio que legítimamente solo tiene core.
    $ns = hc_rest_namespaces();
    $mapa = [
        'convoca-core'      => 'convoca/v1',
        'convoca-members'   => 'convoca-members/v1',
        'convoca-enroll'    => 'convoca-enroll/v1',
        'convoca-gateway'   => 'convoca-gateway/v1',
        'convoca-shifts'    => 'convoca-shifts/v1',
        'convoca-publisher' => 'convoca-publisher/v1',
    ];
    $required = [];
    foreach ($mapa as $slug => $namespace) {
        if (hc_plugin_active($slug)) {
            $required[] = $namespace;
        }
    }
    $missing = array_diff($required, $ns);
    hc_cfg('Integraciones', count($required) . ' namespaces REST (de plugins activos)', empty($missing), $missing ? 'faltan: ' . implode(',', $missing) : implode(',', $ns));

    // En modo seguro (producción): los flujos que crean datos de prueba y
    // disparan notificaciones NO se ejecutan. Se validan los namespaces y se
    // marca WARN indicando que el flujo completo requiere entorno de demo.
    if ($GLOBALS['hc_safe']) {
        hc_warn('Integraciones', 'Flujos Members←Gateway / Enroll←Gateway', 'modo safe: no se crean datos de prueba (usa la demo para validar flujos)');
        return;
    }

    // Members → Gateway: pago activa membresía
    if ($handler) {
        // Si ya existía una cuenta con el correo de pruebas, no la creó este run: no se borra.
        // (health-check#43: fiarse solo del correo se llevaba por delante una cuenta real.)
        $email_prueba   = 'hc.int@example.com';
        $usuario_previo = get_user_by('email', $email_prueba);

        $member = 0;
        $act    = 0;
        $ins    = 0;
        $pagos  = [];

        // Todo lo que se crea aquí se borra en el finally, también si un flujo revienta a mitad
        // (health-check#42): antes un fatal entre la creación y el delete dejaba miembros, pagos,
        // actividades y una cuenta WP en el sitio.
        try {
            $member = wp_insert_post(['post_type' => 'miembro', 'post_status' => 'publish', 'post_title' => 'HC Int Member']);

            if (is_wp_error($member) || !$member) {
                hc_out('Integraciones', 'Members←Gateway activa membresía', false, 'no se pudo crear el miembro de prueba');
                $member = 0;
            } else {
                update_post_meta($member, '_convoca_email', $email_prueba);
                update_post_meta($member, '_convoca_plan', 'bronze');
                update_post_meta($member, '_convoca_estado_miembro', 'pendiente_pago');
                $result = $handler->create_payment(['origin' => 'members', 'origin_id' => $member, 'amount_cents' => 3000, 'concepto' => 'Cuota HC']);
                if (!is_wp_error($result) && !empty($result['pago_id'])) {
                    $pago_id = (int) $result['pago_id'];
                    $pagos[] = $pago_id;
                    // NO pre-setear _convoca_pago_id: el listener lo guarda al procesar
                    // (pre-setearlo causaría dedup falso: last_pago_id === pago_id)
                    \Convoca\Core\Utils::do_action('convoca_gateway_payment_completed', 'convoca_payment_completed', $pago_id, 'members', (int) $member, ['method' => 'tarjeta']);
                    $estado = get_post_meta($member, '_convoca_estado_miembro', true);
                    $cuota = get_post_meta($member, '_convoca_estado_cuota', true);
                    hc_out('Integraciones', 'Members←Gateway activa membresía', $estado === 'activo' && $cuota === 'activa', "estado=$estado cuota=$cuota");
                } else {
                    hc_out('Integraciones', 'Members←Gateway activa membresía', false, is_wp_error($result) ? $result->get_error_message() : 'sin pago');
                }
            }

            // Enroll → Gateway: pago confirma inscripción
            $act = wp_insert_post(['post_type' => 'actividad', 'post_status' => 'publish', 'post_title' => 'HC Int Act']);

            if (is_wp_error($act) || !$act) {
                hc_out('Integraciones', 'Enroll←Gateway confirma inscripción', false, 'no se pudo crear la actividad de prueba');
                $act = 0;
            } else {
                update_post_meta($act, '_convoca_plazas_totales', 10);
                update_post_meta($act, '_convoca_plazas_disponibles', 10);
                $ins = wp_insert_post(['post_type' => 'inscripcion', 'post_status' => 'publish', 'post_title' => 'HC Int Ins']);

                if (is_wp_error($ins) || !$ins) {
                    hc_out('Integraciones', 'Enroll←Gateway confirma inscripción', false, 'no se pudo crear la inscripción de prueba');
                    $ins = 0;
                } else {
                    update_post_meta($ins, '_convoca_actividad_id', $act);
                    update_post_meta($ins, '_convoca_estado', 'pendiente_pago');
                    $result = $handler->create_payment(['origin' => 'enroll', 'origin_id' => $ins, 'amount_cents' => 500, 'concepto' => 'Insc HC']);
                    if (!is_wp_error($result) && !empty($result['pago_id'])) {
                        $pago_id = (int) $result['pago_id'];
                        $pagos[] = $pago_id;
                        \Convoca\Core\Utils::do_action('convoca_gateway_payment_completed', 'convoca_payment_completed', $pago_id, 'enroll', (int) $ins, ['method' => 'tarjeta']);
                        $estado = get_post_meta($ins, '_convoca_estado', true);
                        hc_out('Integraciones', 'Enroll←Gateway confirma inscripción', $estado === 'confirmada', "estado=$estado");
                    } else {
                        hc_out('Integraciones', 'Enroll←Gateway confirma inscripción', false, is_wp_error($result) ? $result->get_error_message() : 'sin pago');
                    }
                }
            }
        } finally {
            foreach ($pagos as $pago_creado) {
                wp_delete_post($pago_creado, true);
            }
            if ($ins > 0) {
                wp_delete_post($ins, true);
            }
            if ($act > 0) {
                wp_delete_post($act, true);
            }
            if ($member > 0) {
                // La cuenta WP solo se borra si la creó este run y sigue siendo la del correo de pruebas.
                $hc_user_id = (int) get_post_meta($member, '_convoca_user_id', true);
                if (!$usuario_previo && $hc_user_id > 0) {
                    $hc_user = get_userdata($hc_user_id);
                    if ($hc_user && $email_prueba === $hc_user->user_email) {
                        if (!function_exists('wp_delete_user')) {
                            require_once ABSPATH . 'wp-admin/includes/user.php';
                        }
                        wp_delete_user($hc_user_id);
                    }
                }
                wp_delete_post($member, true);
            }
        }
    }
}

// Acceso al panel: las capacidades POR ENTRADA de un tipo de contenido no pueden ser globales.
//
// Medido el 22-10-2026 en un sitio en producción: con convoca-courses 0.2.3 activo, el tipo de contenido
// declaraba 'read_post' => 'read', WordPress copiaba ese valor a $post_type_meta_caps y desde ahí
// cualquier current_user_can('read') sin id de entrada se resolvía como do_not_allow: /wp-admin
// respondía 403 a todo el mundo, administrador incluido. La batería de aquel día dio 27 PASS /
// 3 FAIL (los del gateway sin claves) y no vio nada, porque ningún check miraba el mapa de
// capacidades ni la entrada al panel. Esto cierra ese hueco.
function hc_panel() {
    hc_section('Acceso al panel');

    // 1) Ningún tipo de contenido registrado usa una capacidad global como capacidad por entrada.
    $tipos = get_post_types(array(), 'objects');
    $contaminados = hc_capacidades_contaminadas($tipos);
    hc_out('Acceso al panel', 'Ninguna capacidad por entrada es global', empty($contaminados),
        empty($contaminados)
            ? count($tipos) . ' tipos revisados'
            : 'CONTAMINA EL PANEL: ' . implode(', ', array_slice($contaminados, 0, 4)));

    // 2) El mapa de una capacidad global no está envenenado para quien administra.
    $admins = get_users(array('capability' => 'manage_options', 'number' => 1));
    if (empty($admins)) {
        hc_skip('Acceso al panel', 'Un administrador puede entrar en el panel', 'sin usuario con manage_options que medir');
        return;
    }
    $admin = $admins[0];

    $mapa_read = (array) map_meta_cap('read', $admin->ID);
    hc_out('Acceso al panel', "map_meta_cap('read') no está bloqueado", !in_array('do_not_allow', $mapa_read, true),
        implode(',', $mapa_read));

    hc_out('Acceso al panel', 'Quien administra conserva read y manage_options',
        user_can($admin->ID, 'read') && user_can($admin->ID, 'manage_options'),
        'read=' . (int) user_can($admin->ID, 'read') . ' manage_options=' . (int) user_can($admin->ID, 'manage_options'));
}

// ── MAIN ──
//
// Se salta al cargar el fichero como BIBLIOTECA (`CONVOCA_HC_LIBRARY`), que es como lo hace la suite: sin
// esto, incluir el fichero ejecuta la batería entera y termina en `exit()`, así que sus 27 funciones no se podían
// probar y el repo se había quedado midiendo solo `lib/` (78 sentencias de 1.200).
if ( ! defined( 'CONVOCA_HC_LIBRARY' ) ) {
	echo "============================================\n";
	echo "  CONVOCA HEALTH CHECK\n";
	echo "  " . hc_url_mostrada(home_url()) . "\n";
	echo "  " . date('Y-m-d H:i:s') . "\n";
	echo "============================================\n";

	$start = microtime(true);
	hc_component('Convoca Core', 'convoca-core', 'hc_core');
	hc_component('Convoca Members', 'convoca-members', 'hc_members');
	hc_component('Convoca Enroll', 'convoca-enroll', 'hc_enroll');
	hc_component('Convoca Gateway', 'convoca-gateway', 'hc_gateway');
	hc_component('Convoca Shifts', 'convoca-shifts', 'hc_shifts');
	hc_component('Convoca Publisher', 'convoca-publisher', 'hc_publisher');
	hc_component('Convoca Assistant', 'convoca-assistant', 'hc_assistant');
	hc_theme_component();
	hc_mu();

	hc_component('Migraciones', 'convoca-core', 'hc_migrations');
	hc_component('Higiene de código', 'convoca-core', 'hc_clean_code');
	hc_component('Integraciones', 'convoca-core', 'hc_integrations');
	hc_component('Acceso al panel', 'convoca-core', 'hc_panel');
	hc_hooks_contratos();

	$elapsed = round(microtime(true) - $start, 1);

	// La cobertura cuenta los WARN y los SKIP (issue #10): antes eran pass/(pass+fail), así que un sitio con
	// 7 SKIP y 1 WARN informaba «Coverage: 100%». Se enseñan los dos números, y primero el que no engaña.
	$hc_cob = hc_calcular_cobertura($GLOBALS['hc_pass'], $GLOBALS['hc_fail'], $GLOBALS['hc_warn'], $GLOBALS['hc_skip']);

	echo "\n============================================\n";
	echo "  RESUMEN: {$GLOBALS['hc_pass']} PASS / {$GLOBALS['hc_fail']} FAIL / {$GLOBALS['hc_warn']} WARN / {$GLOBALS['hc_skip']} SKIP\n";
	echo "  Cobertura: {$hc_cob['sobre_todo']}% de todo lo que había que comprobar  ({$elapsed}s)\n";
	echo "    · de lo comprobable: {$hc_cob['sobre_comprobables']}% ({$GLOBALS['hc_pass']} de {$hc_cob['comprobables']})\n";
	if (($GLOBALS['hc_warn'] + $GLOBALS['hc_skip']) > 0) {
	    echo "    · SIN comprobar: " . ($GLOBALS['hc_warn'] + $GLOBALS['hc_skip']) . " ({$GLOBALS['hc_warn']} WARN · {$GLOBALS['hc_skip']} SKIP) — no entran en la cobertura\n";
	}
	echo "============================================\n";
	if ( getenv( 'CONVOCA_HC_JSON_RESUMEN' ) === '1' ) {
		echo "\n__CONVOCA_HC_JSON__" . hc_resultados_json() . "\n";
	}

	// Exit code: 0 solo si NO hay ningún FAIL. Se sale con 1 por defecto (sin
	// depender de --exit-code ni de HC_EXIT), y eso es lo que documenta el README.
	// Un exit code que no distingue el caso bueno del malo no es un criterio.
	exit($GLOBALS['hc_fail'] > 0 ? 1 : 0);
}
