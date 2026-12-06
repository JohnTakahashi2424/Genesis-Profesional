import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  construirNombreCompletoUsuario,
  construirConfigContadorNotificaciones,
  construirConfigRespaldoNotificaciones,
  asegurarEstructuraFases,
  calcularEstadoFasesEnVivo,
  calcularEstadosDesdeRespuestas,
  extraerArrayRespuestaSettled,
  extraerFotoCvSettled
} from '../../src/utils/pasantia.js'

describe('pasantia helpers (PasantePanel.vue)', () => {
  it('construye nombre completo y configs de notificaciones sin duplicar variables', () => {
    assert.equal(construirNombreCompletoUsuario({ nombre_completo: 'Ana Diaz' }), 'Ana Diaz')
    assert.equal(construirNombreCompletoUsuario({ nombres: 'Juan', apellidos: 'Perez' }), 'Juan Perez')
    assert.equal(construirNombreCompletoUsuario(null), 'Usuario')

    assert.deepEqual(construirConfigContadorNotificaciones({}, 'tk'), { valido: false, config: null })
    const cfg = construirConfigContadorNotificaciones({ id: 7, correo: 'a@ugb.edu.sv' }, 'tk123')
    assert.equal(cfg.valido, true)
    assert.deepEqual(cfg.config, {
      params: { user_id: 7, correo: 'a@ugb.edu.sv' },
      headers: { Authorization: 'Bearer tk123' }
    })

    const respaldo = construirConfigRespaldoNotificaciones({ user_id: 7 }, 'tk123')
    assert.deepEqual(respaldo, {
      params: { user_id: 7, limit: 1 },
      headers: { Authorization: 'Bearer tk123' }
    })
  })

  it('calcula estados de las 4 fases de pasantia y extrae respuestas settled', () => {
    const base = asegurarEstructuraFases(null)
    assert.equal(Object.keys(base).length, 4)

    assert.deepEqual(
      calcularEstadoFasesEnVivo({ tieneCv: true, tieneReporte: false, tieneInformeFinal: false }),
      { fase_1: 'completado', fase_2: 'pendiente', fase_3: 'pendiente', fase_4: 'pendiente' }
    )
    assert.deepEqual(
      calcularEstadoFasesEnVivo({ tieneCv: true, tieneReporte: true, tieneInformeFinal: false }),
      { fase_1: 'completado', fase_2: 'completado', fase_3: 'en_revision', fase_4: 'pendiente' }
    )
    assert.deepEqual(
      calcularEstadoFasesEnVivo({ tieneCv: true, tieneReporte: true, tieneInformeFinal: true }),
      { fase_1: 'completado', fase_2: 'completado', fase_3: 'completado', fase_4: 'en_revision' }
    )

    assert.deepEqual(extraerArrayRespuestaSettled({ status: 'rejected' }), [])
    assert.deepEqual(extraerArrayRespuestaSettled({ status: 'fulfilled', value: { data: { data: [1, 2] } } }), [1, 2])
    assert.equal(
      extraerFotoCvSettled({ status: 'fulfilled', value: { data: { cvs: [{ foto_url: '/api/storage/cvs/1.png' }] } } }, u => u),
      '/api/storage/cvs/1.png'
    )

    assert.deepEqual(
      calcularEstadosDesdeRespuestas({
        cvRes: { status: 'fulfilled', value: { data: { cvs: [{ id: 1 }] } } },
        repRes: { status: 'fulfilled', value: { data: { data: [{ id: 2 }] } } },
        infRes: { status: 'rejected' },
        fases: base,
        hasLocalCv: false
      }),
      { fase_1: 'completado', fase_2: 'completado', fase_3: 'en_revision', fase_4: 'pendiente' }
    )
  })
})
