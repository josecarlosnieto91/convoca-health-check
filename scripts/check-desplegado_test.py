#!/usr/bin/env python3
"""Contrato del guardian de lo desplegado: el parser de la salida del ssh.

Por que existe: al escribirlo, el parser daba por bueno un sitio sin comparar nada. `wp ... --format=json`
escupia sus avisos por STDOUT y, peor, la salida del plugin list no siempre acababa en salto de linea, asi
que el marcador `==TEMAS` quedaba pegado al final del array de plugins: el guardian leia los dos arrays como
uno, `json.loads` decia «Extra data», se tragaba la excepcion y publicaba «OK: 7 comparaciones» sin haber
mirado ni una version. Un guardian que no puede fallar no esta vigilando nada.

Casos:
  1. salida normal (marcadores en su linea, JSON de varias lineas)   → todo parseado
  2. marcador pegado al JSON anterior (el fallo real)                → todo parseado
  3. aviso de wp-cli antes del JSON                                  → se ignora, todo parseado
  4. avisos PHP mezclados con rutas de artefactos                    → solo las rutas
  5. sin lista de plugins                                            → vacio (y el llamador lo grita)

Uso: python3 check-desplegado_test.py
Sale 1 si algun caso no se comporta como dice el guardian.
"""
from __future__ import annotations

import importlib.util
import os
import sys

RUTA = os.path.join(os.path.dirname(os.path.abspath(__file__)), "check-desplegado.py")
spec = importlib.util.spec_from_file_location("check_desplegado", RUTA)
guardian = importlib.util.module_from_spec(spec)
spec.loader.exec_module(guardian)

PLUGINS = '[{"name":"convoca-core","status":"active","version":"2.5.50"},' \
          '{"name":"convoca-enroll","status":"active","version":"2.17.45"}]'
TEMAS = '[{"name":"convoca","status":"active","version":"2.9.58"}]'


def normal() -> str:
    return f"\n==PLUGINS\n{PLUGINS}\n\n==TEMAS\n{TEMAS}\n\n==ARTEFACTOS\n/x/plugins/convoca-core/.specify\n\n==VENDOR_TEMAS\n"


def pegado() -> str:
    # el array de plugins NO acaba en salto: el marcador se le queda pegado
    return f"==PLUGINS\n{PLUGINS}==TEMAS\n{TEMAS}\n==ARTEFACTOS\n==VENDOR_TEMAS\n"


def con_avisos() -> str:
    return (
        "==PLUGINS\n"
        "PHP Warning:  Undefined property: stdClass::$requires in phar:///wp-cli.phar on line 875\n"
        f"{PLUGINS}\n"
        "==TEMAS\n"
        "PHP Warning:  otra cosa\n"
        f"{TEMAS}\n"
        "==ARTEFACTOS\n"
        "PHP Warning:  no es una ruta\n"
        "/x/plugins/convoca-core/.specify\n"
        "/x/plugins/convoca-core/.quality\n"
        "==VENDOR_TEMAS\n"
    )


CASOS = (
    ("salida normal", normal(), 2, 1, 1),
    ("marcador pegado al JSON", pegado(), 2, 1, 0),
    ("avisos de wp-cli por STDOUT", con_avisos(), 2, 1, 2),
    ("sin lista de plugins", "==PLUGINS\n\n==TEMAS\n==ARTEFACTOS\n==VENDOR_TEMAS\n", 0, 0, 0),
)


def main() -> int:
    fallos = 0
    for nombre, salida, n_plugins, n_temas, n_artefactos in CASOS:
        plugins, temas, artefactos, vendor = guardian.parsear_salida(salida)
        bien = (len(plugins) == n_plugins and len(temas) == n_temas
                and len(artefactos) == n_artefactos and not vendor)
        if nombre == "salida normal":
            bien = bien and plugins.get("convoca-core") == "2.5.50" and temas.get("convoca") == "2.9.58"
        if nombre == "marcador pegado al JSON":
            # si el marcador se pega, lo que no puede pasar es perder el tema ni la version
            bien = bien and themes_ok(temas, plugins)
        if nombre == "avisos de wp-cli por STDOUT":
            bien = bien and not any("Warning" in a for a in artefactos)
        print(f"{'OK  ' if bien else 'FALLO'} {nombre}: {len(plugins)} plugins, {len(temas)} temas, "
              f"{len(artefactos)} artefactos")
        fallos += 0 if bien else 1

    print()
    if fallos:
        print(f"FALLAN {fallos} de {len(CASOS)} casos.")
        return 1
    print(f"RESUMEN: {len(CASOS)} casos, el parser no puede dar por bueno un sitio que no ha leido.")
    return 0


def themes_ok(temas: dict, plugins: dict) -> bool:
    return temas.get("convoca") == "2.9.58" and plugins.get("convoca-enroll") == "2.17.45"


if __name__ == "__main__":
    sys.exit(main())
