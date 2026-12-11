import test from 'node:test'
import assert from 'node:assert/strict'
import {
  consumirAvisoSesion,
  debeCerrarSesionPorError,
  manejarErrorRespuestaHttp
} from '../../src/utils/authSession.js'

const crearSessionMock = () => {
  const mapa = new Map()
  return {
    getItem: (k) => mapa.get(k) ?? null,
    setItem: (k, v) => mapa.set(k, String(v)),
    removeItem: (k) => mapa.delete(k)
  }
}

test('CUENTA_INACTIVA en 403 cierra sesión, guarda mensaje y redirige a /', () => {
  const sessionMock = crearSessionMock()
  let cleared = false
  let redirectedTo = null

  const res = manejarErrorRespuestaHttp(
    {
      config: { url: '/api/supervision/resumen' },
      response: {
        status: 403,
        data: {
          codigo: 'CUENTA_INACTIVA',
          mensaje: 'La cuenta no se encuentra activa en el sistema.'
        }
      }
    },
    {
      storage: { clear: () => { cleared = true } },
      sessionStore: sessionMock,
      getPathname: () => '/supervisor',
      redirect: (ruta) => { redirectedTo = ruta }
    }
  )

  assert.equal(res.cerrada, true)
  assert.equal(cleared, true)
  assert.equal(redirectedTo, '/')
  assert.equal(
    consumirAvisoSesion(sessionMock),
    'La cuenta no se encuentra activa en el sistema.'
  )
  assert.equal(consumirAvisoSesion(sessionMock), '')
})

test('otros errores 403 de permisos NO cierran sesión ni redirigen', () => {
  const sessionMock = crearSessionMock()
  let cleared = false
  let redirectedTo = null

  const errorIdor = {
    config: { url: '/api/supervision/estudiantes/99' },
    response: {
      status: 403,
      data: { mensaje: 'No tienes autorización.' }
    }
  }

  assert.equal(debeCerrarSesionPorError(errorIdor), false)

  const res = manejarErrorRespuestaHttp(errorIdor, {
    storage: { clear: () => { cleared = true } },
    sessionStore: sessionMock,
    getPathname: () => '/supervisor',
    redirect: (ruta) => { redirectedTo = ruta }
  })

  assert.equal(res.cerrada, false)
  assert.equal(cleared, false)
  assert.equal(redirectedTo, null)
})
