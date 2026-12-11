export const INTERVALO_POLLING_BASE_MS = 15000
export const BACKOFF_ERRORES_MS = [15000, 30000, 60000, 120000]

/**
 * Normaliza encabezados de respuesta HTTP para leer ETag en objetos planos o Fetch Headers.
 */
export const extraerEtagCabecera = (headers) => {
  if (!headers) return null
  if (typeof headers.get === 'function') {
    return headers.get('etag') || headers.get('ETag') || null
  }
  return headers.etag || headers.ETag || null
}

/**
 * Construye la configuración de Axios enviando If-None-Match y tratando 304 como respuesta válida.
 */
export const construirConfigPolling = (token, { params = undefined, etag = null } = {}) => {
  const headers = {}
  if (token) {
    headers.Authorization = `Bearer ${token}`
  }
  if (etag) {
    headers['If-None-Match'] = etag
  }

  return {
    headers,
    ...(params ? { params } : {}),
    validateStatus: (status) => (status >= 200 && status < 300) || status === 304
  }
}

/**
 * Crea un controlador de polling reutilizable cada 15s con:
 * - Pausa automática cuando la pestaña está oculta (visibilitychange) o el bloque no está activo
 * - Reanudación con consulta inmediata al volver a ser visible o activo
 * - Backoff exponencial ante errores (15s -> 30s -> 60s -> máx. 2 min)
 * - Soporte de ETag en memoria y detención definitiva al cerrar sesión/desmontar
 */
export const crearControladorPolling = ({
  intervaloBaseMs = INTERVALO_POLLING_BASE_MS,
  backoffMs = BACKOFF_ERRORES_MS,
  alConsultar,
  estaActivo = () => true,
  tieneSesion = () => true,
  getDocument = () => (typeof document !== 'undefined' ? document : null),
  setTimer = (fn, ms) => setTimeout(fn, ms),
  clearTimer = (id) => clearTimeout(id)
}) => {
  let detenido = false
  let pausadoManual = false
  let enVuelo = false
  let erroresConsecutivos = 0
  let timerId = null
  let etagActual = null
  let solicitudSeq = 0
  let escuchaVisibilidadRegistrada = false

  const estaPestanaVisible = () => {
    const doc = getDocument()
    return !doc || doc.visibilityState !== 'hidden'
  }

  const puedeEjecutar = () => {
    return !detenido && !pausadoManual && Boolean(tieneSesion()) && Boolean(estaActivo()) && estaPestanaVisible()
  }

  const cancelarTemporizador = () => {
    if (timerId !== null) {
      clearTimer(timerId)
      timerId = null
    }
  }

  const obtenerRetardoSiguiente = () => {
    if (erroresConsecutivos <= 0) {
      return intervaloBaseMs
    }
    const indice = Math.min(erroresConsecutivos, backoffMs.length - 1)
    return backoffMs[indice] ?? intervaloBaseMs
  }

  const programarSiguiente = () => {
    cancelarTemporizador()
    if (!puedeEjecutar()) return

    const retardo = obtenerRetardoSiguiente()
    timerId = setTimer(() => {
      timerId = null
      ejecutarAhora()
    }, retardo)
  }

  const ejecutarAhora = async ({ silencioso = true, limpiarEtag = false } = {}) => {
    if (detenido) return null
    if (!Boolean(tieneSesion())) {
      detener()
      return null
    }
    if (!puedeEjecutar() && silencioso) return null
    if (limpiarEtag) {
      etagActual = null
    }
    if (enVuelo && silencioso) return null

    cancelarTemporizador()
    const seq = ++solicitudSeq
    enVuelo = true

    try {
      const resultado = await alConsultar({ etag: etagActual, silencioso })
      if (detenido || seq !== solicitudSeq) {
        return resultado || null
      }

      if (resultado && resultado.etag !== undefined) {
        etagActual = resultado.etag || null
      }

      if (resultado?.detenerPolling) {
        detener()
        return resultado
      }

      erroresConsecutivos = 0
      programarSiguiente()
      return resultado || { status: 200 }
    } catch (error) {
      if (detenido || seq !== solicitudSeq) {
        return null
      }

      if (error?.detenerPolling || error?.response?.status === 401) {
        detener()
        return null
      }

      erroresConsecutivos += 1
      programarSiguiente()
      return null
    } finally {
      if (seq === solicitudSeq) {
        enVuelo = false
      }
    }
  }

  const manejarCambioVisibilidad = () => {
    if (detenido) return
    if (estaPestanaVisible() && !pausadoManual && Boolean(estaActivo()) && Boolean(tieneSesion())) {
      reanudar({ inmediato: true })
    } else {
      cancelarTemporizador()
    }
  }

  const registrarVisibilidad = () => {
    const doc = getDocument()
    if (!doc || escuchaVisibilidadRegistrada || typeof doc.addEventListener !== 'function') return
    doc.addEventListener('visibilitychange', manejarCambioVisibilidad)
    escuchaVisibilidadRegistrada = true
  }

  const quitarVisibilidad = () => {
    const doc = getDocument()
    if (!doc || !escuchaVisibilidadRegistrada || typeof doc.removeEventListener !== 'function') return
    doc.removeEventListener('visibilitychange', manejarCambioVisibilidad)
    escuchaVisibilidadRegistrada = false
  }

  const iniciar = ({ consultarInmediato = false } = {}) => {
    if (detenido) return
    pausadoManual = false
    registrarVisibilidad()
    if (!puedeEjecutar()) return
    if (consultarInmediato) {
      ejecutarAhora({ silencioso: true })
    } else {
      programarSiguiente()
    }
  }

  const pausar = () => {
    pausadoManual = true
    cancelarTemporizador()
  }

  const reanudar = ({ inmediato = true, limpiarEtag = false } = {}) => {
    if (detenido) return
    pausadoManual = false
    registrarVisibilidad()
    if (!puedeEjecutar()) return
    if (inmediato) {
      ejecutarAhora({ silencioso: true, limpiarEtag })
    } else {
      programarSiguiente()
    }
  }

  const registrarCargaManual = (nuevoEtag = null) => {
    if (detenido) return
    etagActual = nuevoEtag || null
    erroresConsecutivos = 0
    if (puedeEjecutar()) {
      programarSiguiente()
    }
  }

  const detener = () => {
    detenido = true
    solicitudSeq += 1
    enVuelo = false
    cancelarTemporizador()
    quitarVisibilidad()
  }

  const obtenerEstado = () => ({
    detenido,
    pausado: pausadoManual || !puedeEjecutar(),
    erroresConsecutivos,
    retardoActualMs: obtenerRetardoSiguiente(),
    etagActual,
    tieneTemporizador: timerId !== null
  })

  return {
    iniciar,
    pausar,
    reanudar,
    ejecutarAhora,
    registrarCargaManual,
    detener,
    manejarCambioVisibilidad,
    obtenerEstado
  }
}
