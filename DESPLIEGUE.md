# Guía de Despliegue — Génesis Profesional

Documento vivo ampliado por módulo antes de llevar cambios a producción.

### 0. Verificación obligatoria ANTES de desplegar (`php artisan despliegue:verificar`)
- `docker-entrypoint.sh` ejecuta `php artisan migrate --force` al arrancar y **aborta el arranque si alguna migración falla**.
- Por eso, **ANTES de desplegar**, ejecuta en modo solo lectura contra la base de destino:
  ```bash
  php artisan despliegue:verificar
  ```
- Comprueba si existen **BLOQUEANTES** (duplicados en `pasantes.user_id` o `personal_administrativo.user_id`, múltiples asignaciones `activa` para un mismo pasante, o índices inválidos en `pg_index.indisvalid = false`), además de roles fuera de `estudiante`/`supervisor`/`vice_decano`, administrativos sin registro activo en padrón, pasantes inactivos con pasantía `en_proceso` y correos con mayúsculas o espacios. No despliegues si reporta algún `[BLOQUEANTE]`.

---

## Notas acumuladas por bloque

### 1. Persistencia de tokens JWT revocados y límites (`CACHE_STORE=database`) — Bloques B1 y B2
- La migración `2026_12_09_000002_create_cache_and_auth_security_tables` crea las tablas `cache` y `cache_locks`, añade `email_verificado_at` y `password_cambiada_at` a `users` (sin rellenar cuentas previas), y amplía `codigos_recuperacion` (`proposito`, hash bcrypt de `codigo`, e invalidación de códigos previos en texto plano).
- En Render debe configurarse **`CACHE_STORE=database`** (alineado con `.env.example`) para que tanto la lista negra de JWT (`jwt_blacklist:*`) como los límites de tasa por correo e IP (`RateLimiter`) sobrevivan a reinicios y redespliegues.
- `ConfiguracionMiddleware` confía en cabeceras `X-Forwarded-*` de Render y Vercel (`trustProxies(at: '*')`) para resolver la IP real en los límites separados por IP y correo.
- Los estudiantes creados antes de este cambio conservan acceso aunque `email_verificado_at` sea `NULL`; los usuarios con rol `supervisor`, `vice_decano`, `admin` o `administrador` con `email_verificado_at = NULL` quedan bloqueados en login y `JwtMiddleware` hasta confirmar un código de verificación o recuperación.
- En entorno `local`, `BrevoMailService` escribe los códigos únicamente en `Mail::mailer('log')` (`storage/logs/laravel.log`) para evitar envíos a direcciones reales.
- Además, `JwtMiddleware` valida en BD en cada petición que `users.estado === 'activo'`, `personal_administrativo.estado === 'activo'` (devolviendo `403` con `codigo = CUENTA_INACTIVA`) y rechaza JWT con `iat < password_cambiada_at` (`401`).

### 2. Revisión de valores en `users.estado` y `personal_administrativo.estado` (pre-publicación)
- Verificado en PostgreSQL local (`LOWER(TRIM(estado))`, sin distinguir mayúsculas ni espacios):
  - `users.estado`: `'activo'` (`10`), `<NULL>` (`0`).
  - `personal_administrativo.estado`: `'activo'` (`4`), `'inactivo'` (`2`), `<NULL>` (`0`).
- **Pendiente obligatorio antes de publicar en producción:** ejecutar la misma consulta de auditoría sobre la base de producción para confirmar que no existan estados distintos (`NULL`, vacíos o variantes) que quedarían bloqueados por la validación estricta `=== 'activo'`.
- **BLOQUEANTE ANTES DE PUBLICAR:** **limpiar el historial de archivos personales antes de publicar** (`git filter-repo` para purgar los archivos de `storage/app/public/cvs/*`, `cv_fotos/*`, `informes/*`, `informes_finales/*` y `reportes/evidencias/*` presentes en commits antiguos como `1caa986`, `5c12a57` y `5bf0418` en ramas remotas y tag `pre-kiuwan-remediation`). Verificar que el repositorio remoto sea privado en GitHub antes de cualquier despliegue.

