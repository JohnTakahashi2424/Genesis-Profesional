# Deuda Técnica y Riesgos Aceptados — Génesis Profesional

## 1. Riesgos aceptados (FASE 1: Acceso)

- **Registro sin verificación de titularidad por código (Prioridad alta — riesgo aceptado):**
  > El registro no comprueba que la persona sea dueña del correo. Quien conozca un correo del padrón sin cuenta puede registrarlo con su propia contraseña, incluidos supervisores y vicedecanos.

- **Enumeración de cuentas en el login (`404` vs `401`) (Decisión conservada de `main`):**
  > El login responde `404` cuando la cuenta no existe y `401` cuando la contraseña es incorrecta; eso permite saber qué correos tienen cuenta en la plataforma.

## 2. Valores fijos heredados en otros módulos (fuera de alcance del plan actual)

- **[PRIORIDAD ALTA] Respaldo de ID de usuario `1` en `src/components/CvModulo.vue` (líneas `103` y `655`):**
  Usa `usuario.value.id || usuario.value.user_id || u.id || 1`; si falta el ID en sesión, consulta o envía peticiones con `id = 1`.
- **Encabezados institucionales y textos de ejemplo fijos en módulos estudiantiles:**
  - `src/components/InformeFinalDetalle.vue` (líneas `16-24`, `156`, `208-248`): textos por defecto (`defaultPresentacion`, `defaultGeneralidades`, `defaultProcedimiento`, `defaultDescripcionEmpresa` con `'CASS es una organización...'`, `defaultDescripcionPasantia`) y texto fijo `FACULTAD DE CIENCIA Y TECNOLOGÍA`.
  - `src/components/ReportesModulo.vue` (líneas `492-496`, `1233`, `1747`): textos de ejemplo precargados y encabezado fijo `FACULTAD DE CIENCIA Y TECNOLOGÍA`.
  - `src/components/InformeFinalFormulario.vue` (línea `496`): encabezado fijo `FACULTAD DE CIENCIA Y TECNOLOGÍA`.
  - `src/components/PasantePanel.vue` (línea `46`), `src/utils/pasantia.js` (línea `6`), `app/Http/Controllers/CvController.php` (líneas `49` y `61`): fallback `'Usuario'` cuando falta el nombre.

## 3. Reglas pendientes de cierre en módulos fuera de alcance (FASE 3)

- **Regla única de finalización de pasantía (`pasantes.estado = 'completada'`):**
  En `app/Http/Controllers/SupervisionController.php`, `resumen()` y `esPasanteFinalizado()` consideran finalizado únicamente cuando `pasantes.estado` es `'completada'` (se retiraron las reglas anteriores basadas en `fase4_informe_final` o existencia de un `InformeFinal` aprobado). El módulo de informes debe actualizar `pasantes.estado` al completar o revertir la aprobación del informe final.
- **Cambio manual de estado del pasante (`PATCH /api/supervision/estudiantes/{pasanteId}/estado`):**
  Se retiró el botón `Marcar finalizado` / `Reabrir proceso` en `src/components/SupervisorPanel.vue` y se restringió el endpoint únicamente a `vice_decano`. Queda pendiente evaluar si en el módulo de informes/expediente se elimina o traslada completamente esa ruta.
- **Vistas de Progreso académico y Reportes en supervisión temporalmente en "Próximamente":**
  El código previo de ambas pantallas se movió intacto a `src/components/SupervisorProgreso.vue` y `src/components/SupervisorReportes.vue` (sin importarlos todavía en `SupervisorPanel.vue`) mientras ambas secciones muestran `ProximamenteModulo.vue` y no invocan `/api/supervision/progreso` ni `/api/supervision/reportes`. Se retomarán en el módulo correspondiente.
- **Sobrescritura de fases del pasante en `GET /api/pasante/estado` (`app/Http/Controllers/PasantiaController.php`):**
  Al abrir el panel del estudiante, `obtenerEstado()` recalcula y persiste columnas de fases en la tabla `pasantes` mediante escritura dentro de una petición `GET`. Queda intacto por estar el módulo estudiantil fuera de alcance; las fases mostradas al supervisor y vicedecano se calculan en un único punto en `App\Services\ExpedientePasanteService`.
