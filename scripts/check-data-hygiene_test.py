#!/usr/bin/env python3
"""Contrato del guardián de higiene: qué caza, qué NO caza y qué hace sin lista.

Por qué existe: el guardián buscaba con `\\b` y daba por limpios los identificadores que de
verdad viajan en el producto (`_nombre_event_price`, `convoca_theme_nombre_url`, `{nombre_url}`),
porque `_` es carácter de palabra y no hay frontera. Medido: un fichero con los seis ganchos del
nombre viejo dentro salía «OK». Al arreglarlo apareció el riesgo contrario — la subcadena pura
caza un nombre corto dentro de un hash base64 por azar (le pasó a un fixture del asistente) —,
así que la frontera es «lo de al lado no es letra ni dígito».

Los nombres de cliente no viven en el repositorio (es público): los pone el entorno. Estas
pruebas usan nombres inventados para no volver a escribir los reales aquí.
"""
from __future__ import annotations

import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

GUARDIAN = Path(__file__).with_name("check-data-hygiene.py")


def ejecutar(raiz: str, clientes: str = "", extras: dict | None = None) -> tuple[int, str]:
    entorno = dict(os.environ)
    entorno.pop("CONVOCA_HYGIENE_CLIENTES_FILE", None)
    # HOME aislado: si no, el guardián lee la lista real del puesto de trabajo
    # (~/.convoca/higiene-clientes.txt) y la prueba deja de medir lo que dice medir.
    entorno["HOME"] = tempfile.mkdtemp()
    for clave in ("CONVOCA_HYGIENE_DOMINIOS_PERMITIDOS", "CONVOCA_HYGIENE_EXCEPCIONES"):
        entorno.pop(clave, None)
    if extras:
        entorno.update(extras)
    if clientes:
        entorno["CONVOCA_HYGIENE_CLIENTES"] = clientes
    else:
        entorno.pop("CONVOCA_HYGIENE_CLIENTES", None)
        # Que no lea la lista real del puesto de trabajo: estas pruebas van con la suya.
        entorno["CONVOCA_HYGIENE_CLIENTES_FILE"] = "/no/existe"
    salida = subprocess.run(
        [sys.executable, str(GUARDIAN), raiz],
        capture_output=True, text=True, env=entorno,
    )
    return salida.returncode, salida.stdout + salida.stderr


