#!/usr/bin/env bash
#
# Smoke del PAQUETE PUBLICADO: instala los ZIP de release en un WordPress limpio y lo arranca de verdad.
#
# Por qué existe (lección del re-architecture de 306 commits con la app abriendo en ventana en blanco):
# los tests verdes del repositorio no prueban el artefacto que se instala. Un ZIP al que le falte un
# fichero, un `vendor/`, una ruta o una tabla puede pasar CI y romperse al instalar. Aquí se prueba
# LO QUE SE DESCARGA DEL RELEASE, no el árbol de trabajo:
#
#   1. `wp plugin install <zip> --activate` de cada paquete publicado (core primero).
#   2. Que cada plugin quede activo con la versión del tag.
#   3. La batería health-check.php --local contra esa instalación (0 FAIL).
#   4. HTTP real: portada, login, REST con los namespaces convoca y el panel de administración
#      con sesión de verdad (cookies auth + logged_in). Un fatal o una pantalla en blanco cae aquí.
#   5. El debug.log sin PHP Fatal/Parse.
#
# Uso (dentro de un entorno con WordPress ya instalado y wp-cli disponible):
#   smoke-release-plugin.sh --wp-path /tmp/wp --wp-cli /tmp/wp-cli.phar --zips /tmp/zips \
#     --expect "convoca-core=2.6.6,convoca-enroll=2.18.45" --theme-expect convoca=2.9.62 \
#     --admin-page convoca-enroll --namespace convoca-enroll/v1 --health-check /ruta/health-check
#
# Prueba en negativo (se hizo a mano al construirlo): quitando un fichero PHP del ZIP, el paso de
# instalación/activación o la petición HTTP caen con código distinto de 0. Si el script devuelve 0
# con el paquete roto, es decoración y hay que arreglarlo.
set -euo pipefail

uso() {
	cat <<'EOF'
smoke-release-plugin.sh — smoke del paquete publicado: instala los ZIP de release en un
WordPress limpio y mide activación, versión, batería, HTTP real (portada, login, REST y
panel con sesión) y debug.log.

Uso:
  smoke-release-plugin.sh --wp-path RUTA --wp-cli RUTA --zips DIR --expect slug=version,...
    [--theme-expect slug=version] [--admin-page página] [--namespace ns]
    --health-check DIR [--port 8899]

Opciones:
  --wp-path RUTA        Ruta del WordPress limpio.
  --wp-cli RUTA         Binario o .phar de WP-CLI.
  --zips DIR            Carpeta con los ZIP publicados y sus .commit.
  --expect LISTA        slug=version separados por comas.
  --theme-expect PAR    slug=version del tema (opcional).
  --admin-page PÁGINA   Pantalla de admin a comprobar (opcional).
  --namespace NS        Namespace REST convoca que debe estar registrado (opcional).
  --health-check DIR    Directorio de convoca-health-check con health-check.php y lib/.
  --port PUERTO         Puerto del servidor PHP integrado (por defecto 8899).
  -h, --help            Muestra esta ayuda.

Código de salida: 0 si el paquete publicado pasa; 1 si falla una comprobación; 2 si faltan argumentos.
EOF
}
uso_error() { echo "ERROR: $*" >&2; exit 2; }

WP_PATH=""
WP_CLI=""
ZIPS=""
EXPECT=""
THEME_EXPECT=""
ADMIN_PAGE=""
NAMESPACE=""
HEALTH_DIR=""
PORT="8899"

while [ $# -gt 0 ]; do
	case "$1" in
		-h|--help) uso; exit 0 ;;
		--wp-path) WP_PATH="${2:-}"; shift 2 ;;
		--wp-cli) WP_CLI="${2:-}"; shift 2 ;;
		--zips) ZIPS="${2:-}"; shift 2 ;;
		--expect) EXPECT="${2:-}"; shift 2 ;;
		--theme-expect) THEME_EXPECT="${2:-}"; shift 2 ;;
		--admin-page) ADMIN_PAGE="${2:-}"; shift 2 ;;
		--namespace) NAMESPACE="${2:-}"; shift 2 ;;
		--health-check) HEALTH_DIR="${2:-}"; shift 2 ;;
		--port) PORT="${2:-}"; shift 2 ;;
		*) echo "ERROR: argumento desconocido: $1" >&2; exit 2 ;;
	esac
