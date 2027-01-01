#!/usr/bin/env python3
"""Convención común de ayuda y errores en los guardianes y scripts (health-check#89).

Casos:
  1. `-h`/`--help` sale 0 y escribe la ayuda (y en los python, argparse con descripción).
  2. Una ruta inexistente da `ERROR: …` por stderr y exit 2, nunca un traceback.
  3. Sin argumentos obligatorios, exit 2 con ERROR (no traceback).

Uso: python3 guardianes-cli_test.py
"""
from __future__ import annotations

import os
import subprocess
import sys
import tempfile

SCRIPTS = os.path.dirname(os.path.abspath(__file__))
RAIZ = os.path.dirname(SCRIPTS)
NO_EXISTE = os.path.join(tempfile.gettempdir(), "no-existe-hc-guardianes")

# (comando base, ¿acepta una ruta como último argumento?)
PY_CON_RUTA = [
    "check-stable-tag.py",
    "validate-release-zip.py",
    "check-inventory-doc.py",
    "check-assets-vivos.py",
]
PY_SIN_RUTA = ["api-extract.py", "check-api-doc.py", "check-desplegado.py", "check-smoke-releases.py"]
SHELL_CON_RUTA = ["bin/verificar-version.sh", "quality/ci-gate.sh"]


def correr(cmd: list[str], entorno: dict | None = None, cwd: str | None = None) -> subprocess.CompletedProcess:
    return subprocess.run(cmd, capture_output=True, text=True, env=entorno, cwd=cwd)


def entorno_limpio() -> dict:
    entorno = dict(os.environ)
    entorno["HOME"] = tempfile.mkdtemp(prefix="hc-cli-home-")
    for clave in ("CONVOCA_DESPLEGADO_SITIOS", "CONVOCA_DESPLEGADO_SITIOS_FILE", "CONVOCA_HYGIENE_CLIENTES",
                  "CONVOCA_HYGIENE_CLIENTES_FILE"):
        entorno.pop(clave, None)
    return entorno


def main() -> int:
    fallos = 0
    entorno = entorno_limpio()
    cwd = tempfile.mkdtemp(prefix="hc-cli-cwd-")

    def caso(nombre: str, ok: bool, detalle: str = "") -> None:
        nonlocal fallos
        print(f"{'OK  ' if ok else 'MAL '} {nombre}{': ' + detalle if detalle else ''}")
        if not ok:
            fallos += 1

    # --help de todos (python y shell)
    for script in PY_CON_RUTA + PY_SIN_RUTA:
        ruta = os.path.join(SCRIPTS, script)
        for bandera in ("--help", "-h"):
            p = correr([sys.executable, ruta, bandera], entorno, cwd)
            caso(f"{script} {bandera}", p.returncode == 0 and "usage:" in p.stdout.lower() and p.stderr == "",
                 f"rc={p.returncode} err={p.stderr.strip()[:40]}")
    ruta = os.path.join(SCRIPTS, "check-pot-al-dia.py")
    p = correr([sys.executable, ruta, "--help"], entorno, cwd)
    caso("check-pot-al-dia.py --help", p.returncode == 0 and "usage:" in p.stdout.lower(), f"rc={p.returncode}")
    for shell in SHELL_CON_RUTA:
        for bandera in ("--help", "-h"):
            p = correr(["bash", os.path.join(RAIZ, shell), bandera], entorno, cwd)
            caso(f"{shell} {bandera}", p.returncode == 0 and "Uso:" in p.stdout, f"rc={p.returncode}")
    p = correr(["bash", os.path.join(SCRIPTS, "smoke-release-plugin.sh"), "--help"], entorno, cwd)
    caso("smoke-release-plugin.sh --help", p.returncode == 0 and "Uso:" in p.stdout, f"rc={p.returncode}")

    # Ruta inexistente → ERROR por stderr y exit 2, sin traceback
    for script in PY_CON_RUTA:
        p = correr([sys.executable, os.path.join(SCRIPTS, script), NO_EXISTE], entorno, cwd)
        bien = p.returncode == 2 and "ERROR:" in p.stderr and "Traceback" not in (p.stdout + p.stderr)
        caso(f"{script} ruta inexistente", bien, f"rc={p.returncode} err={p.stderr.strip()[:50]}")
    for shell in SHELL_CON_RUTA:
        p = correr(["bash", os.path.join(RAIZ, shell), NO_EXISTE], entorno, cwd)
        bien = p.returncode == 2 and "ERROR:" in p.stderr and "Traceback" not in (p.stdout + p.stderr)
        caso(f"{shell} ruta inexistente", bien, f"rc={p.returncode} err={p.stderr.strip()[:50]}")

    p = correr(["bash", os.path.join(SCRIPTS, "smoke-release-plugin.sh")], entorno, cwd)
    caso("smoke-release-plugin.sh sin args", p.returncode == 2 and "ERROR:" in p.stderr, f"rc={p.returncode}")

    # Los que no reciben ruta por argv: configuración inexistente por entorno o argumento
    env_desplegado = dict(entorno, CONVOCA_DESPLEGADO_SITIOS_FILE=NO_EXISTE)
    p = correr([sys.executable, os.path.join(SCRIPTS, "check-desplegado.py")], env_desplegado, cwd)
    caso("check-desplegado.py config inexistente",
         p.returncode == 2 and "ERROR:" in p.stderr and "Traceback" not in p.stderr, f"rc={p.returncode}")

    env_ws = dict(entorno, WS=NO_EXISTE)
    p = correr([sys.executable, os.path.join(SCRIPTS, "check-api-doc.py")], env_ws, cwd)
    caso("check-api-doc.py WS inexistente",
         p.returncode == 2 and "ERROR:" in p.stderr and "Traceback" not in p.stderr, f"rc={p.returncode}")

    p = correr([sys.executable, os.path.join(SCRIPTS, "check-smoke-releases.py"), "--repos", NO_EXISTE], entorno, cwd)
    caso("check-smoke-releases.py --repos inexistente",
         p.returncode == 2 and "ERROR:" in p.stderr and "Traceback" not in p.stderr, f"rc={p.returncode}")

    p = correr([sys.executable, os.path.join(SCRIPTS, "api-extract.py"), "--loquesea"], entorno, cwd)
    caso("api-extract.py opción desconocida", p.returncode == 2 and "usage:" in p.stderr.lower(), f"rc={p.returncode}")

    p = correr([sys.executable, os.path.join(SCRIPTS, "check-api-doc.py"), "--loquesea"], entorno, cwd)
    caso("check-api-doc.py opción desconocida", p.returncode == 2 and "usage:" in p.stderr.lower(), f"rc={p.returncode}")

    if fallos:
        print(f"\n{fallos} caso(s) mal")
        return 1
    print("\ntodos los casos como se espera")
    return 0


if __name__ == "__main__":
    sys.exit(main())
