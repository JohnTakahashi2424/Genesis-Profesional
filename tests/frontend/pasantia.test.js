import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {
  CATALOGO_FASES_PASANTIA,
  obtenerBadgeEstadoFase,
  construirNombreCompletoUsuario,
  construirConfigContadorNotificaciones,
  construirConfigRespaldoNotificaciones,
  asegurarEstructuraFases,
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

  it('usa las 4 etiquetas del catálogo de supervisión y empareja texto y color por estado', () => {
    const base = asegurarEstructuraFases(null)
    assert.equal(Object.keys(base).length, 4)
    assert.equal(base.fase_1.nombre, 'Fase 1: Inicio')
    assert.equal(base.fase_2.nombre, 'Fase 2: Proceso')
    assert.equal(base.fase_3.nombre, 'Fase 3: Informe final')
    assert.equal(base.fase_4.nombre, 'Fase 4: Finalizado')
    assert.deepEqual(Object.values(CATALOGO_FASES_PASANTIA), [
      'Fase 1: Inicio',
      'Fase 2: Proceso',
      'Fase 3: Informe final',
      'Fase 4: Finalizado'
    ])

    const bCompletado = obtenerBadgeEstadoFase('completado')
    assert.equal(bCompletado.texto, '✓ Completado')
    assert.equal(bCompletado.clase.includes('#10b981'), true)

    const bEnProceso = obtenerBadgeEstadoFase('en_proceso')
    assert.equal(bEnProceso.texto, '✓ En proceso')
    assert.equal(bEnProceso.clase.includes('#FFC071'), true)

    const bEnRevisionLegacy = obtenerBadgeEstadoFase('en_revision')
    assert.equal(bEnRevisionLegacy.texto, '✓ En proceso')
    assert.equal(bEnRevisionLegacy.clase.includes('#FFC071'), true)

    const bPendiente = obtenerBadgeEstadoFase('pendiente')
    assert.equal(bPendiente.texto, '✓ Pendiente')
    assert.equal(bPendiente.clase.includes('bg-gray-200'), true)

    assert.deepEqual(extraerArrayRespuestaSettled({ status: 'rejected' }), [])
    assert.deepEqual(extraerArrayRespuestaSettled({ status: 'fulfilled', value: { data: { data: [1, 2] } } }), [1, 2])
    assert.equal(
      extraerFotoCvSettled({ status: 'fulfilled', value: { data: { cvs: [{ foto_url: '/api/storage/cvs/1.png' }] } } }, u => u),
      '/api/storage/cvs/1.png'
    )
  })

  it('PasantePanel delega cálculo de fases al backend sin recalcular aparte ni mostrar fase 4 naranja completada', () => {
    const src = fs.readFileSync(path.join(process.cwd(), 'src/components/PasantePanel.vue'), 'utf8')
    assert.equal(src.includes('Fases de mi pasantía:'), true)
    assert.equal(src.includes('calcularEstadosDesdeRespuestas'), false)
    assert.equal(src.includes('obtenerBadgeEstadoFase'), true)
  })

  it('ningún componente en src/ compara fase_actual contra las cadenas antiguas Fase 1..Fase 4', () => {
    const componentesDir = path.join(process.cwd(), 'src/components')
    const archivos = []
    const recorrer = (dir) => {
      for (const entrada of fs.readdirSync(dir, { withFileTypes: true })) {
        const ruta = path.join(dir, entrada.name)
        if (entrada.isDirectory()) {
          recorrer(ruta)
        } else if (entrada.name.endsWith('.vue')) {
          archivos.push(ruta)
        }
      }
    }
    recorrer(componentesDir)

    const patronViejo = /fase_actual\s*(?:===|!==|==|!=)\s*['"]Fase\s*[1-4]['"]/
    for (const archivo of archivos) {
      const contenido = fs.readFileSync(archivo, 'utf8')
      assert.equal(patronViejo.test(contenido), false, `Comparación vieja encontrada en ${archivo}`)
    }
  })
})
