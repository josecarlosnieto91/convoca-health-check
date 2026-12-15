#!/usr/bin/env python3
"""Gate: el smoke del paquete publicado se ejecuto y esta en verde para el ultimo release.

Por que existe: el job `smoke` del workflow Release instala el ZIP publicado en un WordPress limpio y lo
arranca. Si alguien quita ese job, o el run falla y nadie mira, el release sigue publicado sin que nada lo
delate: los demas guardianes miran el repo, el CI y los sitios, pero ninguno exige que el lane de smoke se
haya ejecutado. Este guardian lo exige.

Que comprueba, en cada repo con `.github/workflows/release.yml` (los siete plugins):

  1. Cual es el ultimo release publicado (`gh api repos/<owner>/<repo>/releases/latest`).
  2. A que commit apunta su tag.
  3. Que existe un run del workflow `Release` para ese commit y que el job cuyo nombre contiene
     `Smoke del paquete publicado` termino en `success`.

Si no hay run para ese commit, si el run fallo o si falta el job del smoke, sale 1 nombrando el repo.

Lo que NO hace: publicar, desplegar ni reintentar nada.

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
import subprocess
import sys

JOB_SMOKE = "Smoke del paquete publicado"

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


def gh_api(path: str) -> dict:
    """GET a la API de GitHub con gh CLI. Lanza RuntimeError si falla."""
    p = subprocess.run(["gh", "api", path], capture_output=True, text=True, timeout=60)
    if p.returncode != 0:
        raise RuntimeError((p.stderr or p.stdout).strip().splitlines()[-1] if (p.stderr or p.stdout).strip() else "gh api fallo")
    return json.loads(p.stdout or "{}")


def gh_api_list(path: str) -> list:
    out = gh_api(path)
    if isinstance(out, dict):
        return out.get("jobs", []) if "jobs" in out else out.get("workflow_runs", [])
    return out


def owner_repo(raiz: str) -> str:
    p = subprocess.run(["git", "-C", raiz, "remote", "get-url", "origin"], capture_output=True, text=True, timeout=20)
    url = p.stdout.strip()
    m = re.search(r"(?:github\.com|@github[^:]*)[:/]([^/]+/[^/]+?)(?:\.git)?/?$", url)
    if not m:
        raise RuntimeError(f"no reconozco el remote origin: {url or '(vacio)'}")
    return m.group(1)


def commit_del_tag(owner_repo_str: str, tag: str) -> str:
    ref = gh_api(f"repos/{owner_repo_str}/git/ref/tags/{tag}")
    obj = ref.get("object", {})
    if obj.get("type") == "tag":
        tag_obj = gh_api(f"repos/{owner_repo_str}/git/tags/{obj.get('sha')}")
        return str(tag_obj.get("object", {}).get("sha", ""))
    return str(obj.get("sha", ""))


def run_publica_tag(or_: str, run: dict, tag: str) -> bool:
    """¿Este run de workflow_dispatch se lanzo para ese tag?

    La API no expone los `inputs` del dispatch. El log del job de release si: el workflow imprime
    `TAG_INPUT: <tag>` al desplegar el paso de empaquetado.
    """
    rid = str(run.get("id", ""))
    if not rid:
        return False
    p = subprocess.run(["gh", "run", "view", rid, "--repo", or_, "--log"], capture_output=True, text=True, timeout=120)
    if p.returncode != 0:
        return False
    return re.search(r"TAG_INPUT:\s*" + re.escape(tag) + r"\b", p.stdout) is not None


def jobs_de_run(or_: str, run_id: str) -> list:
    return gh_api_list(f"repos/{or_}/actions/runs/{run_id}/jobs")


def medir_repo(raiz: str) -> dict:
    """Arma la medida real de un repo con gh. La evaluacion es la misma que en --offline."""
    nombre = os.path.basename(raiz.rstrip("/"))
    if not os.path.exists(os.path.join(raiz, ".github", "workflows", "release.yml")):
        return {"repo": nombre, "release_yml": False}

    or_ = owner_repo(raiz)
    release = gh_api(f"repos/{or_}/releases/latest")
    tag = str(release.get("tag_name", ""))
    if not tag:
        return {"repo": nombre, "release_yml": True, "tag": "", "sha": "", "run": None, "sin_release": True}

    sha = commit_del_tag(or_, tag)
    base = f"repos/{or_}/actions/workflows/release.yml/runs"

    candidatos = list(gh_api_list(f"{base}?head_sha={sha}&per_page=10"))
    for run in gh_api_list(f"{base}?event=workflow_dispatch&per_page=10"):
        if any(str(r.get("id")) == str(run.get("id")) for r in candidatos):
            continue
        if run_publica_tag(or_, run, tag):
            candidatos.append(run)
            break  # el mas reciente que publico ese tag: los anteriores se repitieron por lo mismo.

    if not candidatos:
        return {"repo": nombre, "release_yml": True, "tag": tag, "sha": sha, "run": None}

    # Si hay varios runs para el tag, manda el que tenga el smoke en verde; si ninguno lo tiene,
    # el mas reciente (para decir que le falta o que fallo).
    def con_jobs(run: dict) -> dict:
        jobs = jobs_de_run(or_, str(run.get("id", "")))
        return {
            "conclusion": str(run.get("conclusion") or run.get("status") or ""),
            "jobs": [{"name": str(j.get("name", "")), "conclusion": str(j.get("conclusion") or j.get("status") or "")} for j in jobs],
        }

    candidatos.sort(key=lambda r: str(r.get("created_at", "")), reverse=True)
    elegido = con_jobs(candidatos[0])
    for run in candidatos[1:]:
        alt = con_jobs(run)
        if str(alt["conclusion"]) == "success" and any(JOB_SMOKE in j["name"] and j["conclusion"] == "success" for j in alt["jobs"]):
            elegido = alt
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
    smoke = [j for j in jobs if JOB_SMOKE in str(j.get("name", ""))]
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
    ap = argparse.ArgumentParser()
    ap.add_argument("--repos", default=os.path.expanduser("~/repos"))
    ap.add_argument("--offline", default="", help="fixture JSON en vez de consultar gh")
    args = ap.parse_args()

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
            except Exception as e:  # noqa: BLE001 -- un fallo de gh se dice por repo y no corta los demas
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
