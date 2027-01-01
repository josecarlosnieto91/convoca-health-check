#!/usr/bin/env python3
"""Gate: lo DESPLEGADO coincide con lo PUBLICADO (y no lleva artefactos de desarrollo).

Por que existe: los demas guardianes miran el arbol del repo y el CI, y por eso un desfase de despliegue
puede vivir semanas con todo en verde. El 07/12/2026 aparecieron tres de golpe: la API de licencias de la
tienda estaba una generacion entera por detras del repo (los cinco ficheros distintos, dos endpoints
devolviendo 500 por una libreria que no estaba donde el codigo la buscaba), el tema de la tienda viajaba con
1749 ficheros —1687 de `vendor/`, `.specify/` accesible por HTTP y XML de cobertura— y nadie lo habia visto.

Que comprueba, en cada sitio:

  1. Cada plugin/tema de Convoca instalado tiene la version del ultimo tag del repo local (`git describe`).
     Solo se comparan los que estan instalados: un sitio que no lleva courses no es un fallo.
  2. En la tienda, los ficheros de la API de licencias dan el mismo md5 que `~/repos/convoca-license-api`.
     La API es copia literal del repo; si divergen, lo que cobra y activa no es lo que se prueba.
  3. Ni plugins ni temas sirven artefactos de desarrollo. La lista `ARTEFACTOS` es la misma que
     convoca-release excluye del paquete (`HARD_EXCLUDES` y `CACHES_HERRAMIENTA` de `pack-plugin.py`,
     #15/#31): `.specify`, `.git`, `node_modules`, `tests/`, `phpunit.xml`, `.quality`, `auth.json`,
     `storageState.json`, `playwright-report`, `test-results`, `.code-review-graph`, `.phpunit.cache`,
     `.phpunit.result.cache`, `.coverage-floor`, `.commitlintrc.json`, `cliff.toml`, `deploy/`,
     `assets-wporg`, `Makefile`, `__pycache__`, `.fixture.json` y las caches de
     herramienta (`.ruff_cache`, `.pytest_cache`, `.mypy_cache`, `.eslintcache`,
     `.php-cs-fixer.cache`). En un tema, ademas, `vendor/` (un tema no ejecuta composer).
     Criterio con `.htaccess` (que `pack-plugin.py` tambien excluye porque wordpress.org no
     admite ficheros de servidor en el paquete): NO se marca. En un sitio real es endurecimiento
     de Apache —los cuatro plugins lo llevan en `includes/` y akismet trae el suyo en su raiz—,
     no un artefacto de desarrollo; marcarlo dejaria al guardian en rojo perpetuo por un fichero
     de seguridad. Que lo desplegado no sea identico al paquete es otra medida, no esta.

Lo que NO hace: empaquetar, desplegar ni arreglar. Mide y habla.

Uso: check-desplegado.py [--sitios sitio1,sitio2] [--quiet]
Los sitios se configuran fuera del repositorio (que es público):
CONVOCA_DESPLEGADO_SITIOS (JSON nombre -> [host, ruta, usuario]) o
CONVOCA_DESPLEGADO_SITIOS_FILE, o ../convoca-dev/desplegado-sitios.json / ~/.convoca/desplegado-sitios.json.
Sale 0 si todo cuadra; 1 con el detalle de lo que no.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shlex
import subprocess
import sys

# Los hosts, rutas y usuarios de los sitios NO viven en este repositorio (es público).
# Se leen de configuración privada: variable CONVOCA_DESPLEGADO_SITIOS (JSON nombre -> [host, ruta, usuario]),
# fichero apuntado por CONVOCA_DESPLEGADO_SITIOS_FILE, ../convoca-dev/desplegado-sitios.json
# o ~/.convoca/desplegado-sitios.json.
# Se resuelven DENTRO de cargar_sitios() y no al importar: expanduser("~") al importar fijaba el HOME del
# proceso y el test no podía aislar el entorno (health-check#75).
def rutas_sitios() -> tuple[str, ...]:
    return (
        os.path.join("..", "convoca-dev", "desplegado-sitios.json"),
        os.path.join(os.path.expanduser("~"), ".convoca", "desplegado-sitios.json"),
    )

# repos que son tema y su slug instalado
TEMAS = {"convoca-theme": "convoca", "convoca-brand": "convoca-brand"}

# caches de herramientas de desarrollo (misma lista que CACHES_HERRAMIENTA de convoca-release)
CACHES_HERRAMIENTA = [
    ".ruff_cache", ".pytest_cache", ".mypy_cache", ".eslintcache", ".php-cs-fixer.cache",
]

# artefactos que no viajan a un sitio real (skill convoca-ops: no llevar el taller al cliente).
# La lista sigue a convoca-release #15/#31: lo que `pack-plugin.py` excluye del paquete
# (HARD_EXCLUDES) y `podar-artefactos.sh` quita de lo ya desplegado (JUNK) tampoco puede estar
# servido en un sitio. Esta constante es la unica fuente: el `find` de leer_sitio() se genera de aqui.
# `.htaccess` NO va en la lista aunque HARD_EXCLUDES lo excluya: en un sitio real es endurecimiento
# de Apache (los plugins Convoca lo llevan en includes/ y akismet en su raiz), no un artefacto de
# desarrollo, y marcarlo dejaria el guardian en rojo perpetuo. Ver la cabecera del modulo.
ARTEFACTOS = [
    # sesiones de trabajo, pruebas y configuracion local
    ".specify", ".git", "node_modules", "tests", "phpunit.xml", ".quality",
    "auth.json", "storageState.json", "playwright-report", "test-results",
    # herramientas y artefactos internos (convoca-release #15 y #31)
    ".code-review-graph", ".phpunit.cache", ".phpunit.result.cache", ".coverage-floor",
    ".commitlintrc.json", "cliff.toml", "deploy", "assets-wporg", "Makefile",
    "__pycache__", ".fixture.json",
] + CACHES_HERRAMIENTA

# la API de licencias es copia literal del repo: (ruta en el repo, ruta en el servidor)
API_FICHEROS = [
    ("api/license.php", "public/api/license.php"),
    ("api/download.php", "public/api/download.php"),
    ("api/update.php", "public/api/update.php"),
    ("api/license-create.php", "public/api/license-create.php"),
    ("api/upload-release.php", "public/api/upload-release.php"),
    ("lib/activaciones.php", "lib/activaciones.php"),
    ("lib/manifiesto.php", "lib/manifiesto.php"),
]
API_REPO = "convoca-license-api"


class Sitio(tuple):
    """(host, ruta, usuario) con el indicador opcional de que el sitio sirve la API de licencias.

    Es una tupla para no romper a quien desempaqueta `host, ruta, usuario`; el flag `api` viaja como
    atributo. Se activa en la configuración con `{"host": …, "ruta": …, "usuario": …, "api": true}`
    (health-check#81).
    """

    def __new__(cls, host: str, ruta: str, usuario: str, api: bool = False):
        obj = super().__new__(cls, (host, ruta, usuario))
        obj.api = bool(api)
        return obj


# Clave histórica del sitio que sirve la API de licencias; se conserva por compatibilidad con la
# configuración existente. Lo recomendable es marcar el sitio con `"api": true`.
API_NOMBRE_CLASICO = "tienda"


def _normalizar_sitios(datos) -> dict[str, tuple[str, str, str]]:
    if not isinstance(datos, dict):
        raise RuntimeError("la configuración de sitios debe ser un objeto JSON {nombre: [host, ruta, usuario]}")
    sitios: dict[str, tuple[str, str, str]] = {}
    for nombre, valor in datos.items():
        api = False
        if isinstance(valor, dict):
            host, ruta, usuario = valor.get("host", ""), valor.get("ruta", ""), valor.get("usuario", "")
            api = bool(valor.get("api", False))
        elif isinstance(valor, (list, tuple)) and len(valor) == 3:
            host, ruta, usuario = valor
        else:
            raise RuntimeError(f"sitio {nombre}: se esperaban [host, ruta, usuario]")
        if not all(isinstance(x, str) and x.strip() for x in (host, ruta, usuario)):
            raise RuntimeError(f"sitio {nombre}: host, ruta y usuario no pueden estar vacíos")
        sitios[str(nombre)] = Sitio(host.strip(), ruta.strip(), usuario.strip(), api)
    return sitios


def sirve_api(nombre: str, sitio) -> bool:
    """¿Este sitio compara la API de licencias? Por configuración (`api: true`) o por la clave clásica."""
    return bool(getattr(sitio, "api", False)) or nombre == API_NOMBRE_CLASICO


def sitios_con_api(sitios, nombres=None) -> list[str]:
    """Nombres de los sitios que sirven la API de licencias, en el orden pedido."""
    orden = list(sitios) if nombres is None else list(nombres)
    return [n for n in orden if n in sitios and sirve_api(n, sitios[n])]


def _leer_sitios_de(ruta: str) -> dict[str, tuple[str, str, str]]:
    try:
        with open(ruta, encoding="utf-8") as fh:
            return _normalizar_sitios(json.load(fh))
    except (OSError, json.JSONDecodeError) as exc:
        raise RuntimeError(f"no se pudo leer la configuración de sitios {ruta}: {exc}") from exc


def cargar_sitios(raiz: str = ".") -> dict[str, tuple[str, str, str]]:
    """Sitios configurados fuera del repo público."""
    desde_env = os.environ.get("CONVOCA_DESPLEGADO_SITIOS", "")
    if desde_env.strip():
        try:
            return _normalizar_sitios(json.loads(desde_env))
        except json.JSONDecodeError as exc:
            raise RuntimeError(f"CONVOCA_DESPLEGADO_SITIOS no es JSON válido: {exc}") from exc

    ruta_env = os.environ.get("CONVOCA_DESPLEGADO_SITIOS_FILE", "").strip()
    if ruta_env:
        if not os.path.isfile(ruta_env):
            raise RuntimeError(f"CONVOCA_DESPLEGADO_SITIOS_FILE no existe: {ruta_env}")
        return _leer_sitios_de(ruta_env)

    for relativa in rutas_sitios():
        # Solo relativa a la raíz que se está revisando: la ruta relativa `../convoca-dev/...` contra el
        # cwd hacía que el resultado dependiera de desde dónde se lanzara el guardián (health-check#75).
        candidata = os.path.join(raiz, relativa)
        if os.path.isfile(candidata):
            return _leer_sitios_de(candidata)
    return {}


def version_publicada(repo: str) -> str:
    ruta = os.path.expanduser(f"~/repos/{repo}")
    if not os.path.isdir(ruta):
        return ""
    r = subprocess.run(["git", "-C", ruta, "describe", "--tags", "--abbrev=0"],
                       capture_output=True, text=True, timeout=20)
    return r.stdout.strip().lstrip("v")


MARCAS = ("PLUGINS", "TEMAS", "ARTEFACTOS", "VENDOR_TEMAS")


def parsear_salida(salida: str):
    """Separa la salida del ssh en secciones y devuelve (plugins, temas, artefactos, vendor_temas).

    Se busca la marca con una expresion regular y no por lineas: el marcador puede quedar pegado al final
    de la salida anterior si esa salida no acaba en salto de linea (paso de verdad con `wp ... --format=json`
    y dejo el guardian leyendo dos arrays JSON como uno, con un `Extra data` que se tragaba el sitio entero).
    """
    trozos = list(re.finditer(r"==(%s)" % "|".join(MARCAS), salida))
    secciones: dict[str, str] = {}
    for i, m in enumerate(trozos):
        fin = trozos[i + 1].start() if i + 1 < len(trozos) else len(salida)
        secciones[m.group(1)] = salida[m.end():fin]

    def _json(clave):
        texto = secciones.get(clave, "")
        # wp-cli escupe avisos suyos por STDOUT (p.ej. «Undefined property: stdClass::$requires»);
        # se recorta al array JSON y se ignora todo lo que venga antes o despues.
        ini, fin = texto.find("["), texto.rfind("]")
        if ini == -1 or fin < ini:
            return {}
        try:
            datos = json.loads(texto[ini:fin + 1])
        except json.JSONDecodeError:
            return {}
        if not isinstance(datos, list):
            return {}
        return {item.get("name", ""): item.get("version", "") for item in datos if item.get("name")}

    def _rutas(clave):
        return [l.strip() for l in secciones.get(clave, "").splitlines()
                if l.strip() and not l.strip().startswith(("PHP ", "Warning", "Notice", "Deprecated"))]

    return _json("PLUGINS"), _json("TEMAS"), _rutas("ARTEFACTOS"), _rutas("VENDOR_TEMAS")


def expresion_find_artefactos(nombres=None) -> str:
    """Expresion `find` con la lista de artefactos: la de `ARTEFACTOS` si no se pasa otra.

    El `find` de `leer_sitio()` se genera de aqui para que no haya dos listas que se separen
    (la lista del guardian y la del `find` iban por su cuenta y se quedo con 10 nombres viejos).
    """
    nombres = ARTEFACTOS if nombres is None else nombres
    return " -o ".join(f"-name {shlex.quote(n)}" for n in nombres)


def leer_sitio(host: str, ruta: str, usuario: str):
    """Devuelve (plugins, temas, artefactos) del sitio. Lanza RuntimeError si no se puede leer."""
    # ojo: el entorno inyecta una funcion `sudo` que usa $__hermes_sudo_dir y revienta con `set -u`;
    # se quita antes de activar el modo estricto.
    artefactos_expr = expresion_find_artefactos()
    script = f"""unset -f sudo 2>/dev/null || true
set -uo pipefail
P={ruta}
U={usuario}
echo; echo "==PLUGINS"
sudo -n -u "$U" wp plugin list --path="$P" --allow-root --format=json 2>/dev/null
echo; echo "==TEMAS"
sudo -n -u "$U" wp theme list --path="$P" --allow-root --format=json 2>/dev/null
echo; echo "==ARTEFACTOS"
sudo -n find "$P/wp-content/plugins" "$P/wp-content/themes" -maxdepth 3 \\
  \\( {artefactos_expr} \\) -print 2>/dev/null | head -40
echo; echo "==VENDOR_TEMAS"
sudo -n find "$P/wp-content/themes" -maxdepth 2 -type d -name vendor -print 2>/dev/null | head -10
"""
    try:
        r = subprocess.run(
            ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=8", host, "bash -s"],
            input=script, capture_output=True, text=True, timeout=120,
        )
    except subprocess.TimeoutExpired as exc:
        raise RuntimeError(f"tiempo agotado leyendo {host}") from exc
    salida = r.stdout
    if "==PLUGINS" not in salida:
        raise RuntimeError(f"{host}: sin respuesta útil ({r.stderr.strip()[:120] or 'vacío'})")

    plugins, temas, artefactos, vendor_temas = parsear_salida(salida)
    if not plugins:
        raise RuntimeError(f"{host}: la lista de plugins vino vacia (¿wp roto o ruta mal?)")
    return plugins, temas, artefactos, vendor_temas


def md5_local(ruta: str) -> str:
    with open(ruta, "rb") as f:
        return hashlib.md5(f.read()).hexdigest()


def md5_remoto(host: str, rutas: list[str]) -> dict[str, str]:
    script = "unset -f sudo 2>/dev/null || true\n" + "\n".join(
        f"echo -n '{r} '; sudo -n md5sum {r} 2>/dev/null | cut -d' ' -f1" for r in rutas
    ) + "\n"
    r = subprocess.run(["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=8", host, "bash -s"],
                       input=script, capture_output=True, text=True, timeout=120)
    salida = {}
    for linea in r.stdout.splitlines():
        partes = linea.split()
        if len(partes) == 2:
            salida[partes[0]] = partes[1]
    return salida


def main() -> int:
    ap = argparse.ArgumentParser(
        prog="check-desplegado.py",
        description="Gate: lo desplegado coincide con lo publicado (versiones, API de licencias y "
                    "artefactos de desarrollo servidos).",
        epilog="Configuración de sitios (fuera del repo público):\n"
               "  CONVOCA_DESPLEGADO_SITIOS (JSON nombre -> [host, ruta, usuario]) o\n"
               "  CONVOCA_DESPLEGADO_SITIOS_FILE, o ../convoca-dev/desplegado-sitios.json,\n"
               "  o ~/.convoca/desplegado-sitios.json.\n"
               "Para comparar la API de licencias marca el sitio con \"api\": true (o usa la clave «tienda»).\n"
               "Códigos: 0 = sin hallazgos; 1 = hay hallazgos; 2 = configuración o argumento inválido.",
        formatter_class=argparse.RawDescriptionHelpFormatter,
    )
    ap.add_argument("--sitios", default=None,
                    help="lista separada por comas (por defecto, los configurados fuera del repo)")
    ap.add_argument("--quiet", action="store_true",
                    help="no imprime la línea de resumen OK cuando no hay hallazgos")
    args = ap.parse_args()

    try:
        sitios = cargar_sitios()
    except RuntimeError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 2

    if args.sitios is None:
        if not sitios:
            print("ERROR: no hay sitios configurados. Define CONVOCA_DESPLEGADO_SITIOS, "
                  "CONVOCA_DESPLEGADO_SITIOS_FILE o ~/.convoca/desplegado-sitios.json.", file=sys.stderr)
            return 2
        nombres = list(sitios)
    else:
        nombres = [s.strip() for s in args.sitios.split(",") if s.strip()]

    fallos: list[str] = []
    comparados = 0
    con_api = set(sitios_con_api(sitios, nombres))

    publicadas = {}
    for repo in ["convoca-core", "convoca-enroll", "convoca-members", "convoca-gateway",
                 "convoca-shifts", "convoca-courses", "convoca-publisher", "convoca-assistant",
                 "convoca-license-generator", "convoca-ext-gateway", "convoca-mu-plugins"] + list(TEMAS):
        v = version_publicada(repo)
        if v:
            publicadas[repo] = v

    for nombre in nombres:
        if nombre not in sitios:
            fallos.append(f"FALLO {nombre}: sitio desconocido (válidos: {', '.join(sitios) or 'ninguno'})")
            continue
        host, ruta, usuario = sitios[nombre]
        try:
            plugins, temas, artefactos, vendor_temas = leer_sitio(host, ruta, usuario)
        except (RuntimeError, OSError) as exc:
            fallos.append(f"FALLO {nombre}: no se pudo leer el sitio — {exc}")
            continue

        for repo, version in sorted(publicadas.items()):
            if repo in TEMAS:
                slug = TEMAS[repo]
                if slug not in temas:
                    continue
                desplegada = temas[slug]
            else:
                slug = repo
                if slug not in plugins:
                    continue
                desplegada = plugins[slug]
            comparados += 1
            if desplegada != version:
                fallos.append(f"FALLO {nombre}/{slug}: desplegado {desplegada} y publicado {version}")

        for ruta_artefacto in artefactos:
            fallos.append(f"FALLO {nombre}: artefacto de desarrollo servido — {ruta_artefacto}")
        for ruta_vendor in vendor_temas:
            fallos.append(f"FALLO {nombre}: un tema lleva vendor/ — {ruta_vendor}")

        if nombre in con_api:
            api_repo = os.path.expanduser(f"~/repos/{API_REPO}")
            if os.path.isdir(api_repo):
                # la API vive un nivel por encima del docroot del WordPress (public/ y lib/)
                base = os.path.dirname(ruta)
                remotos = md5_remoto(host, [f"{base}/{srv}" for _, srv in API_FICHEROS])
                for repo_rel, srv_rel in API_FICHEROS:
                    local = os.path.join(api_repo, repo_rel)
                    if not os.path.isfile(local):
                        fallos.append(f"FALLO {nombre}/api: el repo no tiene {repo_rel}")
                        continue
                    desplegado = remotos.get(f"{base}/{srv_rel}", "")
                    if not desplegado:
                        fallos.append(f"FALLO {nombre}/api: no existe en el servidor {srv_rel}")
                        continue
                    comparados += 1
                    if desplegado != md5_local(local):
                        fallos.append(f"FALLO {nombre}/api: {srv_rel} no es el del repo "
                                      f"({desplegado[:8]} vs {md5_local(local)[:8]})")
            else:
                print(f"AVISO: no se compara la API de licencias de {nombre}: no existe ~/repos/{API_REPO}",
                      file=sys.stderr)

    if not con_api:
        print("AVISO: ningún sitio configurado sirve la API de licencias; marca el sitio con "
              "\"api\": true en la configuración (o usa la clave «tienda»).", file=sys.stderr)

    if fallos:
        print("\n".join(fallos), file=sys.stderr)
        return 1
    if not args.quiet:
        print(f"   OK: {comparados} comparaciones entre lo desplegado y lo publicado, sin hallazgos")
    return 0


if __name__ == "__main__":
    sys.exit(main())
