# Convoca Health Check

Batería de validación permanente del ecosistema Convoca. Un único comando valida
todas las funcionalidades públicas y las integraciones entre plugins, sin
depender de auditorías manuales.

## Uso

```bash
# Local (WP en la ruta por defecto)
./bin/convoca-health

# Ruta específica
./bin/convoca-health --path=/var/www/sitio.example/public

# En un servidor remoto vía SSH (si el shell remoto es fish → bash explícito)
./bin/convoca-health --ssh=servidor.example --path=/var/www/sitio.example/public
```

### Opciones y modos

| Opción | Qué hace |
|---|---|
| `--path=RUTA` | Ruta del WordPress (por defecto, la que use `wp`). |
| `--ssh=HOST` | Ejecuta en `HOST` por SSH; sube `health-check.php` y `lib/`. |
| `--format=text\|json` | Salida en texto (por defecto) o JSON con `checks` y `counts`. |
| `--local` | Modo local: reescribe `localhost:8080` → `localhost` y pasa a WARN los checks de configuración del sitio. |
| `--safe` | Modo seguro, **el de por defecto**: no crea datos de prueba. |
| `--unsafe` | Crea datos de prueba (posts, socios, inscripciones) y ejecuta los flujos de integración. Úsalo solo en sitios de prueba. |
| `--insecure` | No verifica TLS en las llamadas HTTP internas (solo en entornos locales con certificado propio). |
| `-h`, `--help` | Muestra la ayuda con todas las opciones y códigos de salida. |

```bash
./bin/convoca-health --help
./bin/convoca-health --local --format=json
```

## Salida

Ejecución real del 1/1/2027 en `convoca-dev` (WordPress 7.2, PHP 8.5.14), en modo `--local`:

```
$ ./bin/convoca-health --local
============================================
  CONVOCA HEALTH CHECK
  http://localhost:8080
  2027-01-01 11:31:37
============================================
== Convoca Core ==
  [PASS] Core :: Archivos de admin (admin-appearance.php)
  [PASS] Core :: Rate limiter cierra la cuenta en el acceso (persona P,P,P,B · 3 permitidos y el 4.º no)
  ...
============================================
  RESUMEN: 87 PASS / 0 FAIL / 7 WARN / 1 SKIP
  Cobertura: 91.6% de todo lo que había que comprobar  (1.3s)
    · de lo comprobable: 100% (87 de 87)
    · SIN comprobar: 8 (7 WARN · 1 SKIP) — no entran en la cobertura
============================================
```

Modo sitio (el mismo WordPress sin `--local`; los 12 FAIL son llamadas HTTP que no salen del
contenedor, con el motivo de transporte en el detalle y no un `(HTTP )` vacío):

```
$ ./bin/convoca-health
...
  [FAIL] Enroll :: REST /actividades público (sin respuesta: cURL error 7: Failed to connect to localhost port 8080 ...)
============================================
  RESUMEN: 75 PASS / 12 FAIL / 7 WARN / 1 SKIP
  Cobertura: 78.9% de todo lo que había que comprobar  (0.4s)
    · de lo comprobable: 86.2% (75 de 87)
    · SIN comprobar: 8 (7 WARN · 1 SKIP) — no entran en la cobertura
============================================
```

La línea `Cobertura:` cuenta **puntos de comprobación** (PASS sobre lo comprobable), no líneas de
código; WARN y SKIP no entran. Exit code 0 = sin FAIL. Exit code 1 = hay FAILs (para CI).

## Cobertura (inventario estático de puntos de comprobación)

Tabla estática de las llamadas a `hc_out`, `hc_cfg`, `hc_warn` y `hc_skip` en `health-check.php`
(la comprueba `ReadmeChecksTest`). Una ejecución concreta puede ejecutar menos —los checks de un
plugin no activo se saltan—: lo ejecutado de verdad lo dice el bloque `RESUMEN:` / `Cobertura:`.

