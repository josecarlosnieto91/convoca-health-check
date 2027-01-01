# Convoca API Pública v3.0 — Declaración de congelación

**Fecha de congelación:** 2026-08-07
**Estado:** 🔒 CONGELADA

Esta API es pública y estable. Cualquier cambio (añadir, renombrar o eliminar
hooks, REST endpoints, shortcodes) requiere actualizar el baseline
`api/api-v3.0.json` de forma explícita y con justificación.

## Inventario congelado

| Recurso | Cantidad |
|---------|----------|
| Hooks | 297 |
| REST endpoints | 60 |
| Shortcodes | 29 |
| Meta keys | 300 |
| Opciones | 88 |
| **Total elementos API** | **386** (hooks+REST+shortcodes) |

> Estos números **se comprueban**: `scripts/check-api-doc.py` los compara con el inventario real y el
> job `api-freeze` del CI cae si no cuadran. Antes no los miraba nadie, y el documento llegó a declarar
> 164 hooks y 243 elementos cuando la realidad era 202 y 281 (corregido en la pasada 11 del gauntlet).

## Mecanismo de verificación

- **Local:** `bash scripts/check-api-freeze.sh`
- **CI:** job `api-freeze` en `tests.yml` (corre en cada push)
- El script regenera el inventario desde el código y lo compara con
  `api/api-v3.0.json`. Si difiere → FAIL.

## Documentación generada automáticamente

| Documento | Fuente | Regenerar con |
|-----------|--------|---------------|
| `docs/openapi.yaml` | Código REST | `python3 scripts/build-openapi.py` (usa `api-extract.py`; `--check` valida) |
| `docs/hooks-inventario.md` | Inventario `api/api-v3.0.json` | `python3 scripts/build-hooks-inventory-doc.py` (`--check` valida) |

> Toda la documentación sale del código. No se mantiene a mano.

## Namespaces REST

| Namespace | Plugin |
|-----------|--------|
| `convoca/v1` | core (rate limiter, assistant search, admin metrics) |
| `convoca-members/v1` | members (21 endpoints: perfil, alta, renovar, certificados) |
| `convoca-enroll/v1` | enroll (12 endpoints: actividades, inscripciones, checkin) |
| `convoca-gateway/v1` | gateway (redsys notify, estado) |
| `convoca-shifts/v1` | shifts (6 endpoints: turnos, CRUD) |
| `convoca-publisher/v1` | publisher (3 endpoints: test, status, publish) |

## Cambios deliberados

### 2026-09-23 — la funcionalidad de interfaz pasa del mu-plugin de un sitio a los plugins

Motivo: el theme usaba seis shortcodes que sólo registraba un mu-plugin privado de un sitio, así
que «plugins Convoca + theme» no pintaba cabecera, pie ni fecha de evento.

| Cambio | Elemento | Dónde |
|--------|----------|-------|
| Añadido | `[convoca_menu]`, `[convoca_socials]`, `[convoca_cuando]`, `[convoca_donde]`, `[convoca_relacionadas]`, `[convoca_stats]` | convoca-core |
| Añadido | `convoca_social_links`, `convoca_site_stats`, `convoca_event_meta_legacy_keys` | convoca-core |
| Retirado | `convoca_theme_stats` → `convoca_site_stats` | convoca-theme → convoca-core |
| Retirado | `convoca_theme_social_instagram/facebook/youtube/handle` → `convoca_social_links` | convoca-theme → convoca-core |

Los elementos añadidos son compatibles (nadie los consumía antes de existir). Los retirados estaban
en el theme y su sustituto está en Core: se cambian en los sitios en el mismo despliegue (`convoca_social_links`
alimenta tanto el shortcode como los tokens del pie).

### 2026-09-23 — el extractor ya no lee artefactos de compilación

`build-dir/` del theme es una copia del código: al leerlo, el inventario declaraba hooks y shortcodes
que el fuente ya no tenía y la comparación con el baseline se hacía contra fantasmas. Excluido en
`scripts/api-extract.py`.

### 2026-10-14 — tres hooks aditivos de la identidad y del alta sin métodos de pago

Motivo: la pasada 9 del gauntlet hizo dos cosas que añaden gancho público y no lo reflejaron en el
inventario congelado, así que el job `api-freeze` estuvo en rojo desde entonces (lo cazó el CI de la
pasada 10, no una lectura).

| Cambio | Elemento | Dónde |
|--------|----------|-------|
| Añadido | `convoca_members_nombre_entidad` | convoca-members (`Identidad::nombre_entidad()`) |
| Añadido | `convoca_members_documento_url` | convoca-members (`Identidad::enlace_documento()`) |
| Añadido | `convoca_gateway_volver_url` | convoca-gateway (`Payment_Handler`) |

Los tres son **compatibles**: nadie los consumía antes de existir. Los dos primeros sacan de la
plantilla el nombre de la entidad y las URLs de sus documentos (que estaban hardcodeadas y con el
cliente real dentro); el tercero da salida a la pantalla del alta cuando no hay ningún método de pago
configurado, que antes era un callejón sin salida.

