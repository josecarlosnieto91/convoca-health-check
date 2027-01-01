#!/usr/bin/env python3
"""Contrato de verificar-clave-gateway.sh: la batería viaja con su lib/ (health-check#79).

Con `ssh` y `scp` simulados (copian y ejecutan contra un «remoto» temporal) se comprueba que:
  1. la batería remota puede ejecutarse porque lib/cobertura.php está al lado;
  2. las cuatro medidas salen en [ok];
  3. el directorio remoto se limpia al terminar.

Si el script vuelve a subir solo health-check.php, la batería simulada responde «EJECUTOR
INCOMPLETO» como el real y las medidas salen en rojo.

Uso: python3 verificar-clave-gateway_test.py
"""
from __future__ import annotations

import os
import shutil
import stat
import subprocess
import sys
import tempfile

RAIZ = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SCRIPT = os.path.join(RAIZ, "scripts", "verificar-clave-gateway.sh")

SSH_FALSO = r"""#!/usr/bin/env bash
cmd="${@: -1}"
remoto_dir="$FAKE_REMOTE/tmp"
mkdir -p "$remoto_dir"
case "$cmd" in
  *"rm -rf /tmp/convoca-bateria && mkdir -p /tmp/convoca-bateria/lib"*)
      mkdir -p "$remoto_dir/convoca-bateria/lib" ;;
  *"eval-file /tmp/convoca-bateria/health-check.php"*)
      if [ ! -f "$remoto_dir/convoca-bateria/lib/cobertura.php" ]; then
        echo "Error: RuntimeException: EJECUTOR INCOMPLETO: falta /tmp/convoca-bateria/lib/cobertura.php"
        exit 1
      fi
      if [ "$(cat "$FAKE_REMOTE/estado" 2>/dev/null || echo buena)" = "rota" ]; then
        echo "  [FAIL] Gateway :: Clave secreta utilizable (longitud efectiva 12)"
      else
        echo "  [PASS] Gateway :: Clave secreta utilizable (longitud efectiva 32)"
      fi ;;
  *"rm -f /tmp/convoca-sonda-gateway.php"*)
      rm -rf "$remoto_dir/convoca-bateria" "$remoto_dir/convoca-sonda-gateway.php" ;;
  *convoca-sonda-gateway.php*)
      accion="${cmd##* }"
      case "$accion" in
        romper) echo rota > "$FAKE_REMOTE/estado" ;;
        restaurar|guardar) echo buena > "$FAKE_REMOTE/estado" ;;
        comprobar) echo "SÍ" ;;
      esac
      echo "  sonda: $accion" ;;
  *"echo strlen"*)
      if [ "$(cat "$FAKE_REMOTE/estado" 2>/dev/null || echo buena)" = "rota" ]; then echo 12; else echo 32; fi ;;
  *) echo "ssh inesperado: $cmd" >&2; exit 1 ;;
esac
"""

SCP_FALSO = r"""#!/usr/bin/env bash
args=()
for a in "$@"; do
  case "$a" in
    -q|-r) ;;
    *) args+=("$a") ;;
  esac
done
origen="${args[0]}"
destino="${args[1]}"
ruta="${destino#*:}"
destino_real="$FAKE_REMOTE$ruta"
if [ -d "$origen" ] || [ "${origen%/.}" != "$origen" ]; then
  mkdir -p "$destino_real"
  cp -a "$origen"/. "$destino_real"/
else
  mkdir -p "$(dirname "$destino_real")"
  cp -a "$origen" "$destino_real"
fi
"""


def main() -> int:
    base = tempfile.mkdtemp(prefix="clave-gateway-")
    shims = os.path.join(base, "bin")
    remoto = os.path.join(base, "remoto")
    os.makedirs(shims)
    os.makedirs(remoto)
    for nombre, contenido in (("ssh", SSH_FALSO), ("scp", SCP_FALSO)):
        ruta = os.path.join(shims, nombre)
        with open(ruta, "w", encoding="utf-8") as fh:
            fh.write(contenido)
        os.chmod(ruta, os.stat(ruta).st_mode | stat.S_IEXEC)

    entorno = dict(os.environ)
    entorno.update({
        "PATH": shims + ":" + entorno.get("PATH", ""),
        "FAKE_REMOTE": remoto,
        "SITIO_HOST": "servidor.example",
        "SITIO_RUTA": "/var/www/sitio.example/public",
        "SITIO_USUARIO": "http",
    })
    try:
        p = subprocess.run(["bash", SCRIPT], capture_output=True, text=True, env=entorno)
        salida = p.stdout + p.stderr
        print(salida)
        medidas_ok = salida.count("[ok]")
        bien = (
            p.returncode == 0
            and medidas_ok == 4
            and "EJECUTOR INCOMPLETO" not in salida
            and not os.path.exists(os.path.join(remoto, "tmp", "convoca-bateria"))
        )
        print(f"{'OK  ' if bien else 'MAL '} batería con lib/ y cuatro medidas en [ok]: rc={p.returncode}, [ok]={medidas_ok}")
        return 0 if bien else 1
    finally:
        shutil.rmtree(base, ignore_errors=True)


if __name__ == "__main__":
    sys.exit(main())
