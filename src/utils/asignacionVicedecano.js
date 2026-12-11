/**
 * Lógica pura y validaciones del módulo de asignación del Vicedecano (FASE 5B).
 */

export const FECHA_MINIMA_PASANTIA = '2000-01-01'
export const MAX_EMPRESA_CHARS = 150
export const MAX_AREA_OTRO_CHARS = 100
export const MAX_OBSERVACIONES_CHARS = 500
export const VALOR_AREA_OTRO = '__otro__'

/**
 * Calcula la fecha límite superior (hoy + 1 año) en formato YYYY-MM-DD.
 */
export const obtenerFechaMaximaPasantia = (referencia = new Date()) => {
  const base = referencia instanceof Date ? new Date(referencia.getTime()) : new Date(referencia)
  base.setFullYear(base.getFullYear() + 1)
  const anio = base.getFullYear()
  const mes = String(base.getMonth() + 1).padStart(2, '0')
  const dia = String(base.getDate()).padStart(2, '0')
  return `${anio}-${mes}-${dia}`
}

/**
 * Colapsa espacios múltiples y convierte a minúsculas para comparar textos.
 */
export const normalizarTextoComparacion = (valor) => {
  return String(valor || '')
    .trim()
    .replace(/\s+/g, ' ')
    .toLowerCase()
}

/**
 * Busca si lo escrito como empresa coincide (ignorando mayúsculas y espacios)
 * con alguna empresa existente en sugerencias.
 */
export const buscarEmpresaExistenteExacta = (texto, sugerencias = []) => {
  const objetivo = normalizarTextoComparacion(texto)
  if (!objetivo || !Array.isArray(sugerencias)) {
    return null
  }

  return (
    sugerencias.find((item) => normalizarTextoComparacion(item?.nombre) === objetivo) || null
  )
}

/**
 * Devuelve el aviso de empresa existente o cadena vacía si es nueva.
 */
export const obtenerAvisoEmpresaExistente = (texto, sugerencias = []) => {
  const coincidencia = buscarEmpresaExistenteExacta(texto, sugerencias)
  if (!coincidencia?.nombre) {
    return ''
  }
  return `Se usará la empresa existente: ${coincidencia.nombre}`
}

/**
 * Devuelve el aviso exacto cuando el pasante ya cuenta con un supervisor asignado.
 */
export const obtenerAvisoReasignacion = (pasanteSeleccionado) => {
  if (!pasanteSeleccionado || !pasanteSeleccionado.supervisor_id) {
    return ''
  }
  const nombreSupervisor = String(pasanteSeleccionado.supervisor_nombre || '').trim() || 'otro supervisor'
  return `Este pasante ya está asignado a ${nombreSupervisor}. Al guardar se reasignará`
}

/**
 * Comprueba si el área escrita en "Otro" coincide con un área del catálogo activo.
 */
export const buscarCoincidenciaCatalogo = (textoOtro, areasCatalogo = []) => {
  const norm = normalizarTextoComparacion(textoOtro)
  if (!norm || !Array.isArray(areasCatalogo)) {
    return null
  }

  return (
    areasCatalogo.find(
      (area) =>
        normalizarTextoComparacion(area?.nombre) === norm ||
        normalizarTextoComparacion(area?.codigo) === norm
    ) || null
  )
}

/**
 * Calcula el siguiente índice activo al navegar listas de sugerencias con flechas.
 */
export const calcularSiguienteIndiceLista = (indiceActual, totalOpciones, direccion) => {
  if (!totalOpciones || totalOpciones <= 0) {
    return -1
  }
  if (direccion === 'down') {
    return indiceActual < totalOpciones - 1 ? indiceActual + 1 : 0
  }
  if (direccion === 'up') {
    return indiceActual > 0 ? indiceActual - 1 : totalOpciones - 1
  }
  return indiceActual
}

/**
 * Valida los campos de asignación o corrección de datos de pasantía
 * con las mismas reglas estrictas del backend.
 */
export const validarFormularioAsignacion = (form = {}, opciones = {}) => {
  const modo = opciones.modo === 'editar' ? 'editar' : 'crear'
  const fechaMaxima = opciones.fechaMaxima || obtenerFechaMaximaPasantia()
  const errores = {}

  if (modo === 'crear') {
    if (!form.user_id || Number(form.user_id) <= 0) {
      errores.pasante = 'Debes seleccionar un estudiante o pasante activo.'
    }
    if (!form.supervisor_id || Number(form.supervisor_id) <= 0) {
      errores.supervisor = 'Selecciona un supervisor responsable activo.'
    }
  }

  const areaSeleccion = String(form.area_seleccion || '').trim()
  const areaOtroLimpia = String(form.area_otro || '').trim().replace(/\s+/g, ' ')

  if (!areaSeleccion) {
    errores.area = 'Selecciona un área de pasantía o elige "Otro".'
  } else if (areaSeleccion === VALOR_AREA_OTRO) {
    if (!areaOtroLimpia) {
      errores.area_otro = 'Especifica el área de pasantía personalizada.'
    } else if (areaOtroLimpia.length > MAX_AREA_OTRO_CHARS) {
      errores.area_otro = `El área personalizada no puede superar ${MAX_AREA_OTRO_CHARS} caracteres.`
    }
  } else if (areaOtroLimpia !== '') {
    errores.area = 'Debes elegir un área del catálogo o escribir otra, pero no ambas.'
  }

  const empresaLimpia = String(form.empresa || '').trim().replace(/\s+/g, ' ')
  if (!empresaLimpia) {
    errores.empresa = 'El nombre de la empresa es obligatorio.'
  } else if (empresaLimpia.length > MAX_EMPRESA_CHARS) {
    errores.empresa = `El nombre de la empresa no puede superar ${MAX_EMPRESA_CHARS} caracteres.`
  }

  const fecha = String(form.fecha_inicio || '').trim()
  if (!/^\d{4}-\d{2}-\d{2}$/.test(fecha)) {
    errores.fecha_inicio = 'Indica una fecha de inicio válida.'
  } else {
    const [anio, mes, dia] = fecha.split('-').map(Number)
    const comprobacion = new Date(Date.UTC(anio, mes - 1, dia))
    const fechaValidaCalendario =
      comprobacion.getUTCFullYear() === anio &&
      comprobacion.getUTCMonth() === mes - 1 &&
      comprobacion.getUTCDate() === dia

    if (!fechaValidaCalendario) {
      errores.fecha_inicio = 'La fecha indicada no existe en el calendario.'
    } else if (fecha < FECHA_MINIMA_PASANTIA || fecha > fechaMaxima) {
      errores.fecha_inicio = `La fecha de inicio debe estar entre ${FECHA_MINIMA_PASANTIA} y ${fechaMaxima}.`
    }
  }

  if (modo === 'crear') {
    const obs = String(form.observaciones || '').trim()
    if (obs.length > MAX_OBSERVACIONES_CHARS) {
      errores.observaciones = `Las observaciones no pueden superar ${MAX_OBSERVACIONES_CHARS} caracteres.`
    }
  }

  return {
    valido: Object.keys(errores).length === 0,
    errores
  }
}
