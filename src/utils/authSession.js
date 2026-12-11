const CLAVE_AVISO_SESION = 'genesis_aviso_sesion'

const RUTAS_AUTH_SIN_REDIRECCION = ['/auth/login', '/auth/verificar-codigo', '/auth/registro']
const CODIGOS_CIERRE_403 = new Set(['CUENTA_INACTIVA'])

export const guardarAvisoSesion = (mensaje, sessionStore = globalThis.sessionStorage) => {
  try {
    if (sessionStore && mensaje) {
      sessionStore.setItem(CLAVE_AVISO_SESION, String(mensaje))
    }
  } catch {
    // Ignorar si sessionStorage no está disponible
  }
}

export const consumirAvisoSesion = (sessionStore = globalThis.sessionStorage) => {
  try {
    if (!sessionStore) return ''
    const aviso = sessionStore.getItem(CLAVE_AVISO_SESION) || ''
    if (aviso) {
      sessionStore.removeItem(CLAVE_AVISO_SESION)
    }
    return aviso
  } catch {
    return ''
  }
}

export const debeCerrarSesionPorError = (error) => {
  const status = error?.response?.status
  const url = String(error?.config?.url || '')
  const codigo = String(error?.response?.data?.codigo || '')

  if (status === 401) {
    const esEndpointAuth = RUTAS_AUTH_SIN_REDIRECCION.some(ruta => url.includes(ruta))
    return !esEndpointAuth
  }

  if (status === 403 && CODIGOS_CIERRE_403.has(codigo)) {
    return !url.includes('/auth/login')
  }

  return false
}

const MENSAJE_FALLBACK_POR_CODIGO = {
  CUENTA_INACTIVA: 'Tu cuenta ha sido desactivada en el sistema.'
}

export const manejarErrorRespuestaHttp = (
  error,
  {
    storage,
    sessionStore = globalThis.sessionStorage,
    getPathname = () => globalThis.window?.location?.pathname || '/',
    redirect = (ruta) => {
      if (globalThis.window?.location) {
        globalThis.window.location.href = ruta
      }
    }
  } = {}
) => {
  if (!debeCerrarSesionPorError(error)) {
    return { cerrada: false }
  }

  const codigo = String(error?.response?.data?.codigo || '')
  const mensaje = error?.response?.data?.mensaje
    || MENSAJE_FALLBACK_POR_CODIGO[codigo]
    || 'Tu sesión expiró. Inicia sesión nuevamente.'

  if (
    codigo === 'CUENTA_INACTIVA'
    || codigo === 'SESION_EXPIRADA_PASSWORD'
  ) {
    guardarAvisoSesion(mensaje, sessionStore)
  }

  storage?.clear?.()

  if (getPathname() !== '/' && getPathname() !== '') {
    redirect('/')
  }

  return { cerrada: true, codigo, mensaje }
}
