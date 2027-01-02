#!/usr/bin/env python3
"""Gate de higiene de datos: el cliente no aparece en el producto.

Por qué existe: en la revisión de la pasada 8 se comprobó a mano que los plugins casi no llevan
cadenas de clientes ni dominios ni correos hardcodeados, pero **no había ningún guardián** que lo
vigilara, así que la comprobación se perdía en cuanto pasaba la revisión. Esto lo convierte en una
prueba que corre en el CI de cada empujón.

Qué busca, en el código que se publica (no en pruebas ni documentación ni vendor):
  - nombres de clientes o sitios reales (palabras conocidas, configurables con --also);
  - dominios distintos del propio del producto;
  - direcciones de correo que no estén en la lista permitida.

Cómo se salta un caso justificado: en la misma línea, un comentario con
`convoca-hygiene-ignore: <motivo>`. Se exige el motivo, para que la excepción quede explicada.

Uso:
    python3 check-data-hygiene.py [raíz] [--also palabra1,palabra2]
Sale con 0 si está limpio y 2 si encuentra algo (para que el CI lo note).
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys

# Nombres de clientes o instalaciones reales que NUNCA deben aparecer en el producto.
#
# NO viven aquí. Este repositorio es público y la lista de lo prohibido se había convertido en
# el índice de clientes: el guardián era él mismo una fuga (y en las instalaciones de cliente
# el fichero que audita a uno llevaba dentro los nombres de los otros).
#
# De dónde se leen, por orden:
#   1. la variable de entorno CONVOCA_HYGIENE_CLIENTES (separados por comas o saltos de línea);
#   2. el fichero que apunte CONVOCA_HYGIENE_CLIENTES_FILE;
#   3. ../convoca-dev/higiene-clientes.txt (repo privado, cuando el árbol está al lado);
#   4. ~/.convoca/higiene-clientes.txt.
#
# Si no hay lista, se AVISA en la salida: no se calla. Sin lista se siguen vigilando los patrones
# genéricos (dominios ajenos y correos), pero no los nombres.
RUTAS_CLIENTES = (
    os.path.join("..", "convoca-dev", "higiene-clientes.txt"),
    os.path.join(os.path.expanduser("~"), ".convoca", "higiene-clientes.txt"),
)

# Nota para quien escriba la lista: no metas palabras que sean del producto ni de su mitología
# (el nivel de gamificación «Deva» es el río asturiano, no la clave de un plan). Con la búsqueda
# por subcadena, una palabra corta y común llena el informe de ruido.


def _lista_desde_texto(texto: str) -> list[str]:
    piezas = []
    for trozo in texto.replace(",", "\n").splitlines():
        pieza = trozo.strip().lower()
        # Ni comentarios ni vacíos.
        if pieza and not pieza.startswith("#"):
            piezas.append(pieza)
    return piezas


def clientes_prohibidos(raiz: str = ".") -> tuple[list[str], str]:
    """Devuelve (lista, origen). Lista vacía si no hay ninguna configurada."""
    desde_env = os.environ.get("CONVOCA_HYGIENE_CLIENTES", "")
    if desde_env.strip():
        return _lista_desde_texto(desde_env), "variable CONVOCA_HYGIENE_CLIENTES"

    ruta_env = os.environ.get("CONVOCA_HYGIENE_CLIENTES_FILE", "")
    if ruta_env.strip() and os.path.isfile(ruta_env):
        with open(ruta_env, encoding="utf-8", errors="replace") as fh:
            return _lista_desde_texto(fh.read()), ruta_env

    for relativa in RUTAS_CLIENTES:
        # Las rutas relativas se resuelven contra la raíz que se está revisando y contra el cwd.
        for candidata in (os.path.join(raiz, relativa), relativa):
            if os.path.isfile(candidata):
                with open(candidata, encoding="utf-8", errors="replace") as fh:
                    return _lista_desde_texto(fh.read()), os.path.abspath(candidata)

    return [], ""

# Dominios que sí son del producto o de terceros legítimos (documentación, licencias, servicios).
DOMINIOS_PERMITIDOS = {
    # Plataformas cuyas páginas de credenciales enlaza el panel del publicador: son
    # direcciones públicas de servicio (BotFather de Telegram, portal de X), no datos de nadie.
    "t.me",
    # Infraestructura de CI: los artifact actions de Forgejo (`upload-artifact` /
    # `download-artifact`) los sirve code.forgejo.org; release.yml los usa y su test los afirma
    # (health-check#99). No es un dato de cliente.
    "code.forgejo.org",
    "developer.x.com",
    # El producto.
    "getconvoca.app", "www.getconvoca.app", "convoca.local",
    # Documentación del ecosistema donde se construye: el README de license-generator enlaza a WooCommerce.
    "woocommerce.com", "www.woocommerce.com",
    # Documentación, licencias y estándares.
    "wordpress.org", "es.wordpress.org", "developer.wordpress.org", "schemas.wp.org",
    "www.gnu.org", "gnu.org", "opensource.org", "github.com", "schema.org",
    "w3.org", "www.w3.org", "example.com", "example.org",
    # Pasarelas y servicios que el producto usa de verdad.
    "redsys.es", "sis.redsys.es", "stripe.com", "api.stripe.com",
    "graph.facebook.com", "api.linkedin.com", "api.twitter.com",
    "api.mailgun.net", "api.eu.mailgun.net", "ntfy.sh",
    "www.googleapis.com", "wa.me", "api.whatsapp.com",
    "accounts.google.com", "oauth2.googleapis.com", "sheets.googleapis.com",
    "businessprofileperformance.googleapis.com", "mybusinessbusinessinformation.googleapis.com",
    "www.facebook.com", "sis-t.redsys.es", "photos.app.goo.gl", "pagosonline.redsys.es",
    "developers.facebook.com", "www.linkedin.com", "learn.microsoft.com",
    "developer.twitter.com", "developers.tiktok.com", "console.cloud.google.com",
    "developers.google.com", "api.telegram.org", "core.telegram.org",
    "docs.joinmastodon.org", "mastodon.social", "tuweb.com",
    "mybusiness.googleapis.com", "open-api.tiktok.com", "upload.twitter.com",
    "fusejs.io", "kiro.me", "www.apache.org", "apache.org",
    "i.creativecommons.org", "creativecommons.org", "www.instagram.com", "instagram.com",
    "asociacion.org",
    "www.youtube.com", "youtube.com",
    # Documentación y plantillas genéricas que no son de nadie: código de conducta del proyecto
    # (Contributor Covenant), escudos de estado y dominios de ejemplo en README/docs.
    "www.contributor-covenant.org", "contributor-covenant.org", "img.shields.io",
    "tusitio.es", "tudominio.com", "tudominio.org",
    # Fuentes y librerías de terceros.
    "fonts.googleapis.com", "fonts.gstatic.com", "www.jsdelivr.com", "cdn.jsdelivr.net",
    "www.chartjs.org", "registry.npmjs.org", "unpkg.com",
}

# Correos que sí se admiten (los del producto y los de ejemplo).
CORREOS_PERMITIDOS = {
    "soporte@getconvoca.app", "info@getconvoca.app", "hola@getconvoca.app",
    "noreply@getconvoca.app", "demo@convoca.local", "hola@asociacion.org",
}

# .md incluido a propósito (health-check#83): la documentación que se publica en el repo
# (README, docs/, guías) también puede llevar el nombre de un cliente o un dominio ajeno.
# .txt incluido a propósito: el `readme.txt` de cada plugin es lo que se publica en el
# directorio y lo que lee quien instala. Se colaba por ahí (lo cazó la batería del
# ecosistema el 13/10/2026, no este guardián, que solo miraba código).
EXTENSIONES = (".php", ".js", ".css", ".json", ".html", ".txt", ".md")
# `tests/` sigue fuera por ahora, y es el centro del issue #9: la batería sí los mira (y tiene razon:
# esos ficheros viajan en el repositorio) pero incluirlos aquí saca 11 hallazgos de datos de prueba
# legitimos (@test.com, paga.test) que hay que admitir antes en la lista de ejemplos. Medido el 15/10/2026:
# el cambio se hizo, se midio y se revirtio para no dejar el CI en rojo a medias.
# UNA sola lista (issue #9): había dos —esta y la del `os.walk`— con contenidos distintos, y editando
# una no pasaba nada. La del `os.walk` era la que mandaba. `tests/` NO está: los ficheros de prueba viajan
# en el repositorio y sus datos son tan públicos como el código, que es lo que ya hacía la batería.
# `docs` SÍ entra (health-check#83): era la documentación publicada la que quedaba fuera del barrido.
NOMBRES_FUERA = {".git", "vendor", "node_modules", "languages", ".github", ".forgejo", "dev-tools",
                 "playwright-report", "test-results", ".pytest_cache", ".ruff_cache",
                 ".code-review-graph", ".hermes"}
# El CHANGELOG es historial de cambios de todas las versiones (menciona instalaciones y clientes
# pasados por diseño): no es producto ni documentación vigente (health-check#83).
FICHEROS_FUERA = {"package-lock.json", "composer.lock", "CHANGELOG.md"}
CARPETAS_FUERA = {f"/{n}/" for n in NOMBRES_FUERA} | {"/assets/vendor/"}

RX_DOMINIO = re.compile(r"https?://([a-z0-9.-]+\.[a-z]{2,})", re.I)
# Ejemplos y marcadores de posición: no son datos de nadie.
# Ejemplos, marcadores de posición y los dominios que las RFC 2606 y 6761 reservan para pruebas
# (`test`, `invalid`, `example`, `localhost`). Los correos entran por aquí también: `admin@test.com`
# y `quien@paga.test` son datos de mentira, no de nadie (issue #9).
RX_EJEMPLO = re.compile(
    r"(ejemplo\.|example\.|\.test\b|\.invalid\b|\.example\b|\.local\b|localhost\b|"
    r"correo\.com|email\.com|tu@|tucorreo|maria@|juan@|nombre@|cliente@|"
    r"@(test|example|invalid)\.(com|org|net)\b)", re.I)
RX_CORREO = re.compile(r"[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}", re.I)

def dominio_permitido(dom: str) -> bool:
    """¿Este dominio es de fiar (producto, estándar o servicio que el producto usa)?"""
    d = dom.lower()
    if d in DOMINIOS_PERMITIDOS or d in dominios_privados():
        return True
    # Subdominios del propio producto: docs. / demo. / mg. / api.
    if d.endswith(".getconvoca.app"):
        return True
    # Endpoints S3-compatibles: el vídeo del módulo de cursos se sirve desde un bucket
    # (R2, B2, Wasabi, MinIO o AWS). La URL real la pone el cliente en Ajustes; en las
    # pruebas se usa el endpoint de AWS, que es genérico, no de nadie.
    if d in {"s3.amazonaws.com", "docs.aws.amazon.com"} or d.endswith(".s3.amazonaws.com"):
        return True
    return False


def correo_permitido(correo: str) -> bool:
    """¿Este correo es del producto?"""
    c = correo.lower()
    if c in CORREOS_PERMITIDOS:
        return True
    # `git@github.com` no es un buzón: es el usuario de un remote SSH en documentación.
    if c == "git@github.com":
        return True
    # El buzón de envío (Mailgun) y sus variantes.
    return c.endswith("@mg.getconvoca.app") or c in {"hola@mg.getconvoca.app"}


def _lista_privada(nombre_env: str, nombre_fichero: str) -> list[str]:
    """Lista configurada fuera del repo público (variable o fichero apuntado por variable)."""
    directa = [p.strip().lower() for p in re.split(r"[,\r\n]+", os.environ.get(nombre_env, "")) if p.strip()]
    if directa:
        return directa
    ruta = os.environ.get(nombre_fichero, "").strip()
    if ruta and os.path.isfile(ruta):
        with open(ruta, encoding="utf-8", errors="replace") as fh:
            return _lista_desde_texto(fh.read())
    return []


def dominios_privados() -> set[str]:
    """Dominios adicionales admitidos (configuración privada)."""
    return set(_lista_privada("CONVOCA_HYGIENE_DOMINIOS_PERMITIDOS",
                              "CONVOCA_HYGIENE_DOMINIOS_PERMITIDOS_FILE"))


def excepciones_producto() -> tuple[str, ...]:
    """Excepciones de API publicada que no se pueden renombrar (configuración privada)."""
    return tuple(_lista_privada("CONVOCA_HYGIENE_EXCEPCIONES",
                               "CONVOCA_HYGIENE_EXCEPCIONES_FILE"))


# API publicada que contiene el nombre de una instalación y NO se puede renombrar sin romper a
# quien ya la usa. La lista de excepciones NO vive en este repositorio público: se configura con
# CONVOCA_HYGIENE_EXCEPCIONES (o su fichero). Por defecto no hay ninguna.
EXCEPCIONES_PRODUCTO: tuple[str, ...] = ()


# Frontera de un nombre de cliente: lo de al lado no puede ser una letra ni un dígito.
# `_`, `-`, `{`, `/`, `.` sí valen como separadores (identificadores, ganchos, URLs).
RX_CLIENTE = lambda palabra: re.compile(r"(?<![a-z0-9])" + re.escape(palabra) + r"(?![a-z0-9])", re.I)
IGNORE = "convoca-hygiene-ignore"


def exentos_json(ruta: str) -> set[str]:
    """Tokens exentos declarados en un JSON con la clave `_hygiene_ignore` (token -> motivo).

    Un JSON no admite comentarios, así que la exención justificada de una línea (p. ej. un alias
    de filtro publicado que no se puede renombrar) viaja como objeto en el propio fichero:
    `"_hygiene_ignore": {"token_publicado": "motivo"}`. Solo exime ese token (health-check#82).
    """
    if not ruta.endswith(".json"):
        return set()
    try:
        with open(ruta, encoding="utf-8") as fh:
            datos = json.load(fh)
    except (OSError, json.JSONDecodeError):
        return set()
    exentos: set[str] = set()

    def recorrer(nodo) -> None:
        if isinstance(nodo, dict):
            ign = nodo.get("_hygiene_ignore")
            if isinstance(ign, dict):
                exentos.update(str(k).lower() for k in ign)
            for valor in nodo.values():
                recorrer(valor)
        elif isinstance(nodo, list):
            for valor in nodo:
                recorrer(valor)

    recorrer(datos)
    return exentos


def ficheros(raiz: str):
    for base, dirs, nombres in os.walk(raiz):
        # La misma lista que arriba, no una copia (issue #9).
        dirs[:] = [d for d in dirs if d not in NOMBRES_FUERA]
        for n in nombres:
            if n.endswith((".min.js", ".min.css")) or n in FICHEROS_FUERA:
                continue
            if n.endswith(EXTENSIONES):
                ruta = os.path.join(base, n)
                # La exclusión se mira sobre la ruta RELATIVA a la raíz del repo: con la
                # absoluta, un clon dentro de una carpeta llamada como una excluida (p. ej.
                # TMPDIR=~/.hermes/cache/scratch con .hermes en NOMBRES_FUERA) revisaba 0
                # ficheros y daba «OK» en silencio.
                relativa = "/" + os.path.relpath(ruta, raiz).replace(os.sep, "/")
                if any(c in relativa for c in CARPETAS_FUERA):
                    continue
                yield ruta


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("raiz", nargs="*", default=["."])
    ap.add_argument("--also", default="", help="palabras extra separadas por comas")
    args = ap.parse_args()

    configurados, origen = clientes_prohibidos(args.raiz[0] if args.raiz else ".")
    clientes = configurados + [p.strip().lower() for p in args.also.split(",") if p.strip()]
    if configurados:
        print(f"   lista de clientes: {len(configurados)} nombres ({origen})")
    else:
        print("   AVISO: no hay lista de nombres de clientes configurada.")
        print("          Se vigilan dominios y correos, pero NO nombres.")
        print("          Ponla en CONVOCA_HYGIENE_CLIENTES, en CONVOCA_HYGIENE_CLIENTES_FILE")
        print("          o en ../convoca-dev/higiene-clientes.txt.")

    hallazgos = []
    revisados = 0
    for raiz in args.raiz:
        for ruta in ficheros(raiz):
            revisados += 1
            try:
                with open(ruta, encoding="utf-8", errors="replace") as fh:
                    lineas = fh.readlines()
            except OSError:
                continue
            exentos = exentos_json(ruta)
            for i, linea in enumerate(lineas, 1):
                if IGNORE in linea:
                    continue
                baja = linea.lower()
                for excepcion in tuple(EXCEPCIONES_PRODUCTO) + excepciones_producto():
                    baja = baja.replace(excepcion, "")
                # Frontera «no alfanumérica», no `\b`: con `\b` no se cazaba lo que de verdad
                # viaja en el código (`_cliente_event_price`, `convoca_theme_cliente_url`,
                # `{cliente_url}`) porque `_` es carácter de palabra y no hay frontera; medido, el
                # guardián daba por limpio un fichero con los seis ganchos del nombre viejo.
                # Pero la subcadena pura tampoco vale: dentro de un hash o un base64 aparece
                # «ucam» por azar (le pasó a un fixture del asistente). `_` y `-` separan.
                for palabra in clientes:
                    if RX_CLIENTE(palabra).search(baja):
                        if any(tok in baja and palabra in tok for tok in exentos):
                            continue
                        hallazgos.append((ruta, i, "cliente", palabra, linea.strip()[:150]))
                        break
                if RX_EJEMPLO.search(linea):
                    continue
                for dom in RX_DOMINIO.findall(linea):
                    if not dominio_permitido(dom):
                        hallazgos.append((ruta, i, "dominio", dom, linea.strip()[:150]))
                for correo in RX_CORREO.findall(linea):
                    if not correo_permitido(correo):
                        hallazgos.append((ruta, i, "correo", correo, linea.strip()[:150]))

    print(f"   ficheros revisados: {revisados}")
    if not hallazgos:
        print("   OK: sin cadenas de clientes, dominios ajenos ni correos sin permitir.")
        return 0
    print(f"   HALLAZGOS: {len(hallazgos)}")
    for ruta, i, tipo, valor, texto in hallazgos:
        print(f"      {tipo:8s} {os.path.relpath(ruta)}:{i} [{valor}] {texto}")
    print()
    print("   Si un caso está justificado, marca la línea con")
    print("   `convoca-hygiene-ignore: <motivo>`; si es un dominio o correo legítimo, añádelo a las")
    print("   listas permitidas de este guion.")
    return 2


if __name__ == "__main__":
    sys.exit(main())