> Nota para la próxima vez: este gate vive en el CI de `convoca-health-check`, así que no avisa en el
> momento de añadir el hook en `members` o `gateway` — solo cuando algo empuja a health-check. Un
> cambio de API se comprueba a mano con `bash scripts/check-api-freeze.sh` **antes** de dar la pasada
> por cerrada.

### 2026-10-14 — el extractor aprende a leer constantes, y la documentación deja de poder mentir

Motivo: el job `api-freeze` protegía un inventario **que no era el real**. Dos agujeros, los dos del
mismo instrumento:

1. **Cuatro hooks de cron no estaban inventariados** porque su nombre es una **constante de clase**
   (`const CRON_HOOK = 'convoca_publisher_retry_event'`) y el extractor solo miraba literales. Son
   precisamente los que más duele perder de vista: un gancho programado que se renombra sin actualizar
   el inventario deja **el evento en cola sin nadie escuchando**, y nada lo delata.
   Añadidos: `convoca_security_digest` (core), `convoca_publisher_retry_event`,
   `convoca_publisher_scheduled_publish` y `convoca_publisher_apply_spacing` (publisher).
2. **Un fantasma dentro**: `apply_filters( 'convoca_document_theme_' . $suffix )` es un **prefijo**, no un
   hook, y estaba congelado como si lo fuera. El extractor ahora lo distingue y no lo inventaria.

Y en el mismo movimiento, lo que hacía posible que esto pasara desapercibido: **nadie comprobaba los
números que el documento declara**. `docs/api-v3.0.md` decía 164 hooks y 243 elementos cuando la
realidad era 202 y 281. Ahora `scripts/check-api-doc.py` (job `api-freeze`, con su negativo probado)
compara la tabla del documento con el inventario real y cae si no cuadra.

