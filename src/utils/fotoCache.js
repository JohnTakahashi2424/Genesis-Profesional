import axios from 'axios'
import { authStorage } from './storage.js'
import { esUrlFotoSupervision } from './supervision.js'

/**
 * Extrae el ID numérico del pasante desde /api/supervision/estudiantes/{id}/foto.
 */
export const extraerPasanteIdDeUrlFoto = (url) => {
  const m = String(url || '').trim().match(/^\/api\/supervision\/estudiantes\/(\d+)\/foto(?:\?|$)/)
  return m ? Number(m[1]) : null
}

/**
 * Crea una caché en memoria de blobs autenticados por URL con versión (?v=),
 * con cola de descargas acotada a maxConcurrent peticiones simultáneas y
 * liberación automática de blobs obsoletos (cambio de versión o evicción LRU).
 */
export const crearCacheFotosSupervision = ({
  maxConcurrent = 3,
  maxEntries = 100,
  getToken = () => authStorage.getToken(),
  httpClient = axios,
  createObjectURL = (blob) => (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function' ? URL.createObjectURL(blob) : ''),
  revokeObjectURL = (blobUrl) => {
    if (blobUrl && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
      URL.revokeObjectURL(blobUrl)
    }
  }
} = {}) => {
  // url -> { blobUrl: string, pasanteId: ?number }
  const cache = new Map()
  // pasanteId -> ultimaUrlRegistrada
  const ultimaUrlPorPasante = new Map()
  // url -> Promise<string>
  const enVuelo = new Map()
  // set de URLs que devolvieron error o 404 para no reintentar en bucle infinito
  const fallidas = new Set()

  const cola = []
  let descargasActivas = 0

  const revocarEntrada = (url) => {
    const entrada = cache.get(url)
    if (!entrada) return
    revokeObjectURL(entrada.blobUrl)
    cache.delete(url)
  }

  const tocarLru = (url) => {
    const entrada = cache.get(url)
    if (!entrada) return
    cache.delete(url)
    cache.set(url, entrada)
  }

  const aplicarLimiteLru = () => {
    const exceso = cache.size - maxEntries
    if (exceso <= 0) return

    const clavesEvictar = Array.from(cache.keys()).slice(0, exceso)
    clavesEvictar.forEach((clave) => {
      const entrada = cache.get(clave)
      revocarEntrada(clave)
      if (entrada?.pasanteId && ultimaUrlPorPasante.get(entrada.pasanteId) === clave) {
        ultimaUrlPorPasante.delete(entrada.pasanteId)
      }
    })
  }

  /**
   * Revoca de inmediato los blobs cuya versión cambió para un pasante o cuya foto fue eliminada.
   */
  const sincronizarVersiones = (items = []) => {
    if (!Array.isArray(items)) return
    for (const item of items) {
      const pid = Number(item?.pasante_id)
      if (!Number.isInteger(pid) || pid <= 0) continue

      const nuevaUrl = item?.foto_url ? String(item.foto_url).trim() : null
      const urlPrevia = ultimaUrlPorPasante.get(pid)

      if (urlPrevia && urlPrevia !== nuevaUrl) {
        revocarEntrada(urlPrevia)
        fallidas.delete(urlPrevia)
        ultimaUrlPorPasante.delete(pid)
      }
    }
  }

  const ejecutarDescarga = async (url) => {
    const token = getToken()
    if (!token || !esUrlFotoSupervision(url)) {
      return ''
    }

    try {
      const res = await httpClient.get(url, {
        headers: { Authorization: `Bearer ${token}` },
        responseType: 'blob'
      })
      if (!res?.data) {
        fallidas.add(url)
        return ''
      }
      const blobUrl = createObjectURL(res.data)
      if (!blobUrl) {
        return ''
      }

      const pasanteId = extraerPasanteIdDeUrlFoto(url)
      if (pasanteId !== null) {
        const previa = ultimaUrlPorPasante.get(pasanteId)
        if (previa && previa !== url) {
          revocarEntrada(previa)
          fallidas.delete(previa)
        }
        ultimaUrlPorPasante.set(pasanteId, url)
      }

      cache.set(url, { blobUrl, pasanteId })
      aplicarLimiteLru()
      return blobUrl
    } catch {
      fallidas.add(url)
      return ''
    }
  }

  const procesarCola = () => {
    const cupos = Math.max(0, maxConcurrent - descargasActivas)
    const lote = cola.splice(0, cupos)
    lote.forEach((tarea) => {
      descargasActivas++

      ejecutarDescarga(tarea.url)
        .then((blobUrl) => {
          tarea.resolve(blobUrl)
        })
        .catch(() => {
          tarea.resolve('')
        })
        .finally(() => {
          descargasActivas--
          enVuelo.delete(tarea.url)
          procesarCola()
        })
    })
  }

  const solicitar = (url) => {
    const limpia = String(url || '').trim()
    if (!limpia || !esUrlFotoSupervision(limpia)) {
      return Promise.resolve('')
    }

    if (cache.has(limpia)) {
      tocarLru(limpia)
      return Promise.resolve(cache.get(limpia).blobUrl)
    }

    if (fallidas.has(limpia)) {
      return Promise.resolve('')
    }

    if (enVuelo.has(limpia)) {
      return enVuelo.get(limpia)
    }

    const promesa = new Promise((resolve) => {
      cola.push({ url: limpia, resolve })
      procesarCola()
    })

    enVuelo.set(limpia, promesa)
    return promesa
  }

  const obtener = (url) => {
    const limpia = String(url || '').trim()
    if (!limpia || !cache.has(limpia)) return ''
    tocarLru(limpia)
    return cache.get(limpia).blobUrl
  }

  const esFallida = (url) => fallidas.has(String(url || '').trim())

  const limpiarTodo = () => {
    for (const url of Array.from(cache.keys())) {
      revocarEntrada(url)
    }
    ultimaUrlPorPasante.clear()
    enVuelo.clear()
    fallidas.clear()
    cola.length = 0
  }

  return {
    solicitar,
    obtener,
    esFallida,
    sincronizarVersiones,
    limpiarTodo,
    tamano: () => cache.size
  }
}

export const cacheFotosSupervision = crearCacheFotosSupervision()

/**
 * Determina si un nodo con layout activo intersecta el viewport actual (más un margen opcional).
 */
export const esElementoVisibleEnPantalla = (
  nodo,
  margenPx = 120,
  win = (typeof window !== 'undefined' ? window : null)
) => {
  if (!nodo || typeof nodo.getBoundingClientRect !== 'function') {
    return false
  }
  if (typeof nodo.getClientRects === 'function' && nodo.getClientRects().length === 0) {
    return false
  }
  const rect = nodo.getBoundingClientRect()
  if (rect.width === 0 && rect.height === 0) {
    return false
  }
  const altoViewport = Number(win?.innerHeight) > 0 ? Number(win.innerHeight) : 768
  const anchoViewport = Number(win?.innerWidth) > 0 ? Number(win.innerWidth) : 1024

  return (
    rect.bottom >= -margenPx &&
    rect.top <= altoViewport + margenPx &&
    rect.right >= -margenPx &&
    rect.left <= anchoViewport + margenPx
  )
}

/**
 * Controla el ciclo de observación de avatares sobre la pantalla (root: null):
 * carga de inmediato las filas ya visibles tras el renderizado y observa el resto.
 */
export const crearObservadorAvataresLista = ({
  obtenerRaiz,
  estaActivo = () => true,
  debeOmitirUrl = () => false,
  alSerVisible,
  rootMargin = '120px',
  IntersectionObserverCtor = (typeof IntersectionObserver === 'function' ? IntersectionObserver : null),
  win = (typeof window !== 'undefined' ? window : null)
} = {}) => {
  let observador = null
  const margenPx = Number.parseInt(String(rootMargin), 10) || 0

  const desconectar = () => {
    if (observador) {
      observador.disconnect()
      observador = null
    }
  }

  const observar = () => {
    desconectar()

    if (!estaActivo()) {
      return { inmediatas: 0, observadas: 0 }
    }

    const raiz = typeof obtenerRaiz === 'function' ? obtenerRaiz() : null
    if (!raiz || typeof raiz.querySelectorAll !== 'function') {
      return { inmediatas: 0, observadas: 0 }
    }

    const nodos = raiz.querySelectorAll('[data-foto-url]')
    if (!nodos || nodos.length === 0) {
      return { inmediatas: 0, observadas: 0 }
    }

    let inmediatas = 0
    const pendientesObservar = []

    for (const nodo of nodos) {
      const url = nodo.getAttribute('data-foto-url')
      if (!url || debeOmitirUrl(url)) continue

      if (esElementoVisibleEnPantalla(nodo, margenPx, win)) {
        alSerVisible(url)
        inmediatas++
      } else {
        pendientesObservar.push(nodo)
      }
    }

    if (pendientesObservar.length === 0 || typeof IntersectionObserverCtor !== 'function') {
      return { inmediatas, observadas: 0 }
    }

    observador = new IntersectionObserverCtor(
      (entries) => {
        if (!estaActivo()) return
        for (const entry of entries) {
          if (!entry.isIntersecting) continue
          const url = entry.target?.getAttribute?.('data-foto-url')
          if (url && !debeOmitirUrl(url)) {
            alSerVisible(url)
          }
          observador?.unobserve?.(entry.target)
        }
      },
      { root: null, rootMargin }
    )

    for (const nodo of pendientesObservar) {
      observador.observe(nodo)
    }

    return { inmediatas, observadas: pendientesObservar.length }
  }

  return {
    observar,
    desconectar
  }
}
