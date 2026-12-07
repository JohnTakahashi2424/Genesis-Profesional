import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  formatearFechaNotificacion,
  construirConfigListaNotificaciones,
  construirConfigAccionNotificacion,
  debeMostrarBotonRecurso,
  resolverDestinoNotificacion
} from '../../src/utils/notificaciones.js'

describe('notificaciones helpers (NotificacionesModulo.vue)', () => {
  it('formatea fechas locales y respeta fecha preformateada del backend', () => {
    assert.equal(formatearFechaNotificacion('2026-02-28T13:08:09', '28 de feb. 2026 - 01:08:09 p.m.'), '28 de feb. 2026 - 01:08:09 p.m.')
    assert.equal(formatearFechaNotificacion('2026-02-28T13:08:09', null), '28 de feb. 2026 - 01:08:09 p.m.')
    assert.equal(formatearFechaNotificacion('', null), '')
  })

  it('construye configuraciones de consulta y accion con mapa de estados', () => {
    const cfg = construirConfigListaNotificaciones({
      usuario: { id: 3 },
      token: 'tok',
      filtroOrden: 'recientes',
      filtroEstado: 'No leídos'
    })
    assert.deepEqual(cfg, {
      params: { orden: 'recientes', estado: 'no_leidos', user_id: 3 },
      headers: { Authorization: 'Bearer tok' }
    })

    assert.deepEqual(construirConfigAccionNotificacion({}, ''), { params: {} })
  })

  it('determina visibilidad de boton y resuelve destino para informe final o reporte', () => {
    assert.equal(debeMostrarBotonRecurso({ titulo: 'Bienvenido', tipo: 'general', mensaje: 'Hola' }), false)
    assert.equal(debeMostrarBotonRecurso({ titulo: 'Observaciones', tipo: 'observacion', mensaje: 'Revisar' }), true)
    assert.equal(debeMostrarBotonRecurso({ titulo: 'Aviso', tipo: 'otro', enlace: '/reportes/8' }), true)

    const infDest = resolverDestinoNotificacion('/reportes/informe-final/9', { titulo: 'Informe final enviado', mensaje: 'OK' })
    assert.deepEqual(infDest.storageUpdates, {
      genesis_ver_informe_final: 'true',
      genesis_ver_informe_final_id: '9'
    })
    assert.deepEqual(infDest.navArgs, ['reportes', 'informe_final_detalle', '9'])

    const repDest = resolverDestinoNotificacion('/reportes/15', { titulo: 'Reporte aprobado', mensaje: 'Bien' })
    assert.deepEqual(repDest.storageUpdates, { genesis_ver_reporte_id: '15' })
    assert.deepEqual(repDest.navArgs, ['reportes', 'detalle', '15'])

    const cassDest = resolverDestinoNotificacion('', { titulo: 'Informe final', mensaje: 'Aprobado por CASS' })
    assert.deepEqual(cassDest.storageUpdates, {
      genesis_ver_informe_final: 'true',
      genesis_ver_informe_final_id: '3'
    })
    assert.deepEqual(cassDest.navArgs, ['reportes', 'informe_final_detalle', '3'])

    const empresasCassDest = resolverDestinoNotificacion('', { titulo: 'Informe final', mensaje: 'Empresas CASS' })
    assert.deepEqual(empresasCassDest.storageUpdates, {
      genesis_ver_informe_final: 'true',
      genesis_ver_informe_final_id: '2'
    })
    assert.deepEqual(empresasCassDest.navArgs, ['reportes', 'informe_final_detalle', '2'])
  })

  it('tabla de equivalencia (>=12 casos) de resolverDestinoNotificacion respecto a NotificacionesModulo.vue HEAD', () => {
    const casos = [
      ['', null, { storageUpdates: {}, navArgs: ['reportes'] }],
      [null, { titulo: 'Aviso', mensaje: '', enlace: '' }, { storageUpdates: {}, navArgs: ['reportes'] }],
      ['/reportes', { titulo: 'Reporte enviado', mensaje: '' }, { storageUpdates: {}, navArgs: ['reportes'] }],
      ['/reportes/41', { titulo: 'Observaciones', mensaje: 'Revisar' }, { storageUpdates: { genesis_ver_reporte_id: '41' }, navArgs: ['reportes', 'detalle', '41'] }],
      ['/REPORTES/41', { titulo: 'Observaciones', mensaje: 'Revisar' }, { storageUpdates: {}, navArgs: ['reportes'] }],
      ['/perfil', { titulo: 'Perfil', mensaje: 'Foto actualizada' }, { storageUpdates: {}, navArgs: ['perfil'] }],
      ['/cv', { titulo: 'CV', mensaje: 'Actualizado' }, { storageUpdates: {}, navArgs: ['perfil'] }],
      ['/historial', { titulo: 'Historial', mensaje: 'Nuevo evento' }, { storageUpdates: {}, navArgs: ['historial'] }],
      ['/otro-modulo', { titulo: 'General', mensaje: 'Hola' }, { storageUpdates: {}, navArgs: ['reportes'] }],
      ['/reportes/informe-final/12', { titulo: 'Estado', mensaje: '' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '12' }, navArgs: ['reportes', 'informe_final_detalle', '12'] }],
      ['', { titulo: 'REPORTE FINAL', mensaje: 'Revisado', enlace: '/reportes/88' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '88' }, navArgs: ['reportes', 'informe_final_detalle', '88'] }],
      ['', { titulo: 'INFORME_FINAL', mensaje: 'Sin ID' }, { storageUpdates: { genesis_ver_informe_final: 'true' }, navArgs: ['reportes', 'informe_final_detalle', null] }],
      ['', { titulo: 'Informe Final', mensaje: 'Empresa CASS' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '3' }, navArgs: ['reportes', 'informe_final_detalle', '3'] }],
      ['', { titulo: 'Reporte Final', mensaje: 'EMPRESAS CASS aprobado' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '2' }, navArgs: ['reportes', 'informe_final_detalle', '2'] }]
    ]

    for (const [enlace, notif, esperado] of casos) {
      assert.deepEqual(resolverDestinoNotificacion(enlace, notif), esperado)
    }
  })
})