| Cambio | Elemento | Dónde |
|--------|----------|-------|
| Añadido al inventario | `convoca_security_digest` | convoca-core |
| Añadido al inventario | `convoca_publisher_retry_event`, `convoca_publisher_scheduled_publish`, `convoca_publisher_apply_spacing` | convoca-publisher |
| Retirado del inventario | `convoca_document_theme_` (era un prefijo, no un hook) | convoca-core |
| Corregido | tabla «Inventario congelado» (164→205 hooks, 243→284 elementos, 239→248 meta, 85→88 opciones) | docs/api-v3.0.md |
| Añadido | filtro `convoca_email_from` en el núcleo (206→**206** hooks, 284→**285** elementos): el punto único para cambiar el remitente de todos los correos. Es aditivo y lo cazó el guardián de congelación al minuto | convoca-core 2.3.26 |
| Añadido | meta `_convoca_last_regenerate_at` (285→**286** meta keys), el cerrojo de reenvío del enlace de pago (auditoría 2026-12, gateway#57) | convoca-gateway |
| Añadido | 6 metas y 1 opción de la tanda de arreglos de la auditoría 2026-12: `_convoca_pendiente_desde` (enroll), `_convoca_charge_unknown` y `_convoca_email_sin_verificar` (gateway), `_convoca_incidencia_pago` (members), `_convoca_publisher_ig_post_id` y `_convoca_publisher_revisar_` (publisher), y `convoca_gateway_receipt_seq_` (opción del contador de recibos). 286→**292** meta keys, 93→**94** opciones | enroll, gateway, members, publisher |

Los cuatro añadidos son **compatibles**: existían y se disparaban, solo faltaban en la lista.

### 2026-10-21 — el reparto entre el vocabulario (Core) y las personas (Members)

Se añaden dos filtros y se retira la creación de roles de los addons. El modelo queda así:

- **El vocabulario es del producto.** Los roles `socio`, `voluntario_aprobado` y `monitor_actividad`, y sus
  capacidades, los crea y los mantiene `Convoca\Core\Capabilities`. Ningún addon crea roles ni les añade
  capacidades: cuando lo hacían tres a la vez, `add_role()` no pisaba el rol existente y el que llegaba
  segundo no añadía nada, así que los roles se quedaban a medias según el orden de activación.
- **Las personas son de Convoca Members.** Quién es voluntario aprobado, quién es monitor y quién puede
  acreditar horas lo contesta él. Antes lo averiguaba cada plugin leyendo roles por su cuenta, y por eso en
  un sitio **sin** gestión de personas aparecían personas asignables de la nada.

Los dos contratos, con **valor por defecto vacío/negativo a propósito**:

| Filtro | Quién pregunta | Quién contesta | Por defecto |
|---|---|---|---|
| `convoca_can_credit_hours` | `Hour_Ledger` (el libro de horas) | Members, con su regla de acreditación | `false`: no se acredita |
| `convoca_shifts_personas_asignables` | Shifts (selectores, auditoría, estadísticas) | Members, con fichas y aprobaciones | `array()`: nadie asignable |

Es la regla de producto de JC (21/10/2026): **sin gestión de personas no se asignan personas ni se
acreditan horas**, y el turno se marca realizado igual. El incumplimiento por defecto es a propósito: si
nadie contesta, el sistema no inventa personas.

Efecto en el inventario: 240 → **244 hooks** (2 dispara + 2 escucha) y 328 → **332 elementos**.

### 2026-10-21 — la identidad del socio también es un contrato (punto 4)

Cuatro sitios de Convoca Enroll necesitaban saber si había un socio con la sesión abierta, y la prioridad
de una inscripción vivía **dentro** de un `class_exists( '\Convoca\Members\Process_Member' )` con treinta
líneas de lógica. Cada uno con su camino de reserva detrás: dos comportamientos que había que mantener
sincronizados según qué estuviera instalado.

Ahora el núcleo pregunta y contesta quien gestiona los socios:

| Filtro | Quién pregunta | Quién contesta | Por defecto |
|---|---|---|---|
| `convoca_member_identity` | `Core\Member_Identity` | Members, con su sesión | `autenticado: false`, `member_id: 0`, `datos: []` |
| `convoca_member_priority` | `Core\Member_Identity` | Members, resolviendo la ficha y su cuota | `true` (prioridad concedida) |

Los dos valores por defecto son **el comportamiento de hoy sin gestión de socios**, así que el refactor no
cambia nada en ninguna de las dos configuraciones. La respuesta de identidad se guarda durante la petición
y no más (la sesión vive en un transient): tras un login o un logout en la misma carga se llama a
`Member_Identity::olvidar()`.

Efecto en el inventario: 244 → **248 hooks** (2 dispara + 2 escucha) y 332 → **336 elementos**.

### 2027-01-01 — dos opciones nuevas del banco 2027 (83 → 85)

Motivo: al fusionar en `main` las ramas del banco 2027 de `convoca-core` y `convoca-gateway`, el
inventario real de opciones (`convoca_*`) pasa de 83 a **85**. Ningún hook, endpoint REST,
shortcode ni meta key cambia (294 / 60 / 29 / 300).

| Cambio | Elemento | Dónde |
|--------|----------|-------|
| Añadido al inventario | `convoca_rewrite_version` (marca de versión de reglas de reescritura) | convoca-core 2.6.7 |
| Añadido al inventario | `convoca_gateway_diagnostic_cache` (caché del diagnóstico de la pasarela) | convoca-gateway 2.16.55 |
| Corregido | tabla «Inventario congelado» (opciones 83 → **85**) | docs/api-v3.0.md |

`api/api-v3.0.json` (baseline congelado de hooks, REST y shortcodes) no cambia.

### 2027-01-01 — tres filtros del tema y tres opciones del banco 2027 (297 hooks, 88 opciones)

Motivo: al fusionar en `main` los merges del banco 2027 del 1/1/2027 el job `API v3.0 freeze` cayó
(`convoca-theme` mergeó **#83** a las 18:15:09, `0a7d091`; `convoca-members` fusionó su rama del banco
a las 18:46:10, `18a4a81`). El inventario real pasa de 294 a **297 hooks**, de 85 a **88 opciones** y
de 383 a **386 elementos**. REST (60), shortcodes (29) y meta keys (300) no cambian.

| Cambio | Elemento | Dónde |
|--------|----------|-------|
| Añadido | `convoca_theme_contact_email` (filtro del token `{contact_email}`) | convoca-theme (`functions.php`, `patterns/contact-banner.php`) |
| Añadido | `convoca_theme_hay_plugin_seo` (¿hay Yoast / Rank Math / AIOSEO?) | convoca-theme (`functions.php`) |
| Añadido | `convoca_theme_meta_description` (descripción propia si no hay plugin de SEO) | convoca-theme (`functions.php`) |
| Añadido al inventario | opción `convoca_templates_reset_lock` (cerrojo de una hora del restablecimiento de plantillas) | convoca-theme |
| Añadido al inventario | opciones `convoca_email_templates_locale` y `convoca_email_templates_version` (idioma y versión de las plantillas de correo guardadas) | convoca-members |
| Corregido | tabla «Inventario congelado» (hooks 294 → **297**, opciones 85 → **88**, elementos 383 → **386**) | docs/api-v3.0.md |

Los tres filtros son **compatibles**: existían en el tema y se disparaban; solo faltaban en la lista.
El baseline `api/api-v3.0.json` se regeneró con `scripts/api-freeze-update.py` y `docs/hooks-inventario.md`
con `scripts/build-hooks-inventory-doc.py`; el detalle por hook del baseline refleja además los ficheros
y oyentes de los merges del banco 2027 de `enroll`, `gateway` y `members` (sin altas ni bajas de hooks).

## Reglas para cambios futuros

1. **Añadir** un hook/endpoint/shortcode: permitido (no rompe compatibilidad),
   pero hay que actualizar el baseline + docs.
2. **Renombrar**: requiere deprecación (ver política v3.0 en wiki) — mantener
   el nombre viejo como alias 1 versión.
3. **Eliminar**: solo en MAJOR version, tras deprecación.
4. El job `api-freeze` del CI fallará si el baseline no se actualiza.