| Componente | Checks | Valida |
|---|---|---|
| Core | 13 | archivos admin, rate limiter, REST protegido |
| Members | 12 | CPTs, shortcodes, REST, estados, alta/edición/renovación/baja |
| Enroll | 14 | CPTs, shortcodes, REST, cron, JSON-LD, poster, actividad+inscripción |
| Gateway | 16 | credenciales, clave enc:, shortcodes, webhook, páginas OK/KO, validaciones |
| Shifts | 7 | CPT, taxonomía, shortcodes, REST, CRUD |
| Publisher | 12 | canales, prefijo coherente, tabla retry, REST, async, cuenta en observar |
| Assistant | 9 | shortcode, CPTs, taxonomías, search funcional, índice, rebuild |
| Theme | 11 | FSE: patterns, theme.json, dark-mode; clásico: plantillas y home |
| Mu-plugins | 9 | sintaxis, CSP, registro de correo, Mailgun, licencias |
| Integraciones | 9 | namespaces REST, Members←Gateway, Enroll←Gateway |
| Acceso al panel | 4 | usuarios, roles, capacidades, acceso directo |
| Contratos | 3 | hooks declarados, oyentes y nombres retirados |
| Migraciones | 2 | historial de migraciones fallidas y últimas 3 entradas |
| Higiene | 4 | listas de clientes y datos de prueba |
| Seguridad | 1 | correo bloqueado en modo safe |

**Total: 126 puntos de comprobación** — llamadas a `hc_out`, `hc_cfg`, `hc_warn` y `hc_skip` en
`health-check.php`. El porcentaje que imprime la batería mide estos puntos (no líneas de código:
`coverage.yml` mide aparte el suelo de líneas de PHPUnit).

## Guardianes y herramientas

| Script | Cuándo se usa | Argumentos |
|---|---|---|
| `bin/convoca-health` | Ejecutar la batería en local o por SSH | `--path=`, `--ssh=`, `--format=`, `--local`, `--safe`, `--unsafe`, `--insecure`, `-h` |
| `bin/verificar-version.sh` | Una sola versión: cabecera/package.json, Stable tag, CHANGELOG, tag y constante | `[directorio]` |
| `scripts/check-api-freeze.sh` | La API pública no cambió frente a `api/api-v3.0.json` | `API_WS=<carpeta de repos>` |
| `scripts/api-extract.py` | Extrae el inventario de la API a `/tmp/api-inventory.json` | `WS=<carpeta>` (sin argumentos) |
| `scripts/api-freeze-update.py` | Regenera el baseline congelado tras un cambio intencionado | `--motivo "texto"` |
| `scripts/check-api-doc.py` | Las cifras de `docs/api-v3.0.md` cuadran con el código | `WS=<carpeta>` |
| `scripts/check-inventory-doc.py` | `docs/hooks-inventario.md` cuadra con `api/api-v3.0.json` | `[ruta-del-repo]` |
| `scripts/build-openapi.py` | Genera/comprueba `docs/openapi.yaml` | `--check` |
| `scripts/build-hooks-inventory-doc.py` | Genera/comprueba `docs/hooks-inventario.md` | `--check` |
| `scripts/check-colisiones.py` | Dos plugins no declaran la misma función o clase global | `ruta-repo …` |
| `scripts/check-colisiones_test.py` | Contrato del guardián de colisiones | — |
| `scripts/check-acoplamiento.py` | Un plugin no llama a clases de otro sin declararlo | `ruta-repo …` |
| `scripts/check-acoplamiento_test.py` | Contrato del guardián de acoplamiento | — |
| `scripts/check-hooks-listeners.py` | Ningún oyente interno sobre un hook retirado | `WS=<carpeta>` |
| `scripts/check-wporg-requisitos.py` | Requisitos de publicación en WordPress.org | `ruta-repo …` |
| `scripts/check-assets-vivos.py` | Ningún `.js`/`.css` viaja sin que alguien lo cargue | `[carpeta-de-repos]` |
| `scripts/check-assets-vivos_test.py` | Contrato de recursos vivos | — |
| `scripts/check-data-hygiene.py` | Ni nombres de clientes, ni dominios ajenos, ni correos sin permiso | `[raíz] [--also a,b]` |
| `scripts/check-data-hygiene_test.py` | Contrato de higiene de datos | — |
| `scripts/check-desplegado.py` | Lo desplegado coincide con lo publicado y sin artefactos de desarrollo | `[--sitios a,b] [--quiet]` |
| `scripts/check-desplegado_test.py` | Contrato del parser, la API de licencias y los artefactos de desarrollo | — |
| `scripts/check-pot-al-dia.py` | El `.pot` de cada repo está al día | `ruta-repo …` |
| `scripts/check-pot-al-dia_test.py` | Contrato del `.pot` | — |
| `scripts/check-smoke-releases.py` | El smoke del release está en verde para el último tag | `[--repos DIR] [--offline FICHERO]` |
| `scripts/check-smoke-releases_test.py` | Contrato del guardián del smoke | — |
| `scripts/check-stable-tag.py` | `Stable tag` del `readme.txt` = versión | `ruta-repo …` |
| `scripts/check-stable-tag_test.py` | Contrato del `Stable tag` | — |
| `scripts/validate-release-zip.py` | El ZIP de release no lleva artefactos y sí `LICENSE` | `fichero.zip` |
| `scripts/smoke-release-plugin.sh` | Smoke reutilizable del ZIP publicado en un WordPress limpio | `--wp-path --wp-cli --zips --expect --health-check …` |
| `scripts/svn-deploy.sh` | Despliega un ZIP por SVN a WordPress.org | `slug zip` |
| `scripts/verificar-clave-gateway.sh` | Una ejecución real mide que el check de la clave caza la rota | `SITIO_HOST SITIO_RUTA SITIO_USUARIO` |
| `scripts/verificar-clave-gateway-sonda.php` | Sonda que rompe/restaura la clave desde el guion anterior | `guardar\|romper\|restaurar\|comprobar` |
| `scripts/verificar-clave-gateway_test.py` | Contrato del guion (ssh/scp simulados) | — |
| `scripts/verificar-concurrencia-inscripcion.sh` | Prueba real de concurrencia de inscripción en un sitio | `SITIO_HOST SITIO_RUTA SITIO_USUARIO` |
| `scripts/verificar-concurrencia-inscripcion.php` | Script que ejecuta la sonda de concurrencia | `wp eval-file` |
| `scripts/prueba-cobertura.php` | Prueba en negativo del cálculo de cobertura | — |
| `scripts/scan-literal-shortcodes.php` | Escáner auxiliar de shortcodes literales | `ruta` |
| `scripts/quality-gate_test.py` | Contrato de `quality/ci-gate.sh` y `quality/measure-quality.sh` | — |
| `scripts/guardianes-cli_test.py` | Convención común de `--help` y errores de los guardianes | — |

