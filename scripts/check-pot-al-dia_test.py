#!/usr/bin/env python3
"""Contrato de check-pot-al-dia.py: no da verde con rutas que no existen (health-check#86).

Casos:
  1. --help sale 0 con la ayuda.
  2. sin rutas → exit 2 y uso por stderr.
  3. ruta inexistente o fichero → ERROR por stderr y exit 2 (nunca «OK»).
  4. repo sin languages/ → SKIP explícito (no OK) y exit 0.
  5. repo con .pot al día → exit 0 y «Los .pot están al día.»
  6. repo con .pot desfasado → exit 1 y FALLO.

Uso: python3 check-pot-al-dia_test.py
"""
from __future__ import annotations

import os
import shutil
import subprocess
import sys
import tempfile

GUARDIAN = os.path.join(os.path.dirname(os.path.abspath(__file__)), "check-pot-al-dia.py")


def correr(*args: str) -> tuple[int, str, str]:
    p = subprocess.run([sys.executable, GUARDIAN, *args], capture_output=True, text=True)
    return p.returncode, p.stdout, p.stderr


def repo_con_pot(version_plugin: str, version_pot: str) -> str:
    raiz = tempfile.mkdtemp(prefix="pot-")
    with open(os.path.join(raiz, "convoca-prueba.php"), "w", encoding="utf-8") as fh:
        fh.write("<?php\n/**\n * Plugin Name: Convoca Prueba\n * Version: %s\n */\n" % version_plugin)
    os.makedirs(os.path.join(raiz, "languages"))
    with open(os.path.join(raiz, "languages", "convoca-prueba.pot"), "w", encoding="utf-8") as fh:
        fh.write(
            'msgid ""\nmsgstr ""\n'
            f'"Project-Id-Version: Convoca Prueba {version_pot}\\n"\n'
            '#: convoca-prueba.php:1\nmsgid "Hola"\nmsgstr ""\n'
        )
    return raiz


def main() -> int:
    fallos = 0

    def caso(nombre: str, ok: bool, detalle: str = "") -> None:
        nonlocal fallos
        print(f"{'OK  ' if ok else 'MAL '} {nombre}{': ' + detalle if detalle else ''}")
        if not ok:
            fallos += 1

    rc, out, err = correr("--help")
    caso("--help sale 0 con descripción", rc == 0 and "--help" in out and "Uso:" not in err, f"rc={rc}")

    rc, out, err = correr()
    caso("sin rutas sale 2 por stderr", rc == 2 and "ruta-repo" in err, f"rc={rc}")

    inexistente = os.path.join(tempfile.mkdtemp(prefix="pot-"), "no-existe")
    rc, out, err = correr(inexistente)
    caso("ruta inexistente sale 2", rc == 2 and "ERROR:" in err and "OK" not in out, f"rc={rc} err={err.strip()[:50]}")

    dir_vacio = tempfile.mkdtemp(prefix="pot-")
    fichero = os.path.join(dir_vacio, "foo.txt")
    open(fichero, "w").close()
    rc, out, err = correr(fichero)
    caso("fichero en vez de directorio sale 2", rc == 2 and "ERROR:" in err, f"rc={rc}")
    rc, out, err = correr(dir_vacio)
    caso("sin languages/ es SKIP y no OK", rc == 0 and "no aplica" in out and "OK  " not in out, f"rc={rc}")

    ok_repo = repo_con_pot("1.2.3", "1.2.3")
    try:
        rc, out, err = correr(ok_repo)
        caso("pot al día sale 0 y con tilde", rc == 0 and "Los .pot están al día." in out, f"rc={rc}")
    finally:
        shutil.rmtree(ok_repo, ignore_errors=True)

    viejo = repo_con_pot("1.2.3", "1.2.2")
    try:
        rc, out, err = correr(viejo)
        caso("pot desfasado sale 1", rc == 1 and "FALLO" in out and "1.2.3" in out, f"rc={rc}")
    finally:
        shutil.rmtree(viejo, ignore_errors=True)

    if fallos:
        print(f"\n{fallos} caso(s) mal")
        return 1
    print("\ntodos los casos como se espera")
    return 0


if __name__ == "__main__":
    sys.exit(main())
