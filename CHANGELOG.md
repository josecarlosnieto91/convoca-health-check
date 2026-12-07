## 1.0.9 — 2026-12-07

### Un rojo falso en el chequeo diario

- **`REST /turnos` pide el rango que la ruta exige.** Desde shifts#54 la ruta contesta 400 sin
  `start`/`end` (a propósito: un anónimo descargaba todo el histórico). El check la llamaba sin
  parámetros, así que el chequeo diario de la demo llevaba días en rojo por pedir algo imposible —y,
  de paso, no medía la consulta—. Ahora envía una semana de rango y un 400 sigue siendo un fallo.

## 1.0.8 — 2026-12-07

### El chequeo que medía el servidor en vez del permiso

- **La protección REST se mide por dentro cuando no hay servidor (#47, #61).** En modo local el check
  pedía `home_url()` por HTTP: en el CI no hay servidor detrás, así que el resultado era «sin
  respuesta» y el job se quedaba en rojo por un puerto cerrado, no por un defecto del producto. En
  modo local se despacha la petición con `rest_do_request()`, que es donde vive el permiso de la
  ruta; si la ruta no está registrada, se informa del motivo (un `WP_Error` no tiene `get_status()`).

## 1.0.7 — 2026-12-07

### Falsos verdes

- **La protección REST ya no depende del modo (#47).** Era `hc_cfg`, que en modo local degrada un
  fallo a WARN —y los WARN no hacen fallar el exit code—: un endpoint de administración **abierto**
  en un sitio local pasaba el CI. Que un sitio sea local no hace menos grave que sus métricas estén en
  abierto. Y se distingue «el sitio no responde» de «responde y no está protegido»: con `WP_Error` el
  código era `''` y se leía igual que un endpoint desprotegido.
- **El fallo de transporte cuenta (#57).** Un endpoint inalcanzable pintaba ⚠️ y **no** sumaba a los
  fallos. Y un 401 solo cuenta como «protegido» si trae `Content-Type: application/json` **y** un
  `code` de WP REST: un 401 con HTML es un WAF por delante y no dice nada del endpoint.

### Memoria y barridos

- **La cola del `debug.log`, no el fichero (#56).** `file()` cargaba el log entero para quedarse con
  diez líneas; un `debug.log` de producción puede tener cientos de MB y la comprobación podía agotar
  el `memory_limit`. Ahora se leen los últimos 256 KB con `fseek`. Y **cuenta**: un fatal reciente es
  fallo, y cinco o más avisos también.
- **El barrido de higiene, acotado (#52).** La marca `convoca-hygiene-ignore` exime **solo con
  motivo** tras los dos puntos —el comentario ya lo decía, el código solo miraba si estaba—; límite de
  2 MB por fichero; `SKIP_DOTS`; y `/dist/` y `/build/` fuera, como `/build-dir/`.

### Rutas y datos

- **El webroot del log de correo, bien comparado (#55).** `realpath()` de un directorio inexistente es
  `false`, `strpos('', …)` da `false` y `0 !== false` es `true`: salía «fuera del webroot». Y
  `/var/www/html2` contiene el prefijo `/var/www/html`, así que un directorio fuera salía «DENTRO».
- **El destinatario se enmascara (#54).** La salida acaba en un log de CI o pegada en un chat; para
  saber que se bloqueó un correo no hace falta saber a quién iba: `a***@asociacion.org`.

### SQL y ejecución

- **`SHOW TABLES LIKE` con `prepare` y `esc_like` (#51).** `_` es comodín de LIKE, así que una
  instalación con prefijo no estándar daba falsos positivos; y el valor iba interpolado.
- **`eval-file` lanza excepción en vez de `exit` (#61).** `exit` corta el proceso de WordPress a media
  carga y se salta lo que otros plugins tengan pendiente al cerrar. WP-CLI captura la excepción y sale
  con 1: el mismo resultado para quien mira, sin dejar nada a medias.

### Pruebas

158 pruebas, 364 aserciones.

## 1.0.6 — 2026-12-07

### Falsos verdes

Un check que dice PASS cuando el sistema esta roto es peor que no tenerlo: alguien se apoya en el.

- **El webhook ya no pasa con cualquier cosa (#48).** La condicion era `$code !== 404`, asi que daban
  PASS un 500, un 200 y hasta un 0 (error de transporte: `wp_remote_retrieve_response_code()` devuelve
  0, y `0 !== 404` es `true`). Ahora: 404 no existe; 2xx acepta un POST sin firma; 5xx el servidor
  falla; 400/401/403/422 rechaza sin firma, que es lo correcto; sin respuesta, WARN.
- **`Token de licencia no vacio` dice lo que mide (#62).** Comprobaba que la cadena no estuviera vacia
  y nada mas: una cadena inventada o caducada pasaba igual. Se llama ahora «configurado (sin
  verificar)», porque verificarlo de verdad es llamar al servidor de licencias y un fallo de red
  pintaria el sitio en rojo. Si la longitud no cuadra, avisa.
- **`Sintaxis de los MU activos` tampoco promete que carguen (#63).** `token_get_all( ..., TOKEN_PARSE )`
  no ejecuta nada: no ve una clase que no existe ni un metodo que falta. El nombre lo dice.

### Datos personales en la salida

- **Sin muestras de la clave de Redsys (#53).** Se imprimian los ocho primeros caracteres del valor
  guardado (`enc:` mas cuatro del texto cifrado) y el codigo de comercio. Eso acaba en `hc_results` y en
  los registros del CI. Ahora se dice si hay clave y cuanto mide.
- **Sin caracteres de control (#64).** Un `\r` o una secuencia ANSI dentro de un titulo de licencia o
  de una linea de log puede reescribir la linea del terminal: un FAIL que se pinta y luego se borra deja
  el registro diciendo PASS. Se limpian al imprimir, en `hc_out`/`hc_warn`/`hc_skip`.

### Concurrencia

- **El lock del chequeo es unico por ejecucion (#49).** Con `'hc_lock'` fijo, el cron y alguien
  lanzandolo a mano se peleaban por el mismo nombre: la segunda ejecucion daba un FAIL espurio, y un
  lock residual la dejaba sin liberar nada.
- **La limpieza del limitador comprueba lo que borra (#50).** Si el DELETE falla, la clave se queda y la
  siguiente ejecucion mide un contador ya gastado. Ahora se verifica y se avisa.

### Coste y ruido

- **Un solo GET a la pagina de actividad (#66).** Eran dos peticiones identicas seguidas para mirar dos
  cosas del mismo HTML.
- **El escaneo de shortcodes va por lotes (#59).** `posts_per_page => -1` cargaba todos los contenidos
  del sitio de golpe.
- **Y usa `get_shortcode_regex()` (#60).** La regex propia no sabia de `[[tag]]` (que WordPress no
  ejecuta) ni de los atributos JSON de los bloques de Gutenberg: falsos positivos mandando a revisar
  paginas que estaban bien.
- **Los ficheros ilegibles se avisan (#65).** Con `@file_get_contents` se saltaban en silencio y un
  barrido a medio hacer parecia un arbol limpio.

### Documentacion

- La tabla del README vuelve a cuadrar con el codigo: 120 puntos de comprobacion.

## 1.0.5 — 2026-12-06

- **Los flujos con datos de prueba limpian también si revientan a mitad (#42).** Miembro, actividad,
  inscripción, pagos y sesión se borran en un `finally`; si `wp_insert_post` devuelve error o 0, el
  check lo dice y no sigue construyendo sobre un id inválido.
- **La cuenta WP solo se borra si la creó este run (#43).** Antes bastaba el correo `hc.int@example.com`;
  ahora se comprueba que no existiera antes de empezar la batería.
- **El arnés de concurrencia ya no borra por patrón amplio (#44).** La actividad se marca como de
  pruebas, `borrar` exige esa marca y el barrido de restos acota `meta_key = '_convoca_email'`.
- **La sonda de la clave del gateway no rompe los pagos por descuido (#45).** Exige `CONVOCA_HC_SONDA=1`,
  no rompe si no hay copia guardada, cifra con AES-GCM y el trap del orquestador restaura los ajustes.
- **TLS verificado por defecto (#46).** Las llamadas HTTP de la batería comprueban el certificado; solo
  se desactiva con `--insecure` o `CONVOCA_HC_INSECURE=1`.

## 1.0.4 — 2026-11-29

- **La lista de higiene no se escanea a sí misma**: al ejecutarse desde `/usr/local/bin`, el fichero de
  términos quedaba dentro de la raíz auditada y se encontraba sus propias palabras. Se excluye por nombre.

## 1.0.3 — 2026-11-29

- **Baja del socio de prueba**: nacía en `pendiente_pago` y la máquina de estados rechaza
  `pendiente_pago → baja_solicitada` (HTTP 409). Ahora se activa antes de la baja. Prueba de orden
  activación → baja.

# Historial
