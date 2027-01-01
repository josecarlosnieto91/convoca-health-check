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

```
============================================
  CONVOCA HEALTH CHECK
  https://demo.getconvoca.app
============================================
== Convoca Core ==
  [PASS] Core :: Archivos de admin (admin-appearance.php)
  [PASS] Core :: Rate limiter bloquea abuso (persona P,P,P,B · conexión bloquea en la 24 de 24)
  ...
== Integraciones ==
  [PASS] Integraciones :: 6 namespaces REST
  [PASS] Integraciones :: Members←Gateway activa membresía (estado=activo cuota=activa)
  [PASS] Integraciones :: Enroll←Gateway confirma inscripción (estado=confirmada)
============================================
  RESUMEN: <N> PASS / <N> FAIL / <N> WARN  (5.3s)
  (no se declara «cobertura»: la batería no mide líneas; cuenta puntos de comprobación)
============================================
```

Exit code 0 = todo PASS. Exit code 1 = hay FAILs (para CI).

## Cobertura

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
`health-check.php`. Algunas son condicionales: la salida real puede ejecutar menos y lo dice en su
resumen. No se publica un porcentaje de cobertura porque la batería no mide líneas de código.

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