class GuardianDeHigieneTest(unittest.TestCase):

    def setUp(self) -> None:
        self.dir = tempfile.mkdtemp()

    def escribir(self, nombre: str, contenido: str) -> None:
        Path(self.dir, nombre).write_text(contenido, encoding="utf-8")

    def test_caza_los_identificadores_que_el_boundary_se_comia(self) -> None:
        # Los tres casos reales: gancho con guion bajo, meta key y alias de filtro.
        self.escribir("a.php", "$hook = 'acme_enroll_process_queue';\n")
        self.escribir("b.php", "$m = '_acme_event_price';\n")
        self.escribir("c.php", "$u = apply_filters( 'convoca_theme_acme_url', $u );\n")
        self.escribir("d.txt", "Pega {acme_url} en tu calendario\n")

        codigo, salida = ejecutar(self.dir, clientes="acme")

        self.assertEqual(2, codigo, salida)
        self.assertEqual(4, salida.count("cliente "), salida)

    def test_no_caza_un_nombre_corto_dentro_de_un_hash(self) -> None:
        # Falso positivo real: "ucam" dentro de un base64 de un fixture.
        self.escribir("index.json", '{"hash":"85ebf496af399ae9f7eucamd0a1b2","total":1}\n')

        codigo, salida = ejecutar(self.dir, clientes="ucam")

        self.assertEqual(0, codigo, salida)
        self.assertIn("OK:", salida)

    def test_la_frontera_no_es_una_letra_ni_un_digito(self) -> None:
        self.escribir("e.php", "// pluggable, acmeweb, acme2 y 2acme no son el nombre\n")

        codigo, salida = ejecutar(self.dir, clientes="acme")

        self.assertEqual(0, codigo, salida)

    def test_sin_lista_avisa_y_no_revienta(self) -> None:
        self.escribir("f.php", "$hook = 'acme_enroll_process_queue';\n")

        codigo, salida = ejecutar(self.dir, clientes="")

        # Sin lista no hay nombres que vigilar: ni falla ni se calla.
        self.assertEqual(0, codigo, salida)
        self.assertIn("AVISO: no hay lista de nombres de clientes", salida)

    def test_la_marca_de_excepcion_sigue_valiendo(self) -> None:
        self.escribir(
            "g.php",
            "$u = apply_filters( 'convoca_theme_acme_url', $u ); // convoca-hygiene-ignore: alias publicado.\n",
        )

        codigo, salida = ejecutar(self.dir, clientes="acme")

        self.assertEqual(0, codigo, salida)

    def test_dominios_y_correos_del_producto_tienen_subdominios_permitidos(self) -> None:
        self.escribir("h.php", "// https://docs.getconvoca.app y hola@mg.getconvoca.app\n")

        codigo, salida = ejecutar(self.dir, clientes="")

        self.assertEqual(0, codigo, salida)

    def test_los_artifact_actions_de_forgejo_no_son_dominio_ajeno(self) -> None:
        # health-check#99: el test de ReleaseWorkflowTest.php cita las URLs reales de los
        # artifact actions de Forgejo; es infraestructura de CI, no un dato de cliente.
        os.makedirs(Path(self.dir) / "tests" / "Unit")
        self.escribir(
            os.path.join("tests", "Unit", "ReleaseWorkflowTest.php"),
            "<?php\n"
            "$this->assertStringContainsString( 'https://code.forgejo.org/forgejo/upload-artifact@v5', $wf );\n"
            "$this->assertSame( 2, substr_count( $wf, 'https://code.forgejo.org/forgejo/download-artifact@v5' ) );\n",
        )

        codigo, salida = ejecutar(self.dir, clientes="")

        self.assertEqual(0, codigo, salida)
        self.assertIn("OK:", salida)

        # Se permite ese dominio exacto, no cualquier dominio que lo contenga.
        self.escribir("k.php", "// https://code.forgejo.org.ajeno.com/panel\n")
        codigo, salida = ejecutar(self.dir, clientes="")
        self.assertEqual(2, codigo, salida)
        self.assertIn("code.forgejo.org.ajeno.com", salida)

    def test_el_guardian_no_expone_datos_reales_de_clientes(self) -> None:
        fuente = GUARDIAN.read_text(encoding="utf-8").lower()
        import base64

        # En base64 para no volver a escribir los datos reales en el repo público.
        prohibidos = [base64.b64decode(x).decode() for x in (
            "am9zZWNhcmxvc25pZXRvcmFtb3MuY29t",
            "bHVnZw==",
            "YmlvZGV2YXM=",
            "b3Jpb24tYmlvZGV2YXM=",
            "YW5kcm9tZWRh",
        )]
        for prohibido in prohibidos:
            self.assertNotIn(prohibido, fuente, f"el repo público no puede contener {prohibido}")

    def test_excepciones_y_dominios_privados_salen_del_entorno(self) -> None:
        self.escribir("i.php", "$u = apply_filters( 'convoca_theme_acme_url', $u );\n")
        self.escribir("j.php", "// https://intranet.privado-real.com/panel\n")

        codigo, salida = ejecutar(
            self.dir,
            clientes="acme",
            extras={
                "CONVOCA_HYGIENE_EXCEPCIONES": "convoca_theme_acme_url",
                "CONVOCA_HYGIENE_DOMINIOS_PERMITIDOS": "intranet.privado-real.com",
            },
        )

        self.assertEqual(0, codigo, salida)
        self.assertIn("OK:", salida)

    def test_un_md_se_caza_y_con_marca_se_exenta(self) -> None:
        # health-check#83: docs/ y los .md entran en el barrido.
        os.makedirs(Path(self.dir) / "docs")
        self.escribir(os.path.join("docs", "guia.md"), "El alias convoca_theme_acme_url se publica aquí.\n")

        codigo, salida = ejecutar(self.dir, clientes="acme")

        self.assertEqual(2, codigo, salida)
        self.assertIn("guia.md", salida)

        self.escribir(
            os.path.join("docs", "guia.md"),
            "El alias convoca_theme_acme_url se publica aquí. <!-- convoca-hygiene-ignore: alias publicado -->\n",
        )
        codigo, salida = ejecutar(self.dir, clientes="acme")
        self.assertEqual(0, codigo, salida)

    def test_el_changelog_queda_fuera(self) -> None:
        # Historial de versiones pasadas: se excluye por nombre (health-check#83).
        self.escribir("CHANGELOG.md", "- 2.0.0: migración desde el sitio acme.\n")

        codigo, salida = ejecutar(self.dir, clientes="acme")

        self.assertEqual(0, codigo, salida)

    def test_un_json_puede_exentar_un_token_publicado(self) -> None:
        # health-check#82: un alias de filtro publicado y no renombrable se exenta en el propio
        # JSON con `_hygiene_ignore` (token -> motivo), sin romper el formato JSON.
        self.escribir(
            "api.json",
            '{\n  "convoca-theme": {\n    "hooks": [\n      "convoca_theme_acme_url"\n    ],\n'
            '    "_hygiene_ignore": {\n      "convoca_theme_acme_url": "alias publicado"\n    }\n  }\n}\n',
        )

        codigo, salida = ejecutar(self.dir, clientes="acme")
        self.assertEqual(0, codigo, salida)

        # Sin la exención, el mismo JSON sí se caza.
        self.escribir(
            "api.json",
            '{\n  "convoca-theme": {\n    "hooks": [\n      "convoca_theme_acme_url"\n    ]\n  }\n}\n',
        )
        codigo, salida = ejecutar(self.dir, clientes="acme")
        self.assertEqual(2, codigo, salida)

    def test_la_carpeta_hermes_del_puesto_no_se_escanea(self) -> None:
        # .hermes/ es el taller local de un agente: está en .gitignore y no viaja en el
        # producto. Medido 02/01/2027 en convoca-theme: un plan de septiembre dentro de
        # .hermes/plans/ hizo saltar la higiene con el nombre de un servidor.
        os.makedirs(Path(self.dir) / ".hermes" / "plans")
        Path(self.dir, ".hermes", "plans", "plan.md").write_text(
            "Volcado de acme antes de tocar nada\n", encoding="utf-8")
        self.escribir("codigo.php", "<?php echo 'hola';\n")

        codigo, salida = ejecutar(self.dir, clientes="acme")
        self.assertEqual(0, codigo, salida)

    def test_woocommerce_es_dominio_permitido(self) -> None:
        # El README de license-generator enlaza a la documentación de WooCommerce.
        self.escribir("README.md", "Compatible con [WooCommerce](https://woocommerce.com)\n")

        codigo, salida = ejecutar(self.dir, clientes="acme")
        self.assertEqual(0, codigo, salida)

        self.escribir("otro.md", "Mira https://woocommerce.com.ajeno.com/x\n")
        codigo, salida = ejecutar(self.dir, clientes="acme")
        self.assertEqual(2, codigo, salida)

    def test_una_exclusion_solo_cuenta_dentro_del_repo(self) -> None:
        # La exclusión se medía sobre la ruta absoluta: con TMPDIR=~/.hermes/cache/scratch
        # el guardián revisaba 0 ficheros y daba OK en silencio.
        base = Path(tempfile.mkdtemp())
        taller = base / ".hermes" / "proyecto"
        taller.mkdir(parents=True)
        (taller / "codigo.php").write_text("acme\n", encoding="utf-8")

        codigo, salida = ejecutar(str(taller), clientes="acme")
        self.assertEqual(2, codigo, salida)


if __name__ == "__main__":
    unittest.main(verbosity=2)
