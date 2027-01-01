# SonarQube local — estado y uso

## Estado: parado a propósito

El stack (`convoca-sonar` + `convoca-sonar-db`) está **detenido desde el 13/12/2026** por decisión
de JC. Los volúmenes de datos se conservan intactos.

Motivo: el último análisis de los 12 proyectos es del **26/10/2026**. Desde entonces el único trabajo
del motor eran las purgas de histórico diarias, y ocupaba 1,2 GiB de RAM en Cassiopeia. La puerta de <!-- convoca-hygiene-ignore: documento operativo interno; Cassiopeia es el host de desarrollo, no un cliente -->
calidad real es el **ratchet** de `.github/workflows/quality.yml` (PHPMD + gitleaks + semgrep), que sí
corre en CI. Sonar queda como foto periódica, no como puerta.

No se puede integrar en el CI de GitHub: escucha en `127.0.0.1:9000` de Cassiopeia y un runner alojado <!-- convoca-hygiene-ignore: documento operativo interno; Cassiopeia es el host de desarrollo, no un cliente -->
no lo alcanza. Integrarlo exigiría exponerlo por túnel, que no compensa.

Los contenedores tienen `restart: unless-stopped` y se pararon a mano, así que **no vuelven tras un
reboot** (comprobado con `podman ps -a --filter should-start-on-boot=true`). Si alguna vez se recrean
con `podman compose up`, esa política vuelve a aplicar.

## Arrancar y parar

```bash
cd ~/repos/convoca-health-check/quality/sonar
podman compose up -d      # levantar
podman compose down       # parar (NUNCA con -v: borraría los volúmenes)
```

`podman-compose` no está instalado; `podman compose` usa el provider de `docker-compose`.

## Analizar

Con el stack arriba, desde la raíz del repo:

```bash
./quality/run-sonar.sh                      # los 11 repos por defecto
./quality/run-sonar.sh convoca-core         # uno concreto
```

Deja medidas, gate, vulnerabilidades y el log del scanner en `quality/sonar/reports/<fecha>/`.
El proyecto en Sonar se llama igual que el repo. Si el repo tiene `build/coverage.xml`, lo usa.

## Datos y credenciales

- Volúmenes: `sonar_sonar_data`, `sonar_sonar_db`, `sonar_sonar_extensions`, `sonar_sonar_logs`.
- Ojo al medirlos: `du` como usuario del host devuelve 0 porque el contenido es del UID del contenedor.
  La cifra buena es `podman unshare du -sh <ruta>`.
- Contraseña de la BD: `pass show convoca/sonar-db` (el `.env` de este directorio está en `.gitignore`).
- Token del scanner: `pass show convoca/sonar-token`.
- Administrador de la interfaz: `pass show sonar-admin`.
