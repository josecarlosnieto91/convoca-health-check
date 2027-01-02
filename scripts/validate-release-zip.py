#!/usr/bin/env python3
"""Valida un ZIP de release antes de publicarlo.

Rechaza artefactos de sesión, pruebas, configuración local y ficheros que nadie
más puede leer. También exige LICENSE. Sale 1 y no deja pasar el paquete.
"""
import argparse
import os
import sys
import zipfile

PROHIBIDOS = {
    "auth.json", "storageState.json", ".fixture.json", "playwright-report",
    "test-results", ".phpunit.result.cache", "__pycache__", ".env", ".env.local",
    "wp-tests-config.php", ".git", ".github", "tests", "node_modules",
    # Herramientas y artefactos internos (misma lista que ARTEFACTOS del guardián
    # check-desplegado.py): si viajan en el ZIP acaban servidos en el sitio.
    ".code-review-graph", ".phpunit.cache", ".coverage-floor", ".commitlintrc.json",
    "cliff.toml", "deploy", "assets-wporg", "Makefile", ".specify", ".quality",
    ".ruff_cache", ".pytest_cache", ".mypy_cache", ".eslintcache", ".php-cs-fixer.cache",
}
OBLIGATORIOS = {"LICENSE"}


def main() -> int:
    ap = argparse.ArgumentParser(
        prog="validate-release-zip.py",
        description="Valida un ZIP de release: contenido permitido, permisos de lectura y LICENSE.",
        epilog="Sale 0 si el ZIP es publicable; 1 si lleva artefactos prohibidos, ficheros ilegibles "
               "o le falta LICENSE; 2 si la ruta no existe.",
    )
    ap.add_argument("zip", help="ruta del ZIP a validar")
    ruta = ap.parse_args().zip
    if not os.path.isfile(ruta):
        print(f"ERROR: no existe el fichero {ruta}", file=sys.stderr)
        return 2
    try:
        with zipfile.ZipFile(ruta) as zf:
            infos = zf.infolist()
    except (OSError, zipfile.BadZipFile) as exc:
        print(f"ERROR: no se pudo abrir {ruta}: {exc}", file=sys.stderr)
        return 1

    nombres = [i.filename for i in infos]
    colados = sorted(n for n in nombres
                     if any(parte in PROHIBIDOS for parte in n.split("/")[1:]))
    ilegibles = sorted(i.filename for i in infos
                       if not i.is_dir() and not ((i.external_attr >> 16) & 0o044))
    base = {n.split("/")[-1] for n in nombres}
    faltan = sorted(OBLIGATORIOS - base)

    if colados:
        print("ERROR: el ZIP lleva artefactos de desarrollo:", file=sys.stderr)
        for n in colados[:10]:
            print(f"  {n}", file=sys.stderr)
    if ilegibles:
        print("ERROR: el ZIP lleva ficheros sin permiso de lectura:", file=sys.stderr)
        for n in ilegibles[:10]:
            print(f"  {n}", file=sys.stderr)
    if faltan:
        print(f"ERROR: falta {', '.join(faltan)} en el ZIP", file=sys.stderr)
    if colados or ilegibles or faltan:
        return 1

    print(f"OK: {ruta} ({len(nombres)} entradas, sin artefactos de desarrollo)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
