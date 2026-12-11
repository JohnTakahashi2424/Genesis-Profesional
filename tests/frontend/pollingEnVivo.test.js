import test from 'node:test'
import assert from 'node:assert/strict'
import {
  BACKOFF_ERRORES_MS,
  INTERVALO_POLLING_BASE_MS,
  construirConfigPolling,
  crearControladorPolling,
  extraerEtagCabecera
} from '../../src/utils/pollingEnVivo.js'

const crearEntornoFalso = ({ visibilityState = 'visible' } = {}) => {
  let nextId = 1
  const timers = new Map()
  const listeners = new Map()

  const doc = {
    visibilityState,
    addEventListener (event, handler) {
      if (!listeners.has(event)) listeners.set(event, new Set())
      listeners.get(event).add(handler)
    },
    removeEventListener (event, handler) {
      listeners.get(event)?.delete(handler)
    },
    emitirVisibilidad (nuevoEstado) {
      this.visibilityState = nuevoEstado
      for (const fn of listeners.get('visibilitychange') || []) {
        fn()
      }
    },
    cantidadListeners (event) {
      return listeners.get(event)?.size ?? 0
    }
  }

  const setTimer = (fn, ms) => {
    const id = nextId++
    timers.set(id, { fn, ms })
    return id
  }

  const clearTimer = (id) => {
    timers.delete(id)
  }

  const dispararUltimoTimer = async () => {
    const entradas = Array.from(timers.entries())
    assert.ok(entradas.length > 0, 'Se esperaba un temporizador programado')
    const [id, entry] = entradas[entradas.length - 1]
    timers.delete(id)
    await entry.fn()
  }

  const ultimoRetardo = () => {
    const entradas = Array.from(timers.values())
    return entradas.length > 0 ? entradas[entradas.length - 1].ms : null
  }

  return {
    doc,
    timers,
    setTimer,
    clearTimer,
    dispararUltimoTimer,
    ultimoRetardo
  }
}

test('construirConfigPolling acepta 304, rechaza 403/404/500 y lee cabeceras ETag', () => {
  const cfg = construirConfigPolling('tok-123', {
    params: { page: 2 },
    etag: '"abc123"'
  })

  assert.equal(cfg.headers.Authorization, 'Bearer tok-123')
  assert.equal(cfg.headers['If-None-Match'], '"abc123"')
  assert.deepEqual(cfg.params, { page: 2 })
  assert.equal(cfg.validateStatus(200), true)
  assert.equal(cfg.validateStatus(304), true)
  assert.equal(cfg.validateStatus(403), false)
  assert.equal(cfg.validateStatus(404), false)
  assert.equal(cfg.validateStatus(500), false)

  assert.equal(extraerEtagCabecera({ etag: '"e1"' }), '"e1"')
  assert.equal(extraerEtagCabecera({ ETag: '"e2"' }), '"e2"')
  assert.equal(extraerEtagCabecera({ get: (k) => (k === 'etag' ? '"e3"' : null) }), '"e3"')
})

test('polling pausa con pestaña oculta y vista oculta (v-show), y reanuda con consulta inmediata', async () => {
  const env = crearEntornoFalso({ visibilityState: 'visible' })
  let vistaActiva = true
  let llamadas = []

  const ctrl = crearControladorPolling({
    estaActivo: () => vistaActiva,
    getDocument: () => env.doc,
    setTimer: env.setTimer,
    clearTimer: env.clearTimer,
    alConsultar: async ({ etag }) => {
      llamadas.push(etag)
      return { status: llamadas.length === 1 ? 200 : 304, etag: `"tag-${llamadas.length === 1 ? 1 : 1}"` }
    }
  })

  ctrl.iniciar({ consultarInmediato: false })
  assert.equal(env.ultimoRetardo(), INTERVALO_POLLING_BASE_MS)

  // Primer tick cada 15 s
  await env.dispararUltimoTimer()
  assert.deepEqual(llamadas, [null])
  assert.equal(ctrl.obtenerEstado().etagActual, '"tag-1"')
  assert.equal(env.ultimoRetardo(), 15000)

  // Ocultar pestaña -> pausa y cancela timer
  env.doc.emitirVisibilidad('hidden')
  assert.equal(env.timers.size, 0)
  assert.equal(ctrl.obtenerEstado().pausado, true)

  // Regresar a pestaña visible -> consulta inmediata enviando If-None-Match
  env.doc.emitirVisibilidad('visible')
  await Promise.resolve()
  assert.deepEqual(llamadas, [null, '"tag-1"'])
  assert.equal(env.ultimoRetardo(), 15000)

  // Ocultar lista detrás de expediente (v-show -> activo=false)
  vistaActiva = false
  ctrl.pausar()
  assert.equal(env.timers.size, 0)

  // Cambiar visibilidad mientras sigue detrás del expediente NO debe despertar la lista oculta
  env.doc.emitirVisibilidad('hidden')
  env.doc.emitirVisibilidad('visible')
  assert.equal(llamadas.length, 2)
  assert.equal(env.timers.size, 0)

  // Pulsar "Volver" (activo=true + reanudar) -> consulta inmediata
  vistaActiva = true
  await ctrl.reanudar({ inmediato: true })
  assert.equal(llamadas.length, 3)
  assert.equal(llamadas[2], '"tag-1"')
  assert.equal(env.ultimoRetardo(), 15000)

  ctrl.detener()
  assert.equal(env.timers.size, 0)
  assert.equal(env.doc.cantidadListeners('visibilitychange'), 0)
})