### 3. Checklist obligatorio de salida a producción — Cierre de B2
1. **Orden estricto para activar `CACHE_STORE=database`:** desplegar primero el código y ejecutar las migraciones manteniendo el `CACHE_STORE` actual (`file`), de modo que la tabla `cache` y `cache_locks` existan antes de leerlas; inmediatamente después cambiar `CACHE_STORE=database` en las variables de entorno de Render y reiniciar/redesplegar.
2. **Entorno y mensajería en producción:** confirmar `APP_ENV=production` y verificar que las credenciales vigentes de Brevo (`BREVO_API_KEY`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`) estén configuradas en Render (en producción nunca se usa el `log` mailer local).
3. **Prueba real de entrega de correo:** enviar un código de verificación/recuperación real a una cuenta `@ugb.edu.sv` y confirmar recepción tanto en Bandeja de Entrada como en Correo no deseado / Spam.
4. **Resolución y protección de IP real tras proxies:** detrás de Render y Vercel, comprobar que Laravel registra la IP pública real del cliente en los límites de tasa (`RateLimiter`) y validar que un cliente no pueda falsificar `X-Forwarded-For` directamente contra el servicio para evadir límites (si el origen permite conexiones directas fuera de Render/Vercel, restringir `trustProxies(at: ...)` a las IP/CIDR confiables del balanceador en lugar de `'*'`).
5. **Comando previo de vínculo en despliegue:** ejecutar `php artisan personal:vincular-usuarios` de forma repetible para poblar `personal_administrativo.user_id` por correo normalizado antes o durante la transición.
6. **Sincronización de asignaciones después de migrar:** ejecutar de forma repetible `php artisan asignaciones:sincronizar` después de las migraciones para generar filas en `asignaciones_supervision` (`estado = 'activa'`) a partir de `pasantes.supervisor_id` si faltan y verificar que no existan discrepancias entre ambos campos.
7. **Datos reales de personal administrativo:** cargar en producción los valores reales de `facultad` y `titulo` (por ejemplo `'Ing.'`, `'MSc.'`) de cada supervisor y vicedecano en `personal_administrativo` (ya que `facultad` es `nullable` sin valor fijo por defecto).

### 4. Revisiones obligatorias en producción ANTES de publicar (FASE 1)
1. **Supervisores y vicedecanos sin registro activo en `personal_administrativo`:** ejecutar la consulta de cruce en producción y revisar cuántos usuarios `supervisor` o `vice_decano` carecen de fila activa en `personal_administrativo` (similar al usuario `#2` local); **perderán el acceso** hasta contar con un registro activo en el padrón.
2. **Roles distintos de los 3 permitidos (`estudiante`/`pasante`, `supervisor`, `vice_decano`):** verificar en `users` y `personal_administrativo` que no existan cuentas con rol `admin`, `administrador` u otro rol desconocido; quedarán sin acceso.
3. **Egresados inactivos en `estudiantes`:** revisar si existen estudiantes marcados con `es_estudiante_activo = false` cuya pasantía sigue en curso (`pasantes.estado = 'en_proceso'`, permitido) o ya culminó (`sin ficha en_proceso`, bloqueado).
4. **Correos con mayúsculas o espacios:** auditar `users`, `estudiantes` y `personal_administrativo` para confirmar normalización.
5. **Correo de recuperación en producción (90 segundos):** confirmar entrega real a un buzón `@ugb.edu.sv` (incluido Spam) dentro de la ventana de **1 minuto y 30 segundos**.
6. **Extensión WEBP y EXIF en Docker (implementado en FASE 5):** `Dockerfile` migrado a `php:8.2-fpm` con `nginx`, compilando GD con `libwebp-dev` y `--with-webp`, además de la extensión `exif` (necesaria para leer y respetar la orientación de fotos tomadas con celular antes de eliminar metadatos EXIF).

### 5. Servidor de producción (`nginx` + `php-fpm`) — FASE 5
- `Dockerfile`, `docker/nginx.conf.template`, `docker/php-fpm.conf` y `docker-entrypoint.sh` reemplazan `php artisan serve` por `nginx` (frente único en `0.0.0.0:$PORT`, `worker_processes 1`, `client_max_body_size 50M` y bloqueo de acceso estático directo a `/storage/`) más `php-fpm` (`clear_env = no`, `pm = dynamic`, `pm.max_children = 4`).
- **Cálculo provisional de procesos (`4` workers PHP-FPM, pendiente de confirmar plan de Render):**
  - En contenedor base de **512 MB RAM**: SO + Nginx + PHP-FPM master consumen ~60–70 MB; 4 workers PHP-FPM a ~70 MB RSS promedio suman ~280 MB (~350 MB totales, dejando ~160 MB de margen para picos de GD/PDF).
  - En PostgreSQL: como máximo **4 conexiones simultáneas** (1 por worker activo), muy por debajo de `max_connections` típico.
  - Cuando se confirme el plan exacto de Render (RAM y plan de PostgreSQL), ajustar `pm.max_children` en `docker/php-fpm.conf` si corresponde.

---

### 6. Módulo Estudiantes Asignados y Expediente — FASES 1 a 7

#### Migraciones nuevas en producción
- `2026_12_10_000001_create_estudiantes_asignados_schema`: crea el catálogo `areas_pasantia` (8 áreas activas), la tabla `empresas`, `accesos_expediente`, las columnas `empresa_id`, `area_id`, `area_otro` y `fecha_inicio_pasantia` en `pasantes`, y `condicion` en `estudiantes`.
- `2026_12_10_000002_add_expediente_query_indexes`: crea índices `CONCURRENTLY` fuera de transacción (`$withinTransaction = false`). En PostgreSQL desactiva `statement_timeout = 0` y fija `lock_timeout = '2s'` **únicamente durante la migración** (restaurando en `finally` el `statement_timeout` configurado), verificando y descartando índices inválidos (`pg_index.indisvalid = false`), igual que `2026_12_09_000003`.
- `2026_12_10_000003_add_etag_updated_at_indexes`: crea índices `CONCURRENTLY` sobre `updated_at` de `reportes`, `informes_finales`, `pasantes`, `asignaciones_supervision`, `curriculum_vitae`, `fotos_perfil`, `empresas` y `personal_administrativo` (excluyendo `users` y `estudiantes` al no mejorar sus huellas filtradas y evitar penalizar escrituras frecuentes) para que las comprobaciones ligeras de ETag (`304`) de Vicedecanato usen `Index Only Scan` con el mismo patrón `CONCURRENTLY` + `statement_timeout = 0` solo durante la migración.
- `2026_12_10_000004_add_pg_trgm_search_indexes`: habilita `CREATE EXTENSION IF NOT EXISTS pg_trgm` y crea índices GIN trigrama (`gin_trgm_ops`) `CONCURRENTLY` sobre las expresiones exactas buscadas en `SupervisionController::estudiantes` y `SupervisionController::pasantesParaAsignacion`. Si la base gestionada no permite instalar `pg_trgm`, la migración registra advertencia en el log y continúa sin fallar para no abortar `docker-entrypoint.sh` (la búsqueda sigue funcionando sin los índices). `php artisan despliegue:verificar` reporta si `pg_trgm` está disponible y creable.
- `2026_12_10_000005_add_composite_pasante_updated_at_indexes`: crea índices compuestos `CONCURRENTLY` sobre `reportes (pasante_id, updated_at)` e `informes_finales (pasante_id, updated_at)` con el mismo patrón (`$withinTransaction = false`, `statement_timeout = 0` temporal, `lock_timeout = '2s'` y comprobación de `indisvalid = false`), permitiendo `Index Only Scan` / búsqueda indexada en las huellas ETag de supervisor y expediente sin retirar `idx_reportes_pasante_created_at`.

#### Orden obligatorio de los pasos al desplegar
1. **Verificación previa (solo lectura):** ejecutar `php artisan despliegue:verificar` contra producción antes de desplegar; corregir cualquier `[BLOQUEANTE]` reportado y verificar la disponibilidad de `pg_trgm` y cuántos pasantes tienen `estudiante_id IS NULL`.
2. **Despliegue y migraciones:** `docker-entrypoint.sh` ejecuta `php artisan migrate --force` al arrancar y aborta si alguna migración falla. Si la tabla `cache` aún no existía, desplegar y migrar primero con el `CACHE_STORE` previo y activar después `CACHE_STORE=database`.
3. **Vínculos y asignaciones (idempotentes):** ejecutar `php artisan personal:vincular-usuarios`, `php artisan pasantes:vincular-estudiantes` (llena `pasantes.estudiante_id` donde esté vacío por correo o código) y `php artisan asignaciones:sincronizar`.
4. **Revisión y normalización de empresas (`empresas:proponer`):**
   - Ejecutar primero en modo lectura `php artisan empresas:proponer` para revisar las empresas detectadas y las marcadas como `DUDOSO`.
   - Aplicar normalización con `--aplicar` únicamente después de auditar la salida; los grupos dudosos requieren confirmación explícita (`--confirmar=<n> --nombre="..."`).
5. **Carga de datos reales faltantes en base:**
   - Poblar `estudiantes.condicion` (`'estudiante'` o `'egresado'`) en el padrón real.
   - Registrar/verificar las `empresas` reales y la `facultad` y `titulo` en `personal_administrativo`.
6. **Prueba de concurrencia pendiente hasta Docker:** la prueba con muchos usuarios simultáneos queda pendiente hasta levantar la app con Docker (`nginx` + `php-fpm`), ya que en local `php artisan serve` atiende una petición a la vez y arrojaría resultados engañosos.