- **Creación de fichas `pasantes` en `POST /api/supervision/asignar` (corregido en FASE 2):**
  Se eliminó `sincronizarEstudiantesRegistradosComoPasantes()` de `GET /api/supervision/pasantes-asignacion` (`SupervisionController::pasantesParaAsignacion`), dejándolo estrictamente en solo lectura sobre usuarios activos con rol estudiante/pasante. La ficha en `pasantes` ahora se crea de forma atómica dentro de la transacción de `POST /api/supervision/asignar` si el usuario aún no la tiene.

## 4. Deuda técnica y pendientes del módulo Estudiantes Asignados (FASE 7)

- **`public/assets` con 279 archivos compilados rastreados en Git (Pre-FASE 7):**
  `public/assets` tiene 279 archivos `.js`/`.css` compilados dentro de Git aunque `/public/assets/` ya figura en `.gitignore`. Queda pendiente limpiarlos aparte con `git rm --cached`, revisando antes que ni Render ni Vercel los necesiten (`vercel.json` publica desde `dist/`).

- **Íconos SVG pendientes de exportar desde Figma (usando inline `<svg>` temporal):**
  - En `src/assets/icons/` ya están exportados y limpios: `panel.svg`, `estudiantes.svg`, `progreso.svg`, `reportes.svg`, `cerrar-sesion.svg`, `logo-ugb.webp`, `persona.svg`, `flecha-filtro.svg`, `historial.svg`, `enlace-cadena.svg`, `abrir-enlace.svg`.
  - Faltan por exportar desde Figma (actualmente `<svg>` inline):
    - `SupervisorEstudiantesLista.vue`: lupa de búsqueda rápida y ojo del botón `"ver detalles"` (tabla y tarjetas móvil).
    - `SupervisorExpediente.vue`: empresa (maletín), área de pasantía, pin de dirección, correo (sobre), teléfono, educación (birrete), idiomas (bandera), sobre mí, conocimientos, valores profesionales, certificados, logros, e íconos de estado en historial (`Aprobado` / `En revisión`).
    - `SupervisorPanel.vue`: ícono de agregar pasante (`+`) en la opción `"Asignar pasantes"` del menú de vicedecano.

- **Medición de rendimiento tras cierre de FASE 7 (`genesis_test`, 5.000 pasantes / 50.000 reportes, 50 iteraciones tras 5 de calentamiento):**
  - Los 7 endpoints en respuesta `200` cumplen `p95 < 300 ms` (`53.55–250.71 ms`) tras aplicar `COUNT(*) OVER()` en `estudiantes` y `pasantes-asignacion`, `UNION` indexable con `pg_trgm`, vinculación directa `pasantes.estudiante_id`, CTE único (`WITH mis_pasantes`) en la huella del supervisor, índices `updated_at` (`2026_12_10_000003`, excluyendo `users` y `estudiantes`) e índices compuestos `(pasante_id, updated_at)` en `reportes` e `informes_finales` (`2026_12_10_000005`, con los que `Resumen (supervisor)` pasa a `p50 = 18.21 ms` / `p95 = 28.34 ms` en `304`).
  - **`GET /api/supervision/resumen` (`304`, `vice_decano`) — `p50 = 28.68 ms`, `p95 = 55.54 ms` (+11.1% sobre la meta de `50 ms`):** la huella ejecuta 8 agregados escalares globales (incluyendo `50.000` filas de `reportes` vía `Index Only Scan` + `JwtMiddleware`); aunque `p50` es `28.68 ms`, la cola `p95` roza `55 ms` en PostgreSQL local bajo carga de 50 iteraciones seguidas.

## 5. Pendientes de Épica 1: Ayuda del Producto

- **Revisión UX/UI del contenido inicial de ayuda (`database/migrations/2026_12_11_000002_seed_ayuda_articulos_iniciales.php`):**
  Los textos iniciales fueron redactados en lenguaje no técnico reflejando las pantallas actuales (`todos`, `estudiante`, `supervisor`, `vice_decano`); queda pendiente revisión y ajuste editorial/UX-UI antes de considerarse copy definitivo.
- **Ícono de Ayuda faltante en `src/assets/icons/`:**
  Actualmente `PasantePanel.vue` y `SupervisorPanel.vue` usan un `<svg aria-hidden="true">` inline para la opción `"Ayuda"` del menú lateral porque falta exportar `ayuda.svg` desde Figma hacia `src/assets/icons/`.
- **Ícono de Usuarios faltante en `src/assets/icons/` (Épica 2):**
  `SupervisorPanel.vue` usa un `<svg aria-hidden="true">` inline en la opción `"Usuarios"` del menú de vicedecano pendiente de exportar `usuarios.svg` desde Figma.
