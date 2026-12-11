/**
 * Helpers puros para el módulo de Ayuda del producto.
 */

export const ETIQUETAS_SECCION_AYUDA = {
  inicio: 'Inicio del portal',
  perfil: 'Mi perfil, CV y portafolio',
  reportes: 'Reportes e informe final',
  historial: 'Historial de progreso',
  panel: 'Panel principal',
  estudiantes: 'Estudiantes asignados',
  expediente: 'Expediente del pasante',
  asignar: 'Asignar pasantes',
  usuarios: 'Gestión de usuarios'
}

export const obtenerEtiquetaSeccionAyuda = (seccion) => {
  const clave = String(seccion || '').trim().toLowerCase()
  return ETIQUETAS_SECCION_AYUDA[clave] || 'Guía general'
}

export const agruparArticulosPorSeccion = (articulos = []) => {
  if (!Array.isArray(articulos) || articulos.length === 0) {
    return []
  }

  const mapa = new Map()
  for (const articulo of articulos) {
    if (!articulo || typeof articulo !== 'object') {
      continue
    }
    const seccion = String(articulo.seccion || 'inicio').trim().toLowerCase()
    if (!mapa.has(seccion)) {
      mapa.set(seccion, {
        seccion,
        etiqueta: obtenerEtiquetaSeccionAyuda(seccion),
        articulos: []
      })
    }
    mapa.get(seccion).articulos.push(articulo)
  }

  return Array.from(mapa.values())
}

export const resolverSeccionAyudaDesdePanel = (itemActivo, { esSupervision = false, pasanteExpedienteId = null } = {}) => {
  const item = String(itemActivo || '').trim().toLowerCase()

  if (esSupervision) {
    if (item === 'estudiantes') {
      return pasanteExpedienteId ? 'expediente' : 'estudiantes'
    }
    if (item === 'asignaciones' || item === 'asignar') {
      return 'asignar'
    }
    if (item === 'usuarios') {
      return 'usuarios'
    }
    return 'panel'
  }

  if (item === 'perfil' || item === 'cv' || item === 'portafolio') {
    return 'perfil'
  }
  if (item === 'reportes') {
    return 'reportes'
  }
  if (item === 'historial') {
    return 'historial'
  }
  if (item === 'inicio' || item === '') {
    return 'inicio'
  }
  return ''
}

export const calcularIndiceAcordeon = (indiceActual, total, tecla) => {
  if (!Number.isInteger(total) || total <= 0) {
    return -1
  }
  const actual = Number.isInteger(indiceActual) && indiceActual >= 0 && indiceActual < total ? indiceActual : 0

  if (tecla === 'ArrowDown') {
    return (actual + 1) % total
  }
  if (tecla === 'ArrowUp') {
    return (actual - 1 + total) % total
  }
  if (tecla === 'Home') {
    return 0
  }
  if (tecla === 'End') {
    return total - 1
  }
  return actual
}
