import test from 'node:test'
import assert from 'node:assert/strict'
import {
  crearCacheFotosSupervision,
  crearObservadorAvataresLista
} from '../../src/utils/fotoCache.js'

test('cacheFotos limita descargas simultáneas a máximo 3 y reutiliza hits por URL versionada', async () => {
  let enCurso = 0
  let maxSimultaneas = 0
  let llamadasHttp = 0
  const pendientes = []
  let seq = 0

  const cache = crearCacheFotosSupervision({
    maxConcurrent: 3,
    getToken: () => 'jwt-demo',
    createObjectURL: (blob) => `blob://mock-${blob.id}`,
    revokeObjectURL: () => {},
    httpClient: {
      get: (url) => {
        llamadasHttp++
        enCurso++
        if (enCurso > maxSimultaneas) {
          maxSimultaneas = enCurso
        }
        return new Promise((resolve) => {
          pendientes.push(() => {
            enCurso--
            resolve({ data: { id: ++seq, url } })
          })
        })
      }
    }
  })

  const urls = Array.from({ length: 8 }, (_, idx) => `/api/supervision/estudiantes/${idx + 1}/foto?v=v1`)
  const promesas = urls.map((u) => cache.solicitar(u))

  // Solo 3 deben haber iniciado mientras las demás esperan en cola
  assert.equal(llamadasHttp, 3)
  assert.equal(maxSimultaneas, 3)

  // Vaciar resoluciones conforme avanza la cola
  while (pendientes.length > 0) {
    const fn = pendientes.shift()
    fn()
    await Promise.resolve()
    await Promise.resolve()
  }

  const resultados = await Promise.all(promesas)
  assert.equal(llamadasHttp, 8)
  assert.equal(maxSimultaneas, 3)
  assert.equal(cache.tamano(), 8)
  assert.ok(resultados[0].startsWith('blob://mock-'))

  // Solicitar la misma URL con misma versión NO genera llamada HTTP extra (caché compartida)
  const repetida = await cache.solicitar('/api/supervision/estudiantes/1/foto?v=v1')
  assert.equal(repetida, resultados[0])
  assert.equal(llamadasHttp, 8)
})

test('cacheFotos revoca blobs cuando cambia versión, desaparece foto, excede LRU o limpiarTodo', async () => {
  const revocadas = []
  let seq = 0

  const cache = crearCacheFotosSupervision({
    maxConcurrent: 3,
    maxEntries: 2,
    getToken: () => 'jwt-demo',
    createObjectURL: () => `blob://img-${++seq}`,
    revokeObjectURL: (u) => revocadas.push(u),
    httpClient: {
      get: async (url) => ({ data: { url } })
    }
  })

  const b1 = await cache.solicitar('/api/supervision/estudiantes/10/foto?v=aaa')
  assert.equal(b1, 'blob://img-1')

  // Al cambiar la versión para el mismo pasante (10), el blob anterior se libera
  const b1Nuevo = await cache.solicitar('/api/supervision/estudiantes/10/foto?v=bbb')
  assert.equal(b1Nuevo, 'blob://img-2')
  assert.ok(revocadas.includes('blob://img-1'))
  assert.equal(cache.tamano(), 1)

  // Al sincronizar que pasante 10 ya no tiene foto_url, también libera
  await cache.solicitar('/api/supervision/estudiantes/11/foto?v=ccc')
  cache.sincronizarVersiones([{ pasante_id: 10, foto_url: null }])
  assert.ok(revocadas.includes('blob://img-2'))

  // LRU maxEntries = 2 evicta la más antigua al insertar una tercera
  await cache.solicitar('/api/supervision/estudiantes/12/foto?v=ddd')
  await cache.solicitar('/api/supervision/estudiantes/13/foto?v=eee')
  assert.equal(cache.tamano(), 2)
  assert.ok(revocadas.includes('blob://img-3'))

  cache.limpiarTodo()
  assert.equal(cache.tamano(), 0)
})

