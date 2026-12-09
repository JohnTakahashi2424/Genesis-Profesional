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
