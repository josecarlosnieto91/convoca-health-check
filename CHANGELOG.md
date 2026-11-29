## 1.0.4 — 2026-11-29

- **La lista de higiene no se escanea a sí misma**: al ejecutarse desde `/usr/local/bin`, el fichero de
  términos quedaba dentro de la raíz auditada y se encontraba sus propias palabras. Se excluye por nombre.

## 1.0.3 — 2026-11-29

- **Baja del socio de prueba**: nacía en `pendiente_pago` y la máquina de estados rechaza
  `pendiente_pago → baja_solicitada` (HTTP 409). Ahora se activa antes de la baja. Prueba de orden
  activación → baja.

# Historial
