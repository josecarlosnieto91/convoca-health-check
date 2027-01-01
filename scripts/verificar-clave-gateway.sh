#!/usr/bin/env bash
# =====================================================================================
# Verifica que el check de la clave del gateway de la batería CACE una clave indescifrable.
#
# Por qué existe: el check comprobaba que la clave empezara por «enc:» —la FORMA— y no que se
# pudiera descifrar —la CAPACIDAD—, así que daba PASS sobre una clave que deja los pagos
# bloqueados. Un verde que no mide lo que dice medir es peor que no tenerlo.
#
# No puede correr en el CI: necesita una instalación real con el gateway y su clave. Se lanza a
# mano contra el banco de pruebas, y deja los ajustes EXACTAMENTE como estaban (se comprueba por
# comparación, no se supone).
#
# Uso:
#   SITIO_HOST=servidor.example SITIO_RUTA=/var/www/sitio.example/public SITIO_USUARIO=http \
#     bash scripts/verificar-clave-gateway.sh
#
# Sale 0 si el check se comporta; 1 si no. Deja el negativo probado en cada ejecución.
# =====================================================================================
set -u

SITIO_HOST="${SITIO_HOST:-servidor.example}"
SITIO_RUTA="${SITIO_RUTA:-/var/www/sitio.example/public}"
SITIO_USUARIO="${SITIO_USUARIO:-http}"

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BATERIA="$RAIZ/health-check.php"
SONDA="$RAIZ/scripts/verificar-clave-gateway-sonda.php"
# health-check.php exige lib/cobertura.php en __DIR__: la batería se sube con su lib/ al lado,
# como hace bin/convoca-health (health-check#16, #79).
REMOTO="/tmp/convoca-bateria"
FALLOS=0

wp_remoto() { ssh -o ConnectTimeout=20 "$SITIO_HOST" "sudo -u $SITIO_USUARIO wp --path=$SITIO_RUTA $*" 2>&1; }
# La sonda exige permiso explícito (rompe la clave a propósito): se le pasa en el comando remoto.
sonda() { ssh -o ConnectTimeout=20 "$SITIO_HOST" "sudo -u $SITIO_USUARIO env CONVOCA_HC_SONDA=1 wp --path=$SITIO_RUTA eval-file /tmp/convoca-sonda-gateway.php $1" 2>&1; }
medida() { if [ "$2" = "0" ]; then printf "  [ok]    %-52s %s\n" "$1" "$3"; else printf "  [FALLO] %-52s %s\n" "$1" "$3"; FALLOS=$((FALLOS + 1)); fi; }
clave() { wp_remoto "eval-file $REMOTO/$1" | grep -i "Clave secreta utilizable"; }

limpiar() {
	# Si el proceso muere entre `romper` y `restaurar`, los pagos del sitio quedan bloqueados. La
	# restauración va en el trap, no solo al final del camino feliz (health-check#45). Es idempotente.
	ssh -o ConnectTimeout=10 "$SITIO_HOST" "sudo -u $SITIO_USUARIO env CONVOCA_HC_SONDA=1 wp --path=$SITIO_RUTA eval-file /tmp/convoca-sonda-gateway.php restaurar" >/dev/null 2>&1
	ssh -o ConnectTimeout=10 "$SITIO_HOST" "rm -f /tmp/convoca-sonda-gateway.php; rm -rf $REMOTO /tmp/convoca-sonda-*" 2>/dev/null
}
trap limpiar EXIT INT TERM

# Los ficheros tienen que llegar. Si no, los pasos se convierten en nada y el guion cantaría un
# PASS falso: es el fallo con el que tropieza cualquiera que toque esto (me pasó dos veces).
[ -f "$RAIZ/lib/cobertura.php" ] || { echo "ERROR: falta lib/cobertura.php junto a la batería." >&2; exit 1; }
ssh -o ConnectTimeout=20 "$SITIO_HOST" "rm -rf $REMOTO && mkdir -p $REMOTO/lib" || { echo "No se pudo preparar el directorio remoto."; exit 1; }
scp -q "$BATERIA" "$SITIO_HOST:$REMOTO/health-check.php" || { echo "No se pudo subir la batería."; exit 1; }
scp -q -r "$RAIZ/lib/." "$SITIO_HOST:$REMOTO/lib/" || { echo "No se pudo subir lib/."; exit 1; }
scp -q "$SONDA" "$SITIO_HOST:/tmp/convoca-sonda-gateway.php" || { echo "No se pudo subir la sonda."; exit 1; }
echo "  sonda y batería subidas con su lib/"

echo "== La batería con la clave buena =="
BUENA=$(clave health-check.php)
echo "  $BUENA"
echo "$BUENA" | grep -q '\[PASS\]' && medida "la clave buena da PASS" 0 "$(echo "$BUENA" | grep -oE 'longitud efectiva [0-9]+')" || medida "la clave buena da PASS" 1 "$BUENA"

echo "== EL NEGATIVO: clave con forma «enc:» que no se puede descifrar =="
sonda "guardar" | sed 's/^/  /'
# El negativo solo vale si la clave CAMBIA de verdad: se compara con el largo que tenía antes, sin
# umbrales inventados. Si no cambia, esto lo dice en vez de dar un verde. (Fallarlo fue mi tercer tropiezo.)
largos() { wp_remoto "eval 'echo strlen((string) ( get_option(\"convoca_gateway_settings\")[\"secret_key\"] ?? \"\" ));'" | tr -d '[:space:]'; }
LARGO_ANTES=$(largos)
sonda "romper" | sed 's/^/  /'
LARGO_ROTO=$(largos)
echo "  // la clave pasa de $LARGO_ANTES a $LARGO_ROTO caracteres"
if [ -n "$LARGO_ROTO" ] && [ "$LARGO_ROTO" != "$LARGO_ANTES" ]; then
	ROTA=$(clave health-check.php)
	echo "  $ROTA"
	echo "$ROTA" | grep -q '\[FAIL\]' && medida "la clave rota da FAIL" 0 "$(echo "$ROTA" | grep -oE 'longitud efectiva [0-9]+')" || medida "la clave rota da FAIL" 1 "$ROTA"
else
	medida "la clave rota da FAIL" 1 "la clave no cambió ($LARGO_ROTO caracteres): el negativo no se ha probado"
fi

echo "== Restauración y repetición =="
sonda "restaurar" | sed 's/^/  /'
IDENTICOS=$(sonda "comprobar")
echo "  $IDENTICOS"
echo "$IDENTICOS" | grep -q 'SÍ' && medida "los ajustes quedan idénticos a la copia" 0 "SÍ" || medida "los ajustes quedan idénticos a la copia" 1 "$IDENTICOS"
DEVUELTA=$(clave health-check.php)
echo "  $DEVUELTA"
echo "$DEVUELTA" | grep -q '\[PASS\]' && medida "vuelve a PASS tras restaurar" 0 "$(echo "$DEVUELTA" | grep -oE 'longitud efectiva [0-9]+')" || medida "vuelve a PASS tras restaurar" 1 "$DEVUELTA"

echo
[ "$FALLOS" = "0" ] && echo "Todo pasa: el check caza la clave rota y no molesta a la buena." || echo "$FALLOS medida(s) en rojo."
exit "$([ "$FALLOS" = "0" ] && echo 0 || echo 1)"
