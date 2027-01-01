#!/usr/bin/env python3
"""Contrato de check-assets-vivos.py: no da OK si no ha revisado ningún recurso (health-check#92).

Casos:
  1. raíz sin repos de plugins → AVISO y rc 2 (no «OK» con 0 recursos).
  2. recurso que ningún PHP menciona → HALLAZGOS y rc 2.
  3. recurso encolado por el PHP → OK y rc 0.

Uso: python3 check-assets-vivos_test.py
"""
from __future__ import annotations

import os
import shutil
import subprocess
import sys
import tempfile

GUARDIAN = os.path.join(os.path.dirname(os.path.abspath(__file__)), "check-assets-vivos.py")


def correr(raiz: str) -> tuple[int, str]:
    p = subprocess.run([sys.executable, GUARDIAN, raiz], capture_output=True, text=True)
    return p.returncode, p.stdout + p.stderr


def escribir(ruta: str, contenido: str) -> None:
    os.makedirs(os.path.dirname(ruta), exist_ok=True)
    with open(ruta, "w", encoding="utf-8") as fh:
        fh.write(contenido)


def main() -> int:
    fallos = 0

    def caso(nombre: str, ok: bool, detalle: str = "") -> None:
        nonlocal fallos
        print(f"{'OK  ' if ok else 'MAL '} {nombre}{': ' + detalle if detalle else ''}")
        if not ok:
            fallos += 1

    vacio = tempfile.mkdtemp(prefix="assets-")
    try:
        rc, out = correr(vacio)
        caso("raíz sin repos da AVISO y rc 2",
             rc == 2 and "AVISO: 0 recursos revisados" in out and "OK:" not in out, f"rc={rc}")
    finally:
        shutil.rmtree(vacio, ignore_errors=True)

    repo = tempfile.mkdtemp(prefix="assets-")
    try:
        escribir(os.path.join(repo, "convoca-core", "assets", "js", "suelto.js"), "// nadie lo encola\n")
        escribir(os.path.join(repo, "convoca-core", "convoca-core.php"), "<?php\n")
        rc, out = correr(repo)
        caso("recurso sin cargar da HALLAZGOS y rc 2",
             rc == 2 and "HALLAZGOS: 1" in out and "suelto.js" in out, f"rc={rc}")

        escribir(
            os.path.join(repo, "convoca-core", "convoca-core.php"),
            "<?php\nwp_enqueue_script( 'suelto', 'assets/js/suelto.js' );\n",
        )
        rc, out = correr(repo)
        caso("recurso encolado da OK", rc == 0 and "OK:" in out, f"rc={rc}")
    finally:
        shutil.rmtree(repo, ignore_errors=True)

    if fallos:
        print(f"\n{fallos} caso(s) mal")
        return 1
    print("\ntodos los casos como se espera")
    return 0


if __name__ == "__main__":
    sys.exit(main())