test('al entrar a Estudiantes asignados pide fotos de filas visibles sin abrir expediente ni descargar ocultas', async () => {
  const solicitadas = []
  const observados = []
  let desconectadoVeces = 0
  let opcionesUltimoObserver = null
  let callbackUltimoObserver = null

  const cache = crearCacheFotosSupervision({
    maxConcurrent: 3,
    getToken: () => 'jwt-demo',
    createObjectURL: () => `blob://foto-${solicitadas.length}`,
    revokeObjectURL: () => {},
    httpClient: {
      get: async (url) => {
        solicitadas.push(url)
        return { data: { url } }
      }
    }
  })

  class MockIntersectionObserver {
    constructor(cb, options) {
      callbackUltimoObserver = cb
      opcionesUltimoObserver = options
    }
    observe(target) {
      observados.push(target)
    }
    unobserve() {}
    disconnect() {
      desconectadoVeces++
    }
  }

  const crearNodo = (url, { top, visible = true }) => ({
    getAttribute: (k) => (k === 'data-foto-url' ? url : null),
    getClientRects: () => (visible ? [{ top }] : []),
    getBoundingClientRect: () => (visible ? { top, bottom: top + 44, left: 20, right: 64, width: 44, height: 44 } : { top: 0, bottom: 0, left: 0, right: 0, width: 0, height: 0 })
  })

  let cargandoLista = true
  let activo = true
  let nodosActuales = []
  const raizMock = { querySelectorAll: () => nodosActuales }

  const ctrl = crearObservadorAvataresLista({
    obtenerRaiz: () => raizMock,
    estaActivo: () => activo && !cargandoLista,
    debeOmitirUrl: (url) => Boolean(cache.obtener(url)),
    alSerVisible: (url) => {
      cache.solicitar(url)
    },
    rootMargin: '120px',
    IntersectionObserverCtor: MockIntersectionObserver,
    win: { innerHeight: 700, innerWidth: 1280 }
  })

  // 1. Mientras cargandoLista=true o v-show oculto (activo=false) no debe pedir ni observar nada
  nodosActuales = [
    crearNodo('/api/supervision/estudiantes/1/foto?v=v1', { top: 120, visible: true })
  ]
  const resCargando = ctrl.observar()
  assert.deepEqual(resCargando, { inmediatas: 0, observadas: 0 })
  assert.equal(solicitadas.length, 0)

  // 2. Termina carga y nextTick renderiza 2 filas visibles en pantalla, 1 debajo del pliegue y 1 tarjeta móvil oculta
  cargandoLista = false
  nodosActuales = [
    crearNodo('/api/supervision/estudiantes/1/foto?v=v1', { top: 120, visible: true }),
    crearNodo('/api/supervision/estudiantes/2/foto?v=v2', { top: 200, visible: true }),
    crearNodo('/api/supervision/estudiantes/3/foto?v=v3', { top: 1400, visible: true }),
    crearNodo('/api/supervision/estudiantes/1/foto?v=v1', { top: 0, visible: false })
  ]

  const resEntrada = ctrl.observar()
  await Promise.resolve()

  assert.equal(resEntrada.inmediatas, 2)
  assert.equal(resEntrada.observadas, 2)
  assert.deepEqual(opcionesUltimoObserver, { root: null, rootMargin: '120px' })
  assert.deepEqual(solicitadas, [
    '/api/supervision/estudiantes/1/foto?v=v1',
    '/api/supervision/estudiantes/2/foto?v=v2'
  ])

  // 3. Al hacer scroll hacia la fila 3, IntersectionObserver dispara su descarga
  const nodoFuera = nodosActuales[2]
  assert.ok(observados.includes(nodoFuera))
  callbackUltimoObserver([{ isIntersecting: true, target: nodoFuera }])
  await new Promise((r) => setTimeout(r, 0))
  assert.deepEqual(solicitadas, [
    '/api/supervision/estudiantes/1/foto?v=v1',
    '/api/supervision/estudiantes/2/foto?v=v2',
    '/api/supervision/estudiantes/3/foto?v=v3'
  ])

  // 4. Al ocultarse con v-show (abriendo expediente) y volver a la lista, desconecta y reobserva nuevas filas al cambiar página
  activo = false
  ctrl.observar()
  assert.ok(desconectadoVeces >= 1)

  activo = true
  nodosActuales = [
    crearNodo('/api/supervision/estudiantes/4/foto?v=v4', { top: 140, visible: true })
  ]
  const resPagina2 = ctrl.observar()
  await new Promise((r) => setTimeout(r, 0))
  assert.equal(resPagina2.inmediatas, 1)
  assert.ok(solicitadas.includes('/api/supervision/estudiantes/4/foto?v=v4'))
})