test('backoff exponencial ante errores (15s -> 30s -> 60s -> 2min) y recuperación al tener éxito', async () => {
  const env = crearEntornoFalso({ visibilityState: 'visible' })
  let debeFallar = true

  const ctrl = crearControladorPolling({
    intervaloBaseMs: 15000,
    backoffMs: BACKOFF_ERRORES_MS,
    getDocument: () => env.doc,
    setTimer: env.setTimer,
    clearTimer: env.clearTimer,
    alConsultar: async () => {
      if (debeFallar) {
        throw new Error('Red caída')
      }
      return { status: 200, etag: '"ok"' }
    }
  })

  ctrl.iniciar({ consultarInmediato: false })
  assert.equal(env.ultimoRetardo(), 15000)

  // Error 1 -> espera 30 s
  await env.dispararUltimoTimer()
  assert.equal(ctrl.obtenerEstado().erroresConsecutivos, 1)
  assert.equal(env.ultimoRetardo(), 30000)

  // Error 2 -> espera 60 s
  await env.dispararUltimoTimer()
  assert.equal(ctrl.obtenerEstado().erroresConsecutivos, 2)
  assert.equal(env.ultimoRetardo(), 60000)

  // Error 3 -> tope 120 s (2 min)
  await env.dispararUltimoTimer()
  assert.equal(ctrl.obtenerEstado().erroresConsecutivos, 3)
  assert.equal(env.ultimoRetardo(), 120000)

  // Error 4 -> sigue en tope 120 s
  await env.dispararUltimoTimer()
  assert.equal(ctrl.obtenerEstado().erroresConsecutivos, 4)
  assert.equal(env.ultimoRetardo(), 120000)

  // Recuperación -> reinicia a 15 s
  debeFallar = false
  await env.dispararUltimoTimer()
  assert.equal(ctrl.obtenerEstado().erroresConsecutivos, 0)
  assert.equal(env.ultimoRetardo(), 15000)

  ctrl.detener()
})

test('polling se detiene definitivamente al cerrar sesión o recibir 401', async () => {
  const env = crearEntornoFalso({ visibilityState: 'visible' })
  let conSesion = true
  let conteo = 0

  const ctrl = crearControladorPolling({
    tieneSesion: () => conSesion,
    getDocument: () => env.doc,
    setTimer: env.setTimer,
    clearTimer: env.clearTimer,
    alConsultar: async () => {
      conteo += 1
      if (conteo === 2) {
        const err = new Error('No autenticado')
        err.response = { status: 401 }
        throw err
      }
      return { status: 200, etag: '"t1"' }
    }
  })

  ctrl.iniciar({ consultarInmediato: false })
  await env.dispararUltimoTimer()
  assert.equal(conteo, 1)
  assert.equal(env.timers.size, 1)

  // Tick 2 devuelve 401 -> se detiene permanentemente
  await env.dispararUltimoTimer()
  assert.equal(ctrl.obtenerEstado().detenido, true)
  assert.equal(env.timers.size, 0)
  assert.equal(env.doc.cantidadListeners('visibilitychange'), 0)

  // Intentar reanudar ya detenido o sin sesión no vuelve a consultar
  conSesion = false
  await ctrl.reanudar({ inmediato: true })
  assert.equal(conteo, 2)
})
