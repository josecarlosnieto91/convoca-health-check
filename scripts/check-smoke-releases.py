#!/usr/bin/env python3
"""Gate: el smoke del paquete publicado se ejecuto y esta en verde para el ultimo release.

Por que existe: el job `smoke` del workflow Release instala el ZIP publicado en un WordPress limpio y lo
arranca. Si alguien quita ese job, o el run falla y nadie mira, el release sigue publicado sin que nada lo
delate: los demas guardianes miran el repo, el CI y los sitios, pero ninguno exige que el lane de smoke se
haya ejecutado. Este guardian lo exige.

Todo se consulta a la API de **Forgejo** (health-check#72/#73): los remotos `origin` de los clones locales
son de `https://bionas.tail765684.ts.net:3001/...` y `gh api` ya no los conoce. El token sale de
`FORGEJO_TOKEN` o de `pass show nas/forgejo-api`; el certificado del host es autofirmado y la consulta se
hace solo desde este host.

Que comprueba, en cada repo con `release.yml` (en `.forgejo/workflows/` o `.github/workflows/`):

  1. Cual es el ultimo release publicado (`/repos/{owner}/{repo}/releases/latest`).
  2. A que commit apunta su tag (`/repos/{owner}/{repo}/tags/{tag}`).
  3. Que existe un run del workflow `release.yml` que publico ese tag (`/repos/{owner}/{repo}/actions/tasks`,
     que es la unica API de acciones que expone Forgejo 11): por push del tag (el run lleva el commit del
     tag) o por dispatch contra main posterior a la publicacion del release, y que el job cuyo nombre
     contiene `Smoke del paquete publicado` (o que se llama `smoke`, como llega el de un workflow
     reutilizable) termino en `success`.

Si no hay run para ese commit, si el run fallo o si falta el job del smoke, sale 1 nombrando el repo.

Lo que NO hace: publicar, desplegar ni reintentar nada. Para relanzar el Release de un tag se hace con la
API de dispatch de Forgejo (`POST /repos/{owner}/{repo}/actions/workflows/release.yml/dispatches`).

Uso: check-smoke-releases.py [--repos <dir>] [--offline <fichero.json>]
  --offline lee un fixture con la misma estructura que arma la consulta real (para las pruebas):
  {"convoca-core": {"repo": "o/r", "tag": "v1.0.0", "sha": "abc", "release_yml": true,
                    "run": null | {"conclusion": "success", "jobs": [{"name": "...", "conclusion": "success"}]}}}
Sale 0 si todos los aplicables estan en verde; 1 con el detalle de los que no.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import ssl
import subprocess
import sys
import urllib.error
import urllib.request

JOB_SMOKE = "Smoke del paquete publicado"
WORKFLOW_RELEASE = "release.yml"

# Los siete plugins con el job de smoke enganchado a su release.yml. Los demas repos con release.yml
# (courses, ext-gateway, health-check) todavia no lo llevan: se dicen como «no aplica» y no son fallo.
REPOS_SMOKE = (
    "convoca-core",
    "convoca-members",
    "convoca-enroll",
    "convoca-gateway",
    "convoca-shifts",
    "convoca-publisher",
    "convoca-assistant",
)

_TOKEN = None


def _token() -> str:
    """Token de la API de Forgejo: entorno o el gestor de secretos, nunca en el repo."""
    global _TOKEN
    if _TOKEN is None:
        t = os.environ.get("FORGEJO_TOKEN", "").strip()
        if not t:
            p = subprocess.run(["pass", "show", "nas/forgejo-api"], capture_output=True, text=True, timeout=30)
            if p.returncode != 0:
                raise RuntimeError("sin token de Forgejo (FORGEJO_TOKEN o `pass show nas/forgejo-api`)")
            t = (p.stdout.strip().splitlines() or [""])[0].strip()
        _TOKEN = t
    return _TOKEN


def _contexto() -> ssl.SSLContext:
    """El certificado de Forgejo es autofirmado y la consulta no sale de este host."""
    ctx = ssl.create_default_context()
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    return ctx


def api_get(host: str, ruta: str):
    """GET a la API v1 de Forgejo. Lanza RuntimeError si falla."""
    url = f"https://{host}/api/v1{ruta}"
    req = urllib.request.Request(url, headers={"Authorization": f"token {_token()}", "Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60, context=_contexto()) as resp:
            return json.loads(resp.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"API de Forgejo: HTTP {e.code} en {ruta}") from None
    except Exception as e:  # noqa: BLE001 -- un fallo de red se dice por repo y no corta los demas
        raise RuntimeError(f"API de Forgejo: {e}") from None


def parsear_remoto(url: str) -> tuple[str, str]:
    """(host, owner/repo) del remote origin. Acepta https, ssh con esquema y el formato scp."""
    url = (url or "").strip()
    m = re.match(r"^(?:(?:https?|ssh)://)?(?:[^@/]+@)?([^/:]+)(?::(\d+))?[/:]([^/]+/[^/]+?)(?:\.git)?/?$", url)
    if not m:
        raise RuntimeError(f"no reconozco el remote origin: {url or '(vacio)'}")
    # El puerto va en el host: Forgejo escucha en :3001 y sin el se responde la web, no la API.
    return m.group(1) + (f":{m.group(2)}" if m.group(2) else ""), m.group(3)


def owner_repo(raiz: str) -> tuple[str, str]:
    p = subprocess.run(["git", "-C", raiz, "remote", "get-url", "origin"], capture_output=True, text=True, timeout=20)
    return parsear_remoto(p.stdout.strip())


def commit_del_tag(host: str, or_: str, tag: str) -> str:
    """SHA del commit al que apunta el tag."""
    d = api_get(host, f"/repos/{or_}/tags/{tag}")
    sha = str((d.get("commit") or {}).get("sha", "")) if isinstance(d, dict) else ""
    if sha:
        return sha
    ref = api_get(host, f"/repos/{or_}/git/refs/tags/{tag}")
    obj = ref.get("object", {}) if isinstance(ref, dict) else {}
    if obj.get("type") == "tag":
        tag_obj = api_get(host, f"/repos/{or_}/git/tags/{obj.get('sha')}")
        return str((tag_obj.get("object") or {}).get("sha", ""))
    return str(obj.get("sha", ""))


def tasks_del_repo(host: str, or_: str, workflow: str, head_sha: str, max_paginas: int = 20) -> list[dict]:
    """Tasks (jobs) de un workflow para un commit.

    Forgejo 11 no expone `/actions/runs`; `/actions/tasks` devuelve una fila por job con `workflow_id`,
    `head_sha`, `run_number`, `name` y `status`. Se pagina de 50 en 50 (lo mas nuevo primero) hasta agotar
    o hasta el tope; si se agota el tope se devuelve lo visto y el evaluador dira que falta el run.
    """
    out: list[dict] = []
    for pagina in range(1, max_paginas + 1):
        d = api_get(host, f"/repos/{or_}/actions/tasks?page={pagina}&limit=50")
        filas = d.get("workflow_runs", []) if isinstance(d, dict) else (d or [])
        if not filas:
            break
        for t in filas:
            if str(t.get("workflow_id", "")) != workflow:
                continue
            if head_sha and str(t.get("head_sha", "")) != head_sha:
                continue
            out.append(t)
        if len(filas) < 50:
            break
    return out


def _conclusion(estados: list[str]) -> str:
    """Conclusion del run a partir del estado de sus jobs (Forgejo da estado por job, no por run)."""
    if not estados:
        return ""
    if any(e in ("failure", "error", "cancelled") for e in estados):
        return "failure"
    if all(e == "success" for e in estados):
        return "success"
    return next((e for e in estados if e != "success"), "running")


def _fecha(iso: str):
    """Fecha ISO de la API a datetime comparable; None si no se puede leer."""
    from datetime import datetime
    try:
        return datetime.fromisoformat(str(iso).replace("Z", "+00:00"))
    except (TypeError, ValueError):
        return None


def _es_ancestro(raiz: str, sha: str, head: str) -> bool:
    """¿`sha` esta en la historia de `head`? Para los Release lanzados por dispatch (corren sobre main)."""
    if not sha or not head:
        return False
    p = subprocess.run(["git", "-C", raiz, "merge-base", "--is-ancestor", sha, head], capture_output=True, timeout=20)
    return p.returncode == 0


def runs_de_tag(host: str, or_: str, sha: str, raiz: str = "", publicado_en: str = "") -> list[dict]:
    """Runs del workflow Release que publicaron el tag, en la forma que espera `evaluar()`.

    Dos caminos, porque Forgejo 11 no expone `event_payload` ni `/actions/runs`:
      - push del tag: el task tiene `head_sha` == commit del tag;
      - `workflow_dispatch` contra main (relanzar un release ya publicado): `head_sha` es main, asi que
        se acepta si el commit del tag es ancestro de ese `head_sha` y el run es posterior a la fecha de
        publicacion del release (si no, un run viejo daria por bueno un release nuevo sin smoke).
    """
    publicado = _fecha(publicado_en)
    por_run: dict[str, dict] = {}
    for t in tasks_del_repo(host, or_, WORKFLOW_RELEASE, ""):
        head = str(t.get("head_sha", ""))
        mismo = head == sha
        dispatch_ok = False
        if not mismo and str(t.get("event", "")) == "workflow_dispatch" and raiz:
            creado = _fecha(str(t.get("created_at", "")))
            dispatch_ok = (
                _es_ancestro(raiz, sha, head)
                and (publicado is None or creado is None or creado >= publicado)
            )
        if not (mismo or dispatch_ok):
            continue
        clave = str(t.get("run_number") or t.get("id"))
        r = por_run.setdefault(clave, {"id": clave, "created_at": str(t.get("created_at", "")), "jobs": []})
        r["jobs"].append({"name": str(t.get("name", "")), "conclusion": str(t.get("status", ""))})
    for r in por_run.values():
        r["conclusion"] = _conclusion([j["conclusion"] for j in r["jobs"]])
    return list(por_run.values())


def __smoke_ok(run: dict) -> bool:
    return any(
        (JOB_SMOKE in str(j.get("name", "")) or str(j.get("name", "")).strip().lower() == "smoke")
        and str(j.get("conclusion", "")) == "success"
        for j in run.get("jobs", []) or []
    )


# Forgejo ejecuta los workflows desde `.forgejo/workflows/`; los repos antiguos los tienen en
# `.github/workflows/`. Mirar solo `.github` daba «no aplica» a convoca-enroll (health-check#76).
DIRECTORIOS_WORKFLOW = (".forgejo", ".github")


def tiene_release_yml(raiz: str) -> bool:
    """¿El repo tiene release.yml en alguno de los directorios de workflows?"""
    return any(os.path.exists(os.path.join(raiz, d, "workflows", WORKFLOW_RELEASE))
               for d in DIRECTORIOS_WORKFLOW)


def medir_repo(raiz: str) -> dict:
    """Arma la medida real de un repo con la API de Forgejo. La evaluacion es la misma que en --offline."""
    nombre = os.path.basename(raiz.rstrip("/"))
    if not tiene_release_yml(raiz):
        return {"repo": nombre, "release_yml": False}

    host, or_ = owner_repo(raiz)
    release = api_get(host, f"/repos/{or_}/releases/latest")
    tag = str(release.get("tag_name", ""))
    if not tag:
        return {"repo": nombre, "release_yml": True, "tag": "", "sha": "", "run": None, "sin_release": True}

    sha = commit_del_tag(host, or_, tag)
    candidatos = runs_de_tag(host, or_, sha, raiz, str(release.get("published_at", "")))
    if not candidatos:
        return {"repo": nombre, "release_yml": True, "tag": tag, "sha": sha, "run": None}

    # Si hay varios runs para el tag, manda el que tenga el smoke en verde; si ninguno lo tiene,
    # el mas reciente (para decir que le falta o que fallo).
    candidatos.sort(key=lambda r: r.get("created_at", ""), reverse=True)
    elegido = candidatos[0]
    for run in candidatos[1:]:
        if str(run.get("conclusion")) == "success" and __smoke_ok(run):
            elegido = run
            break
    return {"repo": nombre, "release_yml": True, "tag": tag, "sha": sha, "run": elegido}


def evaluar(m: dict) -> tuple[str, str]:
    """(estado, detalle): estado = 'ok' | 'na' | 'FALLO'."""
    nombre = str(m.get("repo", "?"))
    if not m.get("release_yml", True):
        return "na", f"  --  {nombre}: sin release.yml, no aplica"
    if m.get("sin_release"):
        return "FALLO", f"FALLO {nombre}: sin release publicado"
    if not m.get("tag"):
        return "FALLO", f"FALLO {nombre}: el release no dice que tag es"

    run = m.get("run")
    if not run:
        return "FALLO", f"FALLO {nombre}: el tag {m['tag']} ({str(m.get('sha', ''))[:7]}) no tiene run del workflow Release"
    if str(run.get("conclusion", "")) != "success":
        return "FALLO", f"FALLO {nombre}: el run del Release de {m['tag']} termino en '{run.get('conclusion')}'"

    jobs = run.get("jobs", []) or []
    smoke = [j for j in jobs if JOB_SMOKE in str(j.get("name", "")) or str(j.get("name", "")).strip().lower() == "smoke"]
    if not smoke:
        return "FALLO", f"FALLO {nombre}: el run de {m['tag']} no tiene el job '{JOB_SMOKE}' (lane ausente)"
    fallidos = [j for j in smoke if str(j.get("conclusion", "")) != "success"]
    if fallidos:
        return "FALLO", f"FALLO {nombre}: el job '{JOB_SMOKE}' de {m['tag']} termino en '{fallidos[0].get('conclusion')}'"
    return "ok", f"  ok  {nombre}: {m['tag']} con smoke en success"


def repos_aplicables(directorio: str) -> list[str]:
    return [os.path.join(directorio, nombre) for nombre in REPOS_SMOKE
            if os.path.isdir(os.path.join(directorio, nombre))]


def main() -> int:
    ap = argparse.ArgumentParser(
        prog="check-smoke-releases.py",
        description="Gate: el job de smoke del paquete publicado se ejecutó y está en verde para el "
                    "último release de cada plugin.",
        epilog="Consulta la API de Forgejo (FORGEJO_TOKEN o `pass show nas/forgejo-api`). Sale 0 si "
               "todos los aplicables están en verde; 1 con los que no; 2 si --repos o --offline no existen.",
    )
    ap.add_argument("--repos", default=os.path.expanduser("~/repos"),
                    help="carpeta que contiene los clones locales de los plugins (por defecto ~/repos)")
    ap.add_argument("--offline", default="", help="fixture JSON en vez de consultar la API de Forgejo")
    args = ap.parse_args()

    if args.offline:
        if not os.path.isfile(args.offline):
            print(f"ERROR: no existe el fixture {args.offline}", file=sys.stderr)
            return 2
    elif not os.path.isdir(args.repos):
        print(f"ERROR: no existe la carpeta de repos {args.repos}", file=sys.stderr)
        return 2

    fallos = 0
    if args.offline:
        with open(args.offline, encoding="utf-8") as f:
            datos = json.load(f)
        medidas = list(datos.values()) if isinstance(datos, dict) else list(datos)
    else:
        medidas = []
        for raiz in repos_aplicables(args.repos):
            try:
                medidas.append(medir_repo(raiz))
            except Exception as e:  # noqa: BLE001 -- un fallo de Forgejo se dice por repo y no corta los demas
                print(f"FALLO {os.path.basename(raiz)}: {e}")
                fallos += 1

    for m in medidas:
        estado, detalle = evaluar(m)
        print(detalle)
        if estado == "FALLO":
            fallos += 1

    return 1 if fallos else 0


if __name__ == "__main__":
    sys.exit(main())
