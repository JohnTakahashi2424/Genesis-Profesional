import test from 'node:test'
import assert from 'node:assert/strict'
import { mostrarAviso } from '../../src/utils/avisos.js'

test('mostrarAviso invoca al notificador inyectado con el texto exacto', () => {
  const recibidos = []
  mostrarAviso('Operación completada.', (texto) => recibidos.push(texto))
  assert.deepEqual(recibidos, ['Operación completada.'])
})

test('mostrarAviso convierte null y undefined a cadena vacía', () => {
  const recibidos = []
  mostrarAviso(null, (texto) => recibidos.push(texto))
  mostrarAviso(undefined, (texto) => recibidos.push(texto))
  assert.deepEqual(recibidos, ['', ''])
})

test('mostrarAviso convierte números a cadena', () => {
  const recibidos = []
  mostrarAviso(404, (texto) => recibidos.push(texto))
  assert.deepEqual(recibidos, ['404'])
})

test('mostrarAviso invoca window.alert con el texto usando el notificador por defecto', () => {
  const descriptorOriginal = Object.getOwnPropertyDescriptor(globalThis, 'window')
  const llamadas = []
  Object.defineProperty(globalThis, 'window', {
    configurable: true,
    writable: true,
    value: {
      alert: (texto) => {
        llamadas.push(texto)
      }
    }
  })

  try {
    mostrarAviso('Sesión finalizada')
    assert.deepEqual(llamadas, ['Sesión finalizada'])
  } finally {
    if (descriptorOriginal) {
      Object.defineProperty(globalThis, 'window', descriptorOriginal)
    } else {
      delete globalThis.window
    }
  }
})