La convención de ayuda es la misma en todos: `-h`/`--help` sale 0 con descripción y opciones; una
ruta inexistente o un argumento inválido da `ERROR: …` por stderr y código 2; `--traceback` no hace
falta para diagnosticar (no se imprime traceback en errores de uso).

## Empaquetado

Una sola fuente: `convoca-release/pack-plugin.py`, con `.distignore` y lista dura de
artefactos prohibidos. El workflow descarga ese empaquetador, genera el ZIP, lo pasa por
`scripts/validate-release-zip.py` y solo entonces lo publica. Cada release adjunta un
`.commit` por plugin para saber de qué SHA salió.

## CI

Los workflows viven en `.forgejo/workflows/` y los ejecuta Forgejo Actions:

- `.forgejo/workflows/tests.yml` — push a `main`, pull requests y `workflow_dispatch`: PHPUnit de los plugins,
  congelación de API, contratos de los guardianes, health-check local sobre un WordPress de test y e2e con Playwright.
- `coverage.yml` — suelo de cobertura.
- `quality.yml` — gate de calidad reutilizable para los demás repos.
- `release.yml` — solo `workflow_dispatch` manual (no lo dispara un tag); construye y publica los ZIP y,
  si hay credenciales de WordPress.org, despliega por SVN.
- `smoke-release-plugin.yml` — smoke reutilizable del paquete publicado.

No hay un cron diario en los workflows del repositorio: el chequeo diario de los sitios se lanza en el host
de producción y el aviso se gestiona fuera de aquí. Los secrets se configuran en Forgejo y no se listan en
el repositorio.

## Desarrollo

- `health-check.php` — la batería completa (WP-CLI `wp eval-file`)
- `bin/convoca-health` — wrapper bash (path/ssh/format)
- `observability.php` — panel de estado en vivo (cron, licencias, logs, memoria, errores, REST) vía `wp eval-file`
- Añade un check nuevo con el patrón `hc_out('Componente', 'Nombre', $condicion, $detalle)`

## Regla

Nunca añadir un check que deje residuos en la BD. Todo dato de prueba se crea
y se elimina dentro del mismo check.

## Licencia

GPL-2.0-or-later. Ver [LICENSE](LICENSE).


## Los catálogos de traducción (`.pot`), cómo se regeneran

Los `.pot` se generan a mano una vez y luego se quedan atrás — pasó en **nueve** repos del ecosistema. El
comando es el mismo en todos (mismos argumentos, para que no haya dos varas):

```
wp i18n make-pot . languages/<fichero>.pot --slug=<dominio> --domain=<dominio> \
  --exclude=node_modules,vendor,tests,.git,build,dist
```