test('procesarCola respeta maxConcurrent = 0, 1 y 3 sin bucle infinito', async () => {
  // Caso maxConcurrent = 0: no inicia descargas ni entra en bucle
  let llamadasCero = 0
  const cacheCero = crearCacheFotosSupervision({
    maxConcurrent: 0,
    getToken: () => 'jwt-demo',
    createObjectURL: () => 'blob://cero',
    revokeObjectURL: () => {},
    httpClient: {
      get: async () => {
        llamadasCero++
        return { data: {} }
      }
    }
  })
  cacheCero.solicitar('/api/supervision/estudiantes/1/foto?v=c0')
  await new Promise((r) => setTimeout(r, 0))
  assert.equal(llamadasCero, 0)
  assert.equal(cacheCero.tamano(), 0)
  cacheCero.limpiarTodo()

  // Caso maxConcurrent = 1: ejecuta estrictamente en serie (máx 1 simultánea)
  const medirConLimite = async (limite, totalUrls) => {
    let activas = 0
    let maxActivas = 0
    let totalLlamadas = 0
    const resolver = []

    const cache = crearCacheFotosSupervision({
      maxConcurrent: limite,
      getToken: () => 'jwt-demo',
      createObjectURL: () => `blob://l-${limite}-${totalLlamadas}`,
      revokeObjectURL: () => {},
      httpClient: {
        get: () => {
          totalLlamadas++
          activas++
          if (activas > maxActivas) maxActivas = activas
          return new Promise((resolve) => {
            resolver.push(() => {
              activas--
              resolve({ data: { ok: true } })
            })
          })
        }
      }
    })

    const promesas = Array.from({ length: totalUrls }, (_, i) =>
      cache.solicitar(`/api/supervision/estudiantes/${i + 1}/foto?v=m${limite}`)
    )

    assert.equal(totalLlamadas, Math.min(limite, totalUrls))
    assert.equal(maxActivas, Math.min(limite, totalUrls))

    while (resolver.length > 0) {
      resolver.shift()()
      await new Promise((r) => setTimeout(r, 0))
    }

    await Promise.all(promesas)
    assert.equal(totalLlamadas, totalUrls)
    assert.equal(maxActivas, Math.min(limite, totalUrls))
    cache.limpiarTodo()
  }

  await medirConLimite(1, 4)
  await medirConLimite(3, 5)
})

test('aplicarLimiteLru conserva el orden LRU al reutilizar entradas y revoca blobs excedentes', async () => {
  const revocadas = []
  let seq = 0

  const cache = crearCacheFotosSupervision({
    maxConcurrent: 3,
    maxEntries: 2,
    getToken: () => 'jwt-demo',
    createObjectURL: () => `blob://lru-${++seq}`,
    revokeObjectURL: (u) => revocadas.push(u),
    httpClient: {
      get: async (url) => ({ data: { url } })
    }
  })

  const u1 = '/api/supervision/estudiantes/21/foto?v=1'
  const u2 = '/api/supervision/estudiantes/22/foto?v=1'
  const u3 = '/api/supervision/estudiantes/23/foto?v=1'

  const b1 = await cache.solicitar(u1)
  const b2 = await cache.solicitar(u2)
  // Acceder de nuevo a u1 la vuelve más reciente, dejando u2 como la más antigua
  assert.equal(await cache.solicitar(u1), b1)

  const b3 = await cache.solicitar(u3)
  assert.equal(cache.tamano(), 2)
  assert.deepEqual(revocadas, [b2])
  assert.equal(await cache.solicitar(u1), b1)
  assert.equal(await cache.solicitar(u3), b3)
  cache.limpiarTodo()
})