done

fallo() { echo "  [FAIL] $*" >&2; exit 1; }
nota() { echo "  [ok] $*"; }

[ -n "$WP_PATH" ] || uso_error "falta --wp-path"
[ -n "$WP_CLI" ] || uso_error "falta --wp-cli"
[ -n "$ZIPS" ] && [ -d "$ZIPS" ] || uso_error "falta --zips (directorio de ZIPs de release)"
[ -n "$EXPECT" ] || uso_error "falta --expect (slug=version,...)"
[ -d "$HEALTH_DIR" ] || uso_error "falta --health-check (directorio de convoca-health-check)"

if [ "${WP_CLI%.phar}" != "$WP_CLI" ]; then
	wp() { php "$WP_CLI" --allow-root --path="$WP_PATH" "$@"; }
else
	wp() { "$WP_CLI" --allow-root --path="$WP_PATH" "$@"; }
fi

wp core is-installed >/dev/null 2>&1 || fallo "no hay un WordPress instalado en $WP_PATH"

# La dirección del sitio se fija aquí: en una instalación por wp-cli puede quedar con el subdirectorio
# (/wp) y entonces /wp-json/ da 404 y el panel redirige al login. Medido al construirlo.
wp option update siteurl "http://127.0.0.1:$PORT" >/dev/null
wp option update home "http://127.0.0.1:$PORT" >/dev/null
wp rewrite flush >/dev/null

DEBUG_LOG="$(wp eval 'echo defined("WP_DEBUG_LOG") ? ( is_string(WP_DEBUG_LOG) ? WP_DEBUG_LOG : WP_CONTENT_DIR . "/debug.log" ) : "";' 2>/dev/null | tr -d '\r\n')"
[ -n "$DEBUG_LOG" ] || fallo "WP_DEBUG_LOG no está definido en wp-config.php: sin log no se puede mirar el runtime"
rm -f "$DEBUG_LOG"

echo "== 1/5 Instalar los ZIP publicados =="
# Core primero: el resto lo declara en «Requires Plugins».
CORE_ZIP="$(find "$ZIPS" -maxdepth 1 -name 'convoca-core-*.zip' -print -quit)"
[ -n "$CORE_ZIP" ] || fallo "no está el ZIP de convoca-core en $ZIPS"
wp plugin install "$CORE_ZIP" --activate --force >/dev/null || fallo "no se pudo instalar/activar $(basename "$CORE_ZIP")"
echo "  [ok] plugin convoca-core instalado y activo ($(basename "$CORE_ZIP"))"

