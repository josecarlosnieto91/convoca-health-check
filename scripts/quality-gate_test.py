#!/usr/bin/env python3
"""Contrato de los scripts de calidad: puerta con ratchet y medida.

Casos (health-check#76, #80):
  1. Sin `.quality/baseline.json`, `ci-gate.sh` informa las métricas y NO bloquea (rc 0).
  2. Con línea base, el ratchet sigue bloqueando si un número sube (rc 1).
  3. `ci-gate.sh` y `measure-quality.sh` encuentran `ci.yml` en `.forgejo/workflows/`
     y en `.github/workflows/`.

Uso: python3 quality-gate_test.py
Sale 1 si algún caso no se comporta como dicen los scripts.
"""
from __future__ import annotations

import json
import os
import shutil
import stat
import subprocess
import sys
import tempfile

RAIZ = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CI_GATE = os.path.join(RAIZ, "quality", "ci-gate.sh")
MEASURE = os.path.join(RAIZ, "quality", "measure-quality.sh")
RULES = os.path.join(RAIZ, "quality")

PHPSTAN_FALSO = """#!/usr/bin/env bash
printf '%s' '{"totals":{"file_errors":3,"errors":0}}'
"""

CI_YML = """jobs:
  test:
    steps:
      - run: vendor/bin/phpstan analyse --configuration=config/phpstan.neon
"""


def repo_falso(directorio_ci: str, baseline: int | None) -> str:
    raiz = tempfile.mkdtemp(prefix="quality-gate-")
    workflow = os.path.join(raiz, directorio_ci, "workflows")
    os.makedirs(workflow)
    with open(os.path.join(workflow, "ci.yml"), "w", encoding="utf-8") as fh:
        fh.write(CI_YML)
    os.makedirs(os.path.join(raiz, "config"))
    with open(os.path.join(raiz, "config", "phpstan.neon"), "w", encoding="utf-8") as fh:
        fh.write("parameters:\n  level: 6\n")
    bin_dir = os.path.join(raiz, "vendor", "bin")
    os.makedirs(bin_dir)
    phpstan = os.path.join(bin_dir, "phpstan")
    with open(phpstan, "w", encoding="utf-8") as fh:
        fh.write(PHPSTAN_FALSO)
    os.chmod(phpstan, os.stat(phpstan).st_mode | stat.S_IEXEC)
    if baseline is not None:
        os.makedirs(os.path.join(raiz, ".quality"))
        with open(os.path.join(raiz, ".quality", "baseline.json"), "w", encoding="utf-8") as fh:
            json.dump({"phpstan_errors": baseline}, fh)
    return raiz


def correr_gate(repo: str) -> tuple[int, str]:
    entorno = dict(os.environ, QUALITY_RULES=RULES)
    p = subprocess.run(["bash", CI_GATE, repo], capture_output=True, text=True, env=entorno)
    return p.returncode, p.stdout + p.stderr


def resolve_phpstan_config(repo: str) -> str:
    with open(MEASURE, encoding="utf-8") as fh:
        lineas = fh.readlines()
    inicio = next(i for i, l in enumerate(lineas) if l.startswith("resolve_phpstan_config()"))
    fin = next(i for i in range(inicio + 1, len(lineas)) if lineas[i].startswith("}"))
    funcion = "".join(lineas[inicio:fin + 1])
    p = subprocess.run(["bash", "-c", f"{funcion}\nresolve_phpstan_config \"$1\"", "_", repo],
                       capture_output=True, text=True)
    return p.stdout.strip()


def main() -> int:
    fallos = 0

    def caso(nombre: str, ok: bool, detalle: str) -> None:
        nonlocal fallos
        print(f"{'OK  ' if ok else 'MAL '} {nombre}: {detalle}")
        if not ok:
            fallos += 1

    repo = repo_falso(".github", baseline=None)
    try:
        rc, out = correr_gate(repo)
        caso("bootstrap informa y no bloquea", rc == 0 and "phpstan_errores: 3 (sin línea base)" in out,
             f"rc={rc} {out.strip().splitlines()[-1] if out.strip() else ''}")
    finally:
        shutil.rmtree(repo, ignore_errors=True)

    repo = repo_falso(".forgejo", baseline=0)
    try:
        rc, out = correr_gate(repo)
        caso("el ratchet bloquea con base", rc == 1 and "phpstan_errores: 3 > 0" in out,
             f"rc={rc}")
    finally:
        shutil.rmtree(repo, ignore_errors=True)

    repo = repo_falso(".github", baseline=3)
    try:
        rc, out = correr_gate(repo)
        caso("ci.yml en .github", rc == 0 and "ok    phpstan_errores: 3 (base 3)" in out,
             f"rc={rc}")
    finally:
        shutil.rmtree(repo, ignore_errors=True)

    repo = repo_falso(".forgejo", baseline=None)
    try:
        obtenido = resolve_phpstan_config(repo)
        caso("measure-quality localiza .forgejo/workflows/ci.yml", obtenido == "config/phpstan.neon",
             f"-> {obtenido or '(vacío)'}")
    finally:
        shutil.rmtree(repo, ignore_errors=True)

    repo = repo_falso(".github", baseline=None)
    try:
        obtenido = resolve_phpstan_config(repo)
        caso("measure-quality localiza .github/workflows/ci.yml", obtenido == "config/phpstan.neon",
             f"-> {obtenido or '(vacío)'}")
    finally:
        shutil.rmtree(repo, ignore_errors=True)

    if fallos:
        print(f"\n{fallos} caso(s) mal")
        return 1
    print("\ntodos los casos como se espera")
    return 0


if __name__ == "__main__":
    sys.exit(main())
