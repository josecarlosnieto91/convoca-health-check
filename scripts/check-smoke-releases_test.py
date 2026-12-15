#!/usr/bin/env python3
"""El contrato de check-smoke-releases.py se prueba solo con fixtures (--offline).

Casos:
  1. run y job de smoke en success                     -> 0
  2. job de smoke ausente (lane desaparecido)          -> 1, lo nombra
  3. job de smoke rojo                                 -> 1, lo nombra
  4. repo sin release.yml                              -> 0 (no aplica)
  5. tag sin run del Release                           -> 1, distinto de "job ausente"
  6. varias entradas: un fallo entre verdes            -> 1

Uso: python3 check-smoke-releases_test.py
Sale 1 si algun caso no se comporta como dice el guardian.
"""
from __future__ import annotations

import json
import os
import subprocess
import sys
import tempfile

GUARDIAN = os.path.join(os.path.dirname(os.path.abspath(__file__)), "check-smoke-releases.py")


def corre(datos: dict) -> tuple[int, str]:
    fd, ruta = tempfile.mkstemp(suffix=".json", prefix="smoke-releases-")
    os.close(fd)
    with open(ruta, "w", encoding="utf-8") as f:
        json.dump(datos, f)
    try:
        p = subprocess.run([sys.executable, GUARDIAN, "--offline", ruta], capture_output=True, text=True)
        return p.returncode, p.stdout + p.stderr
    finally:
        os.unlink(ruta)


def entrada(repo="convoca-core", tag="v2.6.6", sha="abc1234", release_yml=True, run="verde"):
    if run == "verde":
        r = {"conclusion": "success", "jobs": [
            {"name": "release / Empaquetar, publicar y verificar", "conclusion": "success"},
            {"name": "Smoke del paquete publicado / Instalar el ZIP publicado y arrancarlo", "conclusion": "success"},
        ]}
    elif run == "sin_job":
        r = {"conclusion": "success", "jobs": [
            {"name": "release / Empaquetar, publicar y verificar", "conclusion": "success"},
        ]}
    elif run == "rojo":
        r = {"conclusion": "success", "jobs": [
            {"name": "release / Empaquetar, publicar y verificar", "conclusion": "success"},
            {"name": "Smoke del paquete publicado / Instalar el ZIP publicado y arrancarlo", "conclusion": "failure"},
        ]}
    elif run == "run_rojo":
        r = {"conclusion": "failure", "jobs": [
            {"name": "release / Empaquetar, publicar y verificar", "conclusion": "failure"},
        ]}
    else:
        r = None
    return {"repo": repo, "tag": tag, "sha": sha, "release_yml": release_yml, "run": r}


def main() -> int:
    fallos = 0

    def caso(nombre: str, ok: bool, detalle: str) -> None:
        nonlocal fallos
        print(f"{'ok ' if ok else 'MAL'}  {nombre}: {detalle}")
        if not ok:
            fallos += 1

    rc, out = corre({"convoca-core": entrada()})
    caso("verde", rc == 0 and "smoke en success" in out, f"rc={rc} {out.strip()[:90]}")

    rc, out = corre({"convoca-core": entrada(run="sin_job")})
    caso("job ausente", rc == 1 and "no tiene el job" in out and "lane ausente" in out, f"rc={rc} {out.strip()[:120]}")

    rc, out = corre({"convoca-core": entrada(run="rojo")})
    caso("job rojo", rc == 1 and "el job" in out and "failure" in out, f"rc={rc} {out.strip()[:120]}")

    rc, out = corre({"convoca-theme": {"repo": "convoca-theme", "release_yml": False}})
    caso("sin release.yml no aplica", rc == 0 and "no aplica" in out, f"rc={rc} {out.strip()[:90]}")

    rc, out = corre({"convoca-core": entrada(run="sin_run")})
    caso("tag sin run", rc == 1 and "no tiene run" in out, f"rc={rc} {out.strip()[:120]}")

    rc, out = corre({"convoca-core": entrada(), "convoca-enroll": entrada(repo="convoca-enroll", run="rojo")})
    caso("uno rojo entre verdes", rc == 1 and "convoca-enroll" in out and "convoca-core: v2.6.6 con smoke" in out, f"rc={rc}")

    if fallos:
        print(f"\n{fallos} caso(s) mal")
        return 1
    print("\ntodos los casos como se espera")
    return 0


if __name__ == "__main__":
    sys.exit(main())