Y `scripts/check-pot-al-dia.py` vigila que no vuelvan a desfasarse: compara la versión que el `.pot` declara
en su cabecera con la del fichero principal, y avisa si el catálogo apunta a ficheros que ya no existen
(el del tema arrastraba 133 referencias a un `build-dir/` retirado). Corre en el vigilante diario del
ecosistema, que tiene los clones locales a mano.

## El `Stable tag` del `readme.txt`, cuadrado (issue #13)

Al subir la versión de un plugin se toca la cabecera del fichero principal y el `CHANGELOG`, y el
**`Stable tag` del `readme.txt` se queda atrás** sin que nadie lo note. No es cosmético —un `Stable tag` que
no cuadra impide a wordpress.org servir los archivos correctos— y además pone **en rojo** el trabajo de
Plugin Check del repositorio, donde ese rojo ya se confundió una vez con un fallo de red.

`scripts/check-stable-tag.py` compara la versión del repo (la cabecera del fichero que declara
`Plugin Name:`, o `Version:` de `style.css` en un tema) con el `Stable tag` del `readme.txt`:

```
python3 scripts/check-stable-tag.py ~/repos/convoca-core ~/repos/convoca-members …
```

Avisa también si el readme **no trae** `Stable tag` (no se da por bueno lo que no está). Y corre en el
mismo vigilante diario que los otros tres.

**Dónde mira el instrumento, que es lo que hay que comprobar antes de creer su verde**: lee la cabecera del
fichero que declara `Plugin Name:`, no cualquier `Version:` de cualquier `*.php` del repositorio (hay
ficheros de prueba con su propia versión). Probado en negativo: un `Version: 0.0.1` en un fichero suelto no
le despista; un `Stable tag` que no cuadra, un readme sin el campo o un repo sin readme, sí le hacen caer.

### El vigilante diario, y el defecto que tenía

Los cuatro guardianes (higiene, `.pot`, colisiones y `Stable tag`) los llama
`~/.hermes/scripts/convoca-higiene.sh`. **Silencio = todo limpio**: en un job de script, stdout vacío no
entrega nada, así que un guardián que no se ejecuta se ve igual que un guardián que no encuentra nada.

El 15/10/2026 se midió que eso no era teoría: los bloques del `.pot` (duplicado) y de **colisiones** estaban
dentro del `if [ ! -f "$GUARDIAN" ]` que comprueba el guardián de higiene, así que en el camino normal —el
único que ocurre— **el de colisiones no se ejecutaba nunca**. Ahora cada guardián es independiente: que falte
uno no silencia a los demás, no hay dos copias del mismo bloque, y está probado haciendo que **cada uno
hable** cuando debe (un sandbox con una colisión, un `.pot` desfasado, un `Stable tag` descuadrado y un dato
de cliente: los cuatro mensajes aparecen).

## Qué se verifica en su lugar (sin suite de cobertura)

Batería de validación del ecosistema: no es un plugin con dominio propio, así que no lleva PHPUnit con
cobertura. Lo que se verifica es la batería misma:

```bash
./bin/convoca-health   # la batería contra un WordPress real (exit 0 = todo PASS)
npm test               # e2e con Playwright (e2e/)
```

## Smoke del paquete publicado

El CI del plugin mide el árbol del repositorio y el release mide que el ZIP lleve `vendor/` y la
versión; ninguno **instala** el ZIP. `scripts/smoke-release-plugin.sh` (llamado por
`.forgejo/workflows/smoke-release-plugin.yml`, `workflow_call`) instala en un WordPress limpio con
MariaDB los ZIP publicados de todo el ecosistema y comprueba: plugins activos con la versión del
tag, temas, la batería `health-check.php --local` sin FAILs, HTTP real (portada, login, `/wp-json/`
con los namespaces `convoca/*`, panel de administración con sesión de verdad) y el `debug.log` sin
`PHP Fatal`/`Parse`. Se engancha al `release.yml` de cada plugin como job `smoke` con
`needs: release`; está en los siete plugins (core, members, enroll, gateway, shifts, publisher y
assistant).

En local, desde convoca-dev: `scripts/smoke-artefacto.sh [slug] [tag]` hace lo mismo contra un
contenedor desechable y la base `convoca_smoke`.

## Versión

La versión vive en `package.json` (`version`), no en una cabecera de plugin: `bin/verificar-version.sh`
compara `package.json` con la primera versión de `CHANGELOG.md` y con el último tag `vX.Y.Z` (el hook
pre-commit lo ejecuta en cada commit). El release se lanza a mano con `workflow_dispatch` desde
`.forgejo/workflows/release.yml`, que recibe la versión como input; etiquetar no dispara el release
automáticamente.
