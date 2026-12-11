/**
 * Utilidad centralizada de validación, descarga y apertura segura de URLs (mitigación CWE-79 / XSS).
 * Usa la API estándar URL y restringe esquemas ejecutables (javascript:, data:, vbscript:, file:)
 * así como rutas protocol-relative (//) o con barra invertida (/\, \).
 */

const LEGACY_CV_FOTO_RE = /cv_fotos\/\d+\/foto_/i
const DATA_IMAGE_RE = /^data:image\/(?:png|jpe?g|gif|webp);base64,[a-z0-9+/=]+$/i
const SCHEME_RE = /^[a-z][a-z0-9+.-]*:/i
const HTTP_SCHEME_RE = /^https?:\/\//i
const WHITESPACE_RE = /\s/

const getBaseOrigin = () => {
  if (typeof window !== 'undefined' && window.location && window.location.origin) {
    return window.location.origin
  }
  return 'http://localhost'
}

const tieneCaracteresControl = (valor) => {
  for (let i = 0; i < valor.length; i += 1) {
    const code = valor.charCodeAt(i)
    if (code <= 31 || code === 127) {
      return true
    }
  }
  return false
}

const tieneEspacioEnEsquema = (valor) => {
  const colonIdx = valor.indexOf(':')
  if (colonIdx === -1) return false
  const slashIdx = valor.search(/[/?#]/)
  if (slashIdx !== -1 && colonIdx > slashIdx) return false
  return WHITESPACE_RE.test(valor.slice(0, colonIdx))
}

const tieneEntradaInvalida = (rawUrl) => {
  if (typeof rawUrl !== 'string' || !rawUrl) return true
  if (rawUrl !== rawUrl.trimStart()) return true
  if (tieneCaracteresControl(rawUrl)) return true
  if (tieneEspacioEnEsquema(rawUrl)) return true
  return rawUrl.trim() === ''
}

const normalizarRutaStorage = (ruta) => {
  if (ruta.startsWith('/api/storage/')) return ruta
  if (ruta.startsWith('api/storage/')) return '/' + ruta
  if (ruta.startsWith('/storage/')) return '/api' + ruta
  if (ruta.startsWith('storage/')) return '/api/' + ruta
  return ruta
}

const esRutaRelativaSegura = (valor) => {
  if (!valor.startsWith('/') || valor.startsWith('//') || valor.startsWith('/\\') || valor.startsWith('\\') || valor.includes('\\')) {
    return false
  }
  try {
    const baseOrigin = getBaseOrigin()
    const parsed = new URL(valor, baseOrigin)
    if (parsed.origin !== baseOrigin) return false
    return parsed.protocol === 'http:' || parsed.protocol === 'https:'
  } catch {
    return false
  }
}

const esUrlHttpSegura = (valor) => {
  if (!HTTP_SCHEME_RE.test(valor)) return false
  try {
    const parsed = new URL(valor, getBaseOrigin())
    return parsed.protocol === 'http:' || parsed.protocol === 'https:'
  } catch {
    return false
  }
}

const sanitizarUrlBasica = (url) => {
  if (esRutaRelativaSegura(url)) return url
  if (esUrlHttpSegura(url)) return url
  return ''
}

const sanitizarStorageUrl = (url) => {
  if (LEGACY_CV_FOTO_RE.test(url)) return ''
  const normalizada = normalizarRutaStorage(url)
  const basica = sanitizarUrlBasica(normalizada)
  if (basica) return basica
  if (SCHEME_RE.test(normalizada) || normalizada.startsWith('/') || normalizada.startsWith('\\')) return ''
  const candidata = '/api/storage/' + normalizada
  return esRutaRelativaSegura(candidata) ? candidata : ''
}

const sanitizarUrlExterna = (url) => {
  if (esUrlHttpSegura(url)) return url
  if (SCHEME_RE.test(url) || url.startsWith('//') || url.startsWith('\\') || url.startsWith('/')) return ''
  const conHttps = 'https://' + url
  return esUrlHttpSegura(conHttps) ? conHttps : ''
}

/**
 * Sanitiza y normaliza una URL para navegación o descarga segura.
 * Rechaza esquemas ejecutables, espacios iniciales/en esquema y URLs malformadas retornando ''.
 */
export const sanitizarUrlSegura = (rawUrl, opciones = {}) => {
  if (tieneEntradaInvalida(rawUrl)) return ''
  const url = rawUrl.trim()
  if (opciones.normalizarStorage) return sanitizarStorageUrl(url)
  if (opciones.defaultHttps) return sanitizarUrlExterna(url)
  return sanitizarUrlBasica(url)
}

/**
 * Normaliza y valida URLs de fotografías de perfil o anexos de imagen (<img :src>).
 * Permite data:image/* raster en base64 además de rutas /api/storage/ y http(s)://.
 * Bloquea SVG inline (data:image/svg+xml) y esquemas ejecutables.
 */
export const normalizarUrlFoto = (rawUrl) => {
  if (tieneEntradaInvalida(rawUrl)) return ''
  const url = rawUrl.trim()
  if (LEGACY_CV_FOTO_RE.test(url)) return ''
  if (DATA_IMAGE_RE.test(url)) return url
  return sanitizarUrlSegura(url, { normalizarStorage: true })
}

export const dispararEnlaceSeguro = ({ href, download = null, target = null }) => {
  if (typeof document === 'undefined' || document.body === null || document.body === undefined) {
    return false
  }
  const link = document.createElement('a')
  link.href = href
  if (typeof download === 'string') {
    link.setAttribute('download', download)
  }
  if (target !== null && target !== '') {
    link.target = target
  }
  link.rel = 'noopener noreferrer'
  link.style.display = 'none'
  const insertado = document.body.appendChild(link)
  insertado.click()
  insertado.remove()
  return true
}

/**
 * Abre una URL validada en nueva pestaña aislando window.opener mediante <a target="_blank" rel="noopener noreferrer">.
 */
export const abrirUrlSegura = (rawUrl, opciones = {}) => {
  const safeUrl = sanitizarUrlSegura(rawUrl, opciones)
  if (safeUrl === '') return false
  return dispararEnlaceSeguro({ href: safeUrl, target: '_blank' })
}

/**
 * Descarga un archivo de mismo origen preservando el atributo download mediante <a> programático
 * con URL previamente validada, o abre en pestaña nueva aislada si pertenece a otro origen.
 */
export const descargarUrlSegura = (rawUrl, nombreArchivo = '', opciones = {}) => {
  const safeUrl = sanitizarUrlSegura(rawUrl, opciones)
  if (safeUrl === '') return false

  const baseOrigin = getBaseOrigin()
  const parsed = new URL(safeUrl, baseOrigin)

  if (parsed.origin === baseOrigin) {
    return dispararEnlaceSeguro({
      href: parsed.href,
      download: typeof nombreArchivo === 'string' ? nombreArchivo : ''
    })
  }

  return dispararEnlaceSeguro({ href: parsed.href, target: '_blank' })
}
