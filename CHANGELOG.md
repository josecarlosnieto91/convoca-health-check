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
