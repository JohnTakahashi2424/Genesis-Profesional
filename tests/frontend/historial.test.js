import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  obtenerEstadoInicialIndicadores,
  alternarEstadoIndicadores,
  normalizarProgresos,
  construirConfigApiHistorial,
  mapearItemHistorial,
  obtenerBordeTarjetaHistorial,
  formatearFechaHoraPartes,
  obtenerDescripcionItemHistorial,
  clasificarAccionHistorial
} from '../../src/utils/historial.js'

describe('historial helpers (HistorialModulo.vue)', () => {
  it('inicia el panel Indicadores desplegado por defecto y permite plegarlo y desplegarlo', () => {
    const inicial = obtenerEstadoInicialIndicadores()
    assert.equal(inicial, true)

    const plegado = alternarEstadoIndicadores(inicial)
    assert.equal(plegado, false)

    const desplegadoDeNuevo = alternarEstadoIndicadores(plegado)
    assert.equal(desplegadoDeNuevo, true)
  })

  it('normaliza progresos cronologicamente con tope 70% mensual y 100% en informe final', () => {
    const resultado = normalizarProgresos([
      { id: 3, titulo: 'Envío de Informe Final', fecha_exacta_raw: '2026-04-01T10:00:00Z', categoria: 'reportes' },
      { id: 1, titulo: 'Creación de cv', fecha_exacta_raw: '2026-01-10T09:00:00Z', categoria: 'cv', progreso: 15 },
      { id: 2, titulo: 'Creación de reporte mes de febrero', fecha_exacta_raw: '2026-02-15T12:00:00Z', categoria: 'reportes' }
    ])

    assert.equal(resultado[0].id, 1)
    assert.equal(resultado[0].progreso, 15)
    assert.equal(resultado[1].progreso, 10)
    assert.equal(resultado[2].progreso, 100)
  })

  it('mapea config API, bordes, fechas y descripciones', () => {
    const cfg = construirConfigApiHistorial({ usuario_id: 9 }, 'jwt-abc')
    assert.deepEqual(cfg, { headers: { Authorization: 'Bearer jwt-abc' }, params: { user_id: 9 } })

    const mapeado = mapearItemHistorial({ id: 5, accion_url: '/perfil/foto', titulo: 'Foto' })
    assert.equal(mapeado.accion_destino, 'perfil')
    assert.equal(obtenerBordeTarjetaHistorial('anexos'), 'border-2 border-[#F59E0B]')

    assert.deepEqual(
      formatearFechaHoraPartes({ fecha_exacta_formato: '01 de marzo de 2026 - 02:05:00 p.m.' }),
      { fecha: '01 de marzo de 2026 -', hora: '02:05:00 p.m.' }
    )

    const partesLocal = formatearFechaHoraPartes({ fecha_exacta_raw: '2026-03-05T14:05:09' })
    assert.equal(partesLocal.fecha, '05 de marzo de 2026 -')
    assert.equal(partesLocal.hora, '02:05:09 p.m.')

    assert.equal(
      obtenerDescripcionItemHistorial({ titulo: 'Envío de Informe Final', descripcion: 'Otra cosa' }),
      'Se ha enviado el informe final'
    )
    assert.equal(
      obtenerDescripcionItemHistorial({ titulo: 'informe', descripcion: '', accion_texto: 'final', accion_url: '' }),
      ''
    )
  })

  it('clasifica acciones de historial hacia informe final, detalle de reporte o modulo', () => {
    const accFinal = clasificarAccionHistorial({
      titulo: 'Envío de Informe Final',
      accion_url: '/reportes/informe-final/18',
      progreso: 100
    })
    assert.deepEqual(accFinal.storageUpdates, {
      genesis_ver_informe_final: 'true',
      genesis_ver_informe_final_id: '18'
    })
    assert.deepEqual(accFinal.navArgs, ['reportes', 'informe_final_detalle', '18'])

    const accReporte = clasificarAccionHistorial({
      titulo: 'Reporte enviado',
      accion_url: '/reportes/11',
      progreso: 20
    })
    assert.deepEqual(accReporte.storageUpdates, { genesis_ver_reporte_id: '11' })
    assert.deepEqual(accReporte.navArgs, ['reportes', 'detalle', '11'])
  })

  it('tabla de equivalencia (>=12 casos) de clasificarAccionHistorial respecto a HistorialModulo.vue HEAD', () => {
    const casos = [
      [{}, { storageUpdates: {}, navArgs: ['reportes'] }],
      [{ titulo: 'CV creado', accion_url: '/cv', accion_destino: 'cv' }, { storageUpdates: {}, navArgs: ['cv'] }],
      [{ titulo: 'Foto', accion_url: '/perfil', accion_destino: 'perfil' }, { storageUpdates: {}, navArgs: ['perfil'] }],
      [{ titulo: 'Foto', accion_url: '/perfil' }, { storageUpdates: {}, navArgs: ['perfil'] }],
      [{ titulo: 'Cambio estado', accion_destino: 'inicio' }, { storageUpdates: {}, navArgs: ['inicio'] }],
      [{ titulo: 'Reporte', accion_url: '/reportes' }, { storageUpdates: {}, navArgs: ['reportes'] }],
      [{ titulo: 'Reporte', accion_url: '/reportes/25' }, { storageUpdates: { genesis_ver_reporte_id: '25' }, navArgs: ['reportes', 'detalle', '25'] }],
      [{ titulo: 'Reporte', accion_url: '/REPORTES/25', accion_destino: 'inicio' }, { storageUpdates: {}, navArgs: ['inicio'] }],
      [{ titulo: 'Reporte Final enviado', descripcion: 'id 7' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '7' }, navArgs: ['reportes', 'informe_final_detalle', '7'] }],
      [{ titulo: 'ACTUALIZACIÓN', accion_url: '/reportes/informe-final/33' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '33' }, navArgs: ['reportes', 'informe_final_detalle', '33'] }],
      [{ categoria: 'INFORME_FINAL', descripcion: '' }, { storageUpdates: { genesis_ver_informe_final: 'true' }, navArgs: ['reportes', 'informe_final_detalle', null] }],
      [{ titulo: 'Envío de reporte', progreso: 100, accion_url: '/reportes/9' }, { storageUpdates: { genesis_ver_informe_final: 'true', genesis_ver_informe_final_id: '9' }, navArgs: ['reportes', 'informe_final_detalle', '9'] }],
      [{ titulo: 'informe', descripcion: '', accion_texto: 'final', accion_url: '' }, { storageUpdates: { genesis_ver_informe_final: 'true' }, navArgs: ['reportes', 'informe_final_detalle', null] }]
    ]

    for (const [item, esperado] of casos) {
      assert.deepEqual(clasificarAccionHistorial(item), esperado)
    }
  })
})
