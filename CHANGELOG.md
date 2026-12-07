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