for zip in "$ZIPS"/*.zip; do
	[ "$zip" = "$CORE_ZIP" ] && continue
	base="$(basename "$zip")"
	# El tema se llama convoca-<version>.zip; los plugins, <slug>-<version>.zip.
	case "$base" in
		convoca-[0-9]*)
			wp theme install "$zip" --activate --force >/dev/null || fallo "no se pudo instalar/activar el tema $base"
			nota "tema $base instalado y activo"
			;;
		*)
			wp plugin install "$zip" --activate --force >/dev/null || fallo "no se pudo instalar/activar $base"
			nota "plugin $base instalado y activo"
			;;
	esac
done

echo "== 2/5 Versiones y estado =="
IFS=',' read -r -a esperados <<< "$EXPECT"
for par in "${esperados[@]}"; do
	[ -n "$par" ] || continue
	slug="${par%%=*}"
	ver="${par#*=}"
	if ! wp plugin is-active "$slug" >/dev/null 2>&1; then
		fallo "$slug NO ha quedado activo tras instalarlo desde el ZIP"
	fi
	real="$(wp plugin get "$slug" --field=version 2>/dev/null | tr -d '\r\n')"
	[ "$real" = "$ver" ] || fallo "$slug: el release dice $ver pero el plugin instalado declara $real"
	nota "$slug activo, versión $real"
done
if [ -n "$THEME_EXPECT" ]; then
	tslug="${THEME_EXPECT%%=*}"
	tver="${THEME_EXPECT#*=}"
	wp theme is-active "$tslug" >/dev/null 2>&1 || fallo "el tema $tslug NO está activo"
	treal="$(wp theme get "$tslug" --field=version 2>/dev/null | tr -d '\r\n')"
	[ "$treal" = "$tver" ] || fallo "tema $tslug: el release dice $tver y el instalado declara $treal"
	nota "tema $tslug activo, versión $treal"
fi

# La clave del gateway se siembra con su formato (`enc:` + encrypt_key): el check de H-096 da FAIL
# si una clave guardada no descifra, y un WordPress recién instalado no es un fallo del paquete.
if wp plugin is-active convoca-gateway >/dev/null 2>&1; then
	wp eval 'update_option("convoca_gateway_settings", array_merge((array) get_option("convoca_gateway_settings", array()), array("secret_key" => \Convoca\Gateway\Redsys_Client::encrypt_key("clave-de-prueba-no-real"))));' >/dev/null || fallo "no se pudo sembrar la clave del gateway"
fi

echo "== 3/5 Batería health-check contra el paquete instalado =="
set +e
HC_OUT="$(CONVOCA_HC_LOCAL=1 wp eval-file "$HEALTH_DIR/health-check.php" 2>&1)"
HC_EXIT=$?
set -e
RESUMEN="$(grep -m1 'RESUMEN:' <<< "$HC_OUT" || true)"
[ -n "$RESUMEN" ] || { printf '%s\n' "$HC_OUT" | tail -20 >&2; fallo "health-check.php no llegó a imprimir RESUMEN (exit $HC_EXIT)"; }
if [ "$HC_EXIT" -ne 0 ] || grep -q '\[FAIL\]' <<< "$HC_OUT"; then
	printf '%s\n' "$HC_OUT" | grep '\[FAIL\]' | head -10 >&2
	fallo "health-check con FAILs sobre el paquete publicado: $RESUMEN"
fi
nota "health-check: $RESUMEN"

echo "== 4/5 HTTP real (portada, login, REST, panel con sesión) =="
ROUTER="$(mktemp --suffix=.php)"
cat > "$ROUTER" <<PHP
<?php
\$ruta = parse_url( \$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
if ( \$ruta !== '/' && is_file( '$WP_PATH' . \$ruta ) ) {
	return false;
}
require '$WP_PATH/index.php';
PHP

php -S "127.0.0.1:$PORT" -t "$WP_PATH" "$ROUTER" >/dev/null 2>&1 &
SRV_PID=$!
limpiar() { kill "$SRV_PID" >/dev/null 2>&1 || true; rm -f "$ROUTER"; }
trap limpiar EXIT

LISTO=0
for _ in $(seq 1 60); do
	if curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/"; then LISTO=1; break; fi
	sleep 0.5
done
[ "$LISTO" = "1" ] || fallo "el servidor PHP no acepta conexiones en 127.0.0.1:$PORT"

comprobar_http() { # url esperado etiqueta cookies...
	local url="$1" esperado="$2" etiqueta="$3"; shift 3
	local cuerpo; cuerpo="$(mktemp)"
	local codigo
	codigo="$(curl -s -o "$cuerpo" -w '%{http_code}' --max-time 20 "$@" "$url" || echo 000)"
	if [ "$codigo" != "$esperado" ]; then
		echo "    cuerpo (200 primeras): $(head -c 200 "$cuerpo")" >&2
		rm -f "$cuerpo"
		fallo "$etiqueta: HTTP $codigo (esperado $esperado) en $url"
	fi
	if grep -qiE 'Fatal error|critical error|Error establishing a database' "$cuerpo"; then
		rm -f "$cuerpo"
		fallo "$etiqueta: la respuesta HTTP lleva un fatal o un error crítico"
	fi
	if [ "$(wc -c < "$cuerpo")" -lt 500 ]; then
		rm -f "$cuerpo"
		fallo "$etiqueta: respuesta demasiado corta ($(wc -c < "$cuerpo") bytes): pantalla en blanco"
	fi
	rm -f "$cuerpo"
	nota "$etiqueta: HTTP $codigo"
}

comprobar_http "http://127.0.0.1:$PORT/" 200 "portada"
comprobar_http "http://127.0.0.1:$PORT/wp-login.php" 200 "login"

REST_BODY="$(mktemp)"
REST_CODE="$(curl -s -o "$REST_BODY" -w '%{http_code}' --max-time 20 "http://127.0.0.1:$PORT/wp-json/" || echo 000)"
[ "$REST_CODE" = "200" ] || { rm -f "$REST_BODY"; fallo "REST: HTTP $REST_CODE en /wp-json/"; }
NS_ESPERADO="$NAMESPACE" php -r '
$d = json_decode( file_get_contents( $argv[1] ), true );
if ( ! is_array( $d ) || empty( $d["namespaces"] ) ) { fwrite( STDERR, "REST sin namespaces\n" ); exit( 1 ); }
$convoca = array_values( array_filter( $d["namespaces"], function ( $n ) { return strpos( $n, "convoca" ) === 0; } ) );
if ( ! $convoca ) { fwrite( STDERR, "REST sin namespaces convoca\n" ); exit( 1 ); }
$quiero = getenv( "NS_ESPERADO" );
if ( $quiero !== "" && ! in_array( $quiero, $d["namespaces"], true ) ) { fwrite( STDERR, "falta el namespace $quiero\n" ); exit( 1 ); }
echo "    namespaces convoca: " . implode( ", ", $convoca ) . "\n";
' "$REST_BODY" || { rm -f "$REST_BODY"; fallo "REST: el paquete no registra los namespaces convoca esperados"; }
rm -f "$REST_BODY"
nota "REST /wp-json/ responde con los namespaces convoca"

COOKIES="$(wp eval '$m = WP_Session_Tokens::get_instance( 1 ); $t = $m->create( time() + 3600 ); echo AUTH_COOKIE . "=" . wp_generate_auth_cookie( 1, time() + 3600, "auth", $t ) . "; " . LOGGED_IN_COOKIE . "=" . wp_generate_auth_cookie( 1, time() + 3600, "logged_in", $t );' 2>/dev/null | tr -d '\r\n')"
[ -n "$COOKIES" ] || fallo "no se pudo fabricar la sesión de administración para la prueba HTTP"
comprobar_http "http://127.0.0.1:$PORT/wp-admin/" 200 "panel" -H "Cookie: $COOKIES"
if [ -n "$ADMIN_PAGE" ]; then
	# Un plugin puede colgar su pantalla de su propio menú (admin.php?page=slug) o de un CPT
	# (edit.php?post_type=...&page=slug, como shifts). Se pasa la ruta tal cual cuando ya es una ruta.
	case "$ADMIN_PAGE" in
		edit.php*|admin.php*) ADMIN_URL="http://127.0.0.1:$PORT/wp-admin/$ADMIN_PAGE" ;;
		*) ADMIN_URL="http://127.0.0.1:$PORT/wp-admin/admin.php?page=$ADMIN_PAGE" ;;
	esac
	comprobar_http "$ADMIN_URL" 200 "página $ADMIN_PAGE" -H "Cookie: $COOKIES"
fi

echo "== 5/5 debug.log =="
if [ -f "$DEBUG_LOG" ]; then
	if grep -qE 'PHP (Fatal|Parse) error' "$DEBUG_LOG"; then
		grep -E 'PHP (Fatal|Parse) error' "$DEBUG_LOG" | tail -5 >&2
		fallo "hay PHP Fatal/Parse en el debug.log"
	fi
	# Las advertencias del comprobador de actualizaciones de WordPress.org no son del producto: en este
	# entorno la red externa está bloqueada a propósito para que la prueba sea determinista. Se cuentan
	# aparte; si aparece un PHP Warning de cualquier otro origen, se enseña.
	WARN_AVISOS="$(grep 'PHP Warning' "$DEBUG_LOG" | grep -vcE 'wp_update_plugins\(\)|wp_update_themes\(\)|wp_version_check\(\)|plugins_api\(\)' || true)"
	nota "debug.log sin fatales ni errores de sintaxis (PHP Warning ajenos a las actualizaciones: ${WARN_AVISOS})"
	if [ "${WARN_AVISOS}" -gt 0 ]; then
		grep 'PHP Warning' "$DEBUG_LOG" | grep -vE 'wp_update_plugins\(\)|wp_update_themes\(\)|wp_version_check\(\)|plugins_api\(\)' | head -5 >&2
	fi
else
	nota "debug.log no se creó (ningún error registrado)"
fi

echo "SMOKE OK: paquete publicado instalado, activo y respondiendo"
