/**
 * Utilidades para validación y descarga autenticada de fotos de perfil.
 */

export const MAX_BYTES_FOTO_PERFIL = 2 * 1024 * 1024 // 2 MB

export const MIMES_PERMITIDOS_FOTO_PERFIL = [
  'image/jpeg',
  'image/png',
  'image/webp'
]

const EXTENSIONES_PERMITIDAS = ['.jpg', '.jpeg', '.png', '.webp']

export const validarArchivoFotoPerfil = (archivo) => {
  if (!archivo) {
    return { valido: false, mensaje: 'Selecciona una imagen JPG, PNG o WEBP.' }
  }

  const tipo = String(archivo.type || '').trim().toLowerCase()
  const nombre = String(archivo.name || '').trim().toLowerCase()

  if (tipo === 'image/svg+xml' || nombre.endsWith('.svg')) {
    return { valido: false, mensaje: 'Las imágenes SVG no están permitidas por seguridad.' }
  }

  const mimeValido = tipo !== '' && MIMES_PERMITIDOS_FOTO_PERFIL.includes(tipo)
  const extensionValida = EXTENSIONES_PERMITIDAS.some((ext) => nombre.endsWith(ext))

  if (tipo !== '' ? !mimeValido : !extensionValida) {
    return { valido: false, mensaje: 'Formato no válido. Solo se permiten imágenes JPG, PNG o WEBP.' }
  }

  const tamano = Number(archivo.size || 0)
  if (tamano <= 0) {
    return { valido: false, mensaje: 'El archivo seleccionado está vacío.' }
  }

  if (tamano > MAX_BYTES_FOTO_PERFIL) {
    return { valido: false, mensaje: 'La imagen no puede superar los 2 MB.' }
  }

  return { valido: true, mensaje: '' }
}

export const esUrlFotoProtegida = (url) => {
  return typeof url === 'string' && url.trim().startsWith('/api/perfil/foto/')
}

export const cargarBlobFotoProtegida = async (url, { token, httpClient } = {}) => {
  if (!esUrlFotoProtegida(url) || !token || !httpClient) {
    return ''
  }

  const res = await httpClient.get(url, {
    headers: { Authorization: `Bearer ${token}` },
    responseType: 'blob'
  })

  if (res?.data && typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
    return URL.createObjectURL(res.data)
  }

  return ''
}
