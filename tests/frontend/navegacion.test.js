import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { navegarHistorial } from '../../src/utils/navegacion.js'

const crearHistorialFalso = () => {
  const llamadas = []
  return {
    llamadas,
    pushState(estado, titulo, ruta) {
      llamadas.push({ metodo: 'pushState', estado, titulo, ruta })
    },
    replaceState(estado, titulo, ruta) {
      llamadas.push({ metodo: 'replaceState', estado, titulo, ruta })
    }
  }
}

describe('navegarHistorial (src/utils/navegacion.js)', () => {
  it('invoca pushState por defecto con estado y ruta exactos', () => {
    const historial = crearHistorialFalso()

    navegarHistorial('/login', { modal: 'login' }, undefined, historial)
    navegarHistorial('/requisitos', { tab: 'requisitos' }, { reemplazar: false }, historial)
    navegarHistorial('/pasante/reportes', { item: 'reportes' }, {}, historial)

    assert.deepEqual(historial.llamadas, [
      { metodo: 'pushState', estado: { modal: 'login' }, titulo: '', ruta: '/login' },
      { metodo: 'pushState', estado: { tab: 'requisitos' }, titulo: '', ruta: '/requisitos' },
      { metodo: 'pushState', estado: { item: 'reportes' }, titulo: '', ruta: '/pasante/reportes' }
    ])
  })

  it('invoca replaceState cuando reemplazar es true', () => {
    const historial = crearHistorialFalso()

    navegarHistorial('/pasante', { vista: 'panel' }, { reemplazar: true }, historial)

    assert.deepEqual(historial.llamadas, [
      { metodo: 'replaceState', estado: { vista: 'panel' }, titulo: '', ruta: '/pasante' }
    ])
  })

  it('usa {} como estado por defecto cuando no se pasa estado', () => {
    const historial = crearHistorialFalso()

    navegarHistorial('/', undefined, undefined, historial)
    navegarHistorial('/pasante', undefined, { reemplazar: true }, historial)

    assert.deepEqual(historial.llamadas, [
      { metodo: 'pushState', estado: {}, titulo: '', ruta: '/' },
      { metodo: 'replaceState', estado: {}, titulo: '', ruta: '/pasante' }
    ])
  })
})
