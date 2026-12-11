import test from 'node:test'
import assert from 'node:assert/strict'
import {
  acortarUrlPortafolio,
  calcularMetricasResumen,
  calcularSegmentosDona,
  esUrlFotoSupervision,
  formatearFechaExpediente,
  formatearItemCv,
  formatearSaludoPersonal,
  formatearSaludoConTitulo,
  normalizarFiltrosEstudiantes,
  obtenerClaseBadgeEstado,
  obtenerClaseBadgeHistorial
} from '../../src/utils/supervision.js'
import { mapPathToItem, resolverNavegacionPanel } from '../../src/utils/routing.js'

test('calcularMetricasResumen calcula porcentajes consistentes cuando hay asignados', () => {
  const metricas = calcularMetricasResumen({
    total_asignados: 24,
    en_proceso: 8,
    finalizados: 16
  })

  assert.equal(metricas.total_asignados, 24)
  assert.equal(metricas.en_proceso, 8)
  assert.equal(metricas.finalizados, 16)
  assert.equal(metricas.porcentaje_asignados, 100)
  assert.equal(metricas.porcentaje_en_proceso, 33)
  assert.equal(metricas.porcentaje_finalizados, 67)
})

test('calcularMetricasResumen devuelve ceros cuando no hay estudiantes asignados', () => {
  const metricas = calcularMetricasResumen({ total_asignados: 0, finalizados: 0 })

  assert.deepEqual(metricas, {
    total_asignados: 0,
    en_proceso: 0,
    finalizados: 0,
    porcentaje_asignados: 0,
    porcentaje_en_proceso: 0,
    porcentaje_finalizados: 0
  })
})

test('calcularSegmentosDona genera longitudes proporcionales a la circunferencia', () => {
  const segmentos = calcularSegmentosDona(67, 33, 46)
  assert.ok(segmentos.circunferencia > 288 && segmentos.circunferencia < 290)
  assert.ok(segmentos.finalizado.dashArray.startsWith('19'))
  assert.ok(segmentos.enProceso.dashOffset < 0)
})

test('calcularMetricasResumen redondea 1 de 3 y suma exactamente 100%', () => {
  const metricas = calcularMetricasResumen({
    total_asignados: 3,
    finalizados: 1
  })

  assert.equal(metricas.total_asignados, 3)
  assert.equal(metricas.finalizados, 1)
  assert.equal(metricas.en_proceso, 2)
  assert.equal(metricas.porcentaje_asignados, 100)
  assert.equal(metricas.porcentaje_finalizados, 33)
  assert.equal(metricas.porcentaje_en_proceso, 67)
  assert.equal(metricas.porcentaje_finalizados + metricas.porcentaje_en_proceso, 100)
})

test('formatearSaludoPersonal, formatearSaludoConTitulo y obtenerClaseBadgeEstado formatean correctamente', () => {
  assert.equal(
    formatearSaludoPersonal({ nombres: 'Supervisor Demo', apellidos: 'Pasantias' }),
    'Supervisor Demo Pasantias'
  )
  assert.equal(formatearSaludoPersonal({}, {}), '')
  assert.equal(
    formatearSaludoConTitulo({ titulo: 'Ing.', nombres: 'Emerson', apellidos: 'Chavarría' }),
    'Ing. Emerson Chavarría'
  )
  assert.equal(
    formatearSaludoConTitulo({ titulo: '', nombres: 'Emerson', apellidos: 'Chavarría' }),
    'Emerson Chavarría'
  )
  assert.equal(formatearSaludoConTitulo({}, {}), '')
  assert.match(obtenerClaseBadgeEstado('Aprobado'), /emerald/)
  assert.match(obtenerClaseBadgeEstado('Observado'), /rose/)
})

test('rutas del panel de supervisión mapean los nuevos subitems sin afectar los existentes', () => {
  assert.equal(mapPathToItem('/supervisor/estudiantes'), 'estudiantes')
  assert.equal(mapPathToItem('/supervisor/progreso'), 'progreso')
  assert.equal(mapPathToItem('/vicedecano/asignaciones'), 'asignaciones')

  const nav = resolverNavegacionPanel({
    item: 'asignaciones',
    currentPath: '/vicedecano'
  })
  assert.equal(nav.itemActivo, 'asignaciones')
  assert.equal(nav.targetPath, '/vicedecano/asignaciones')
})

test('esUrlFotoSupervision y normalizarFiltrosEstudiantes validan rutas y parámetros de lista', () => {
  assert.equal(esUrlFotoSupervision('/api/supervision/estudiantes/12/foto?v=abc123'), true)
  assert.equal(esUrlFotoSupervision('/api/supervision/estudiantes/12/foto'), true)
  assert.equal(esUrlFotoSupervision('/api/perfil/foto/12?v=1'), false)
  assert.equal(esUrlFotoSupervision('data:image/png;base64,AAA'), false)

  assert.deepEqual(
    normalizarFiltrosEstudiantes({ search: '  ana ', area: 'todos', fase: 'fase_2', supervisor_id: '', page: 2, per_page: 20 }),
    { search: 'ana', fase: 'fase_2', page: 2, per_page: 20 }
  )
  assert.deepEqual(
    normalizarFiltrosEstudiantes({ area: 'UX/UI', supervisor_id: '7', page: 0, per_page: 99 }),
    { area: 'UX/UI', supervisor_id: 7, page: 1, per_page: 50 }
  )
})

test('helpers puros de expediente formatean fecha, items de CV, enlaces y badges', () => {
  assert.equal(formatearFechaExpediente('2026-01-10'), '10 de enero de 2026')
  assert.equal(formatearFechaExpediente(null), 'Sin dato')
  assert.equal(formatearFechaExpediente('2026-13-01'), 'Sin dato')

  assert.equal(formatearItemCv('  CCNAv7  '), 'CCNAv7')
  assert.equal(formatearItemCv({ titulo: 'Inglés', nivel: 'Básico' }), 'Inglés · Básico')
  assert.equal(formatearItemCv({}), '')

  assert.equal(acortarUrlPortafolio('https://www.github.com/Dallana02-dev/'), 'github.com/Dallana02-dev')
  assert.equal(acortarUrlPortafolio(''), 'Sin dato')

  assert.match(obtenerClaseBadgeHistorial('Aprobado'), /emerald/)
  assert.match(obtenerClaseBadgeHistorial('En revisión'), /amber/)
  assert.match(obtenerClaseBadgeHistorial('Rechazado'), /rose/)
})
