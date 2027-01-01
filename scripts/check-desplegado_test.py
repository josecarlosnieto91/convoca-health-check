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
  6. artefactos de desarrollo: el `find` que el guardian manda por ssh tiene que encontrar los
     nombres que convoca-release excluye del paquete (#15/#31) en plugins y en temas, y solo esos
     (los `.htaccess` de endurecimiento de Apache no se marcan: criterio en la cabecera del guardian).

Sobre el 6: el fallo era que la lista `ARTEFACTOS` y el `find` de `leer_sitio()` se habian quedado
con 10 nombres viejos mientras convoca-release añadia `.code-review-graph`, `assets-wporg`, `deploy/`,
`cliff.toml`, las caches de herramienta... y la demo servia `themes/convoca/cliff.toml` con el
guardian diciendo `OK`. Por eso la prueba no mira la lista: captura el script que el guardian envia
y ejecuta su `find` de verdad contra un arbol de mentira.

Uso: python3 check-desplegado_test.py
Sale 1 si algun caso no se comporta como dice el guardian.
"""
from __future__ import annotations

import base64
import importlib.util
import json
import os
import shutil
import subprocess
import sys
import tempfile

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


def probar_config_privada() -> int:
    """Los hosts/rutas reales no viven en el repo: se cargan de configuración privada."""
    fallos = 0
    fuente = open(RUTA, encoding="utf-8").read().lower()
    # Palabras prohibidas en base64 para no volver a escribirlas en el repo público.
    prohibidos = [base64.b64decode(x).decode() for x in (
        "YW5kcm9tZWRh", "b3Jpb24tYmlvZGV2YXM=", "bHVnZw==", "YmlvZGV2YXM=", "L2RhdG9zL3d3dw==")]
    prohibidos = [t for t in prohibidos if t in fuente]
    bien = not prohibidos
    print(f"{'OK  ' if bien else 'FALLO'} sin hosts ni rutas reales en el guardián"
          + (f" (encontrado: {', '.join(prohibidos)})" if prohibidos else ""))
    fallos += 0 if bien else 1

    entorno_previo = {k: os.environ.get(k) for k in (
        "CONVOCA_DESPLEGADO_SITIOS", "CONVOCA_DESPLEGADO_SITIOS_FILE")}
    try:
        for k in entorno_previo:
            os.environ.pop(k, None)
        os.environ["HOME"] = tempfile.mkdtemp()
        cwd_previo = os.getcwd()
        os.chdir("/")
        try:
            vacios = guardian.cargar_sitios(tempfile.mkdtemp()) if hasattr(guardian, "cargar_sitios") else None
        finally:
            os.chdir(cwd_previo)
        configurados = None
        if hasattr(guardian, "cargar_sitios"):
            os.environ["CONVOCA_DESPLEGADO_SITIOS"] = json.dumps(
                {"demo": ["servidor.example", "/ruta/al/wp", "http"]}
            )
            configurados = guardian.cargar_sitios(tempfile.mkdtemp())
        bien = (vacios == {} and configurados == {
            "demo": ("servidor.example", "/ruta/al/wp", "http")})
        print(f"{'OK  ' if bien else 'FALLO'} sitios desde configuración privada")
        fallos += 0 if bien else 1
    finally:
        for k, v in entorno_previo.items():
            if v is None:
                os.environ.pop(k, None)
            else:
                os.environ[k] = v
    return fallos


def probar_api_por_configuracion() -> int:
    """La API se compara por configuración (`api: true`), no solo por la clave «tienda» (health-check#81)."""
    fallos = 0
    con = guardian._normalizar_sitios({"sede": {"host": "h", "ruta": "/r", "usuario": "u", "api": True}})
    sin = guardian._normalizar_sitios({"sede": ["h", "/r", "u"]})
    clasico = guardian._normalizar_sitios({"tienda": ["h", "/r", "u"]})
    bien = (guardian.sitios_con_api(con) == ["sede"]
            and guardian.sitios_con_api(sin) == []
            and guardian.sitios_con_api(clasico) == ["tienda"])
    print(f"{'OK  ' if bien else 'FALLO'} API por configuración: renombrar la clave no apaga la comprobación en silencio")
    fallos += 0 if bien else 1

    import hashlib
    import io
    import contextlib
    import shutil
    originales = {k: getattr(guardian, k) for k in ("leer_sitio", "version_publicada", "md5_remoto", "md5_local")}
    argv_previo = sys.argv[:]
    env_previo = {k: os.environ.get(k) for k in ("CONVOCA_DESPLEGADO_SITIOS", "CONVOCA_DESPLEGADO_SITIOS_FILE", "HOME")}
    home = tempfile.mkdtemp(prefix="hc-api-")
    try:
        for repo_rel, _srv in guardian.API_FICHEROS:
            ruta = os.path.join(home, "repos", guardian.API_REPO, repo_rel)
            os.makedirs(os.path.dirname(ruta), exist_ok=True)
            with open(ruta, "w", encoding="utf-8") as fh:
                fh.write("contenido\n")
        md5 = hashlib.md5(b"contenido\n").hexdigest()
        guardian.leer_sitio = lambda h, r, u: ({"convoca-core": "1.0"}, {}, [], [])
        guardian.version_publicada = lambda repo: "1.0" if repo == "convoca-core" else ""
        guardian.md5_remoto = lambda h, rutas: {r: md5 for r in rutas}
        guardian.md5_local = lambda r: md5
        os.environ["HOME"] = home
        os.environ.pop("CONVOCA_DESPLEGADO_SITIOS_FILE", None)
        sys.argv = ["check-desplegado.py"]

        os.environ["CONVOCA_DESPLEGADO_SITIOS"] = json.dumps({"sede": ["h", "/var/www/wp", "u"]})
        salida = io.StringIO()
        with contextlib.redirect_stdout(salida), contextlib.redirect_stderr(salida):
            rc_sin = guardian.main()
        aviso = "ningún sitio configurado sirve la API de licencias" in salida.getvalue()

        os.environ["CONVOCA_DESPLEGADO_SITIOS"] = json.dumps(
            {"sede": {"host": "h", "ruta": "/var/www/wp", "usuario": "u", "api": True}})
        salida = io.StringIO()
        with contextlib.redirect_stdout(salida), contextlib.redirect_stderr(salida):
            rc_con = guardian.main()
        comparo = "OK: 8 comparaciones" in salida.getvalue()

        bien = rc_sin == 0 and aviso and rc_con == 0 and comparo
        print(f"{'OK  ' if bien else 'FALLO'} clave renombrada: sin api avisa; con api compara (8 comparaciones)")
        fallos += 0 if bien else 1
    finally:
        for k, v in originales.items():
            setattr(guardian, k, v)
        sys.argv = argv_previo
        for k, v in env_previo.items():
            if v is None:
                os.environ.pop(k, None)
            else:
                os.environ[k] = v
        shutil.rmtree(home, ignore_errors=True)
    return fallos


# Nombres que convoca-release excluye del paquete (HARD_EXCLUDES + CACHES_HERRAMIENTA de
# pack-plugin.py y JUNK de scripts/podar-artefactos.sh, issues #15 y #31) y que el guardian tiene
# que cazar si estan servidos.
ARTEFACTOS_NUEVOS = (
    ".code-review-graph",   # herramienta interna (convoca-release #31)
    "assets-wporg",         # banners/iconos para wordpress.org (#31)
    "deploy",               # configuracion de servidor (#31)
    "cliff.toml",           # changelog de git-cliff (#15); hoy servido en themes/convoca
    ".ruff_cache",          # caches de herramienta (CACHES_HERRAMIENTA, #15 ronda 3)
    ".pytest_cache", ".mypy_cache", ".eslintcache", ".php-cs-fixer.cache",
    ".phpunit.cache", ".phpunit.result.cache", ".coverage-floor", ".commitlintrc.json",
    "Makefile", "__pycache__", ".fixture.json",
)
# los 10 que ya estaban: al ampliar la lista no se puede perder ninguno
ARTEFACTOS_VIEJOS = (
    ".specify", ".git", "node_modules", "tests", "phpunit.xml", ".quality",
    "auth.json", "storageState.json", "playwright-report", "test-results",
)
# los que en un arbol real son directorio (find -name los caza igual, pero asi se prueba)
DIRECTORIOS = {
    ".git", "node_modules", "tests", ".quality", ".specify", "playwright-report", "test-results",
    "deploy", "assets-wporg", "__pycache__",
}
# control negativo: ficheros legitimos que no se pueden marcar. Los `.htaccess` son endurecimiento
# de Apache (los cuatro plugins lo llevan en includes/ y akismet en su raiz, medido en la demo el
# 1/1/2027): pack-plugin.py los quita del paquete, pero servidos no son artefacto de desarrollo.
LEGITIMOS = (
    ("plugins", "convoca-core", "convoca-core.php"),
    ("plugins", "convoca-core", "includes/ajustes.php"),
    ("plugins", "convoca-core", "includes/.htaccess"),
    ("plugins", "akismet", ".htaccess"),
    ("themes", "convoca", "style.css"),
    ("themes", "convoca", "functions.php"),
)


def script_que_envia_el_guardian() -> str:
    """Captura el script que leer_sitio() manda por ssh, sin salir a la red."""
    enviado = {}

    class Resultado:
        stdout = f"==PLUGINS\n{PLUGINS}\n==TEMAS\n{TEMAS}\n==ARTEFACTOS\n==VENDOR_TEMAS\n"
        stderr = ""

    def run_falso(*args, **kwargs):
        enviado["script"] = kwargs.get("input", "")
        return Resultado()

    original = guardian.subprocess.run
    guardian.subprocess.run = run_falso
    try:
        guardian.leer_sitio("servidor.example", "/ruta/al/wp", "http")
    finally:
        guardian.subprocess.run = original
    return enviado.get("script", "")


def find_de_artefactos(script: str, raiz: str) -> str:
    """El `find` de la seccion ==ARTEFACTOS del script, apuntando a `raiz` y sin sudo."""
    lineas = script.splitlines()
    ini = next(i for i, l in enumerate(lineas) if '"==ARTEFACTOS"' in l)
    fin = next(i for i, l in enumerate(lineas) if i > ini and '"==VENDOR_TEMAS"' in l)
    bloque = "\n".join(lineas[ini + 1:fin])
    return bloque.replace("sudo -n ", "").replace('"$P', f'"{raiz}')


def probar_artefactos() -> int:
    """El `find` real que manda el guardian, contra un arbol con los artefactos de #15/#31."""
    script = script_que_envia_el_guardian()
    if "==ARTEFACTOS" not in script:
        print("FALLO no se pudo capturar el script que envia el guardian")
        return 1

    raiz = tempfile.mkdtemp(prefix="hc-artefactos-")
    try:
        wc = os.path.join(raiz, "wp-content")
        esperados = set()

        def crear(tipo: str, slug: str, nombre: str) -> None:
            ruta = os.path.join(wc, tipo, slug, nombre)
            if nombre in DIRECTORIOS:
                os.makedirs(ruta, exist_ok=True)
            else:
                os.makedirs(os.path.dirname(ruta), exist_ok=True)
                with open(ruta, "w", encoding="utf-8") as fh:
                    fh.write("x\n")
            esperados.add(os.path.relpath(ruta, raiz))

        for nombre in ARTEFACTOS_NUEVOS:
            if nombre == "cliff.toml":
                crear("themes", "convoca", nombre)      # el caso real de la demo
            elif nombre == ".php-cs-fixer.cache":
                crear("themes", "convoca", nombre)      # las caches tambien en un tema
            else:
                crear("plugins", "convoca-core", nombre)
        for nombre in ARTEFACTOS_VIEJOS:
            crear("plugins", "convoca-enroll", nombre)
        for tipo, slug, rel in LEGITIMOS:
            ruta = os.path.join(wc, tipo, slug, rel)
            os.makedirs(os.path.dirname(ruta), exist_ok=True)
            with open(ruta, "w", encoding="utf-8") as fh:
                fh.write("<?php // legitimo\n")

        comando = find_de_artefactos(script, raiz)
        r = subprocess.run(["bash", "-c", f"set -u\n{comando}"], capture_output=True, text=True)
        encontrados = {os.path.relpath(l.strip(), raiz)
                       for l in r.stdout.splitlines() if l.strip()}
        faltan = sorted(esperados - encontrados)
        sobran = sorted(encontrados - esperados)
        bien = not faltan and not sobran
        print(f"{'OK  ' if bien else 'FALLO'} artefactos de desarrollo en plugins y temas: "
              f"{len(esperados & encontrados)} de {len(esperados)} cazados, "
              f"{len(sobran)} legitimos marcados")
        for ruta in faltan:
            print(f"       no cazado: {ruta}")
        for ruta in sobran:
            print(f"       marcado sin serlo: {ruta}")
        return 0 if bien else 1
    finally:
        shutil.rmtree(raiz, ignore_errors=True)


def main() -> int:
    fallos = 0
    total = 0
    for nombre, salida, n_plugins, n_temas, n_artefactos in CASOS:
        total += 1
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

    fallos += probar_config_privada()
    total += 2
    fallos += probar_api_por_configuracion()
    total += 2
    fallos += probar_artefactos()
    total += 1

    print()
    if fallos:
        print(f"FALLAN {fallos} de {total} casos.")
        return 1
    print(f"RESUMEN: {total} casos, el parser no puede dar por bueno un sitio que no ha leido.")
    return 0


def themes_ok(temas: dict, plugins: dict) -> bool:
    return temas.get("convoca") == "2.9.58" and plugins.get("convoca-enroll") == "2.17.45"


if __name__ == "__main__":
    sys.exit(main())
