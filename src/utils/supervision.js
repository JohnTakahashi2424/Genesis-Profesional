/**
 * Utilidades puras para métricas, gráfico de dona y formato del panel de supervisión.
 */

export const calcularMetricasResumen = (resumen = {}) => {
  const total = Math.max(0, Number(resumen.total_asignados) || 0)
  const finalizadosRaw = Math.max(0, Number(resumen.finalizados) || 0)
  const finalizados = total > 0 ? Math.min(finalizadosRaw, total) : 0
  const enProceso = total > 0 ? Math.max(0, total - finalizados) : 0

  const porcentajeFinalizados = total > 0 ? Math.round((finalizados / total) * 100) : 0
  const porcentajeEnProceso = total > 0 ? Math.max(0, 100 - porcentajeFinalizados) : 0
  const porcentajeAsignados = total > 0 ? 100 : 0

  return {
    total_asignados: total,
    en_proceso: enProceso,
    finalizados,
    porcentaje_asignados: porcentajeAsignados,
    porcentaje_en_proceso: porcentajeEnProceso,
    porcentaje_finalizados: porcentajeFinalizados
  }
}

export const calcularSegmentosDona = (porcentajeFinalizados, porcentajeEnProceso, radio = 46) => {
  const circunferencia = 2 * Math.PI * radio
  const pctFin = Math.max(0, Math.min(100, Number(porcentajeFinalizados) || 0))
  const pctProc = Math.max(0, Math.min(100 - pctFin, Number(porcentajeEnProceso) || 0))

  const largoFin = (pctFin / 100) * circunferencia
  const largoProc = (pctProc / 100) * circunferencia

  return {
    circunferencia: Number(circunferencia.toFixed(2)),
    finalizado: {
      dashArray: `${largoFin.toFixed(2)} ${circunferencia.toFixed(2)}`,
      dashOffset: 0
    },
    enProceso: {
      dashArray: `${largoProc.toFixed(2)} ${circunferencia.toFixed(2)}`,
      dashOffset: Number((-largoFin).toFixed(2))
    }
  }
}

export const formatearSaludoPersonal = (perfil = {}, usuario = {}) => {
  const nombres = (perfil?.nombres || usuario?.nombres || '').trim()
  const apellidos = (perfil?.apellidos || usuario?.apellidos || '').trim()
  return `${nombres} ${apellidos}`.trim()
}

export const formatearSaludoConTitulo = (perfil = {}, usuario = {}) => {
  const titulo = (perfil?.titulo || usuario?.titulo || '').trim()
  const base = formatearSaludoPersonal(perfil, usuario)
  if (!base && !titulo) {
    return ''
  }
  return [titulo, base].filter(Boolean).join(' ').trim()
}

export const obtenerClaseBadgeEstado = (estado) => {
  const norm = String(estado || '').trim().toLowerCase()
  if (norm === 'aprobado' || norm === 'completada' || norm === 'completado') {
    return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  }
  if (norm === 'observado') {
    return 'bg-rose-50 text-rose-700 border-rose-200'
  }
  if (norm === 'en revisión' || norm === 'en_revision') {
    return 'bg-amber-50 text-amber-700 border-amber-200'
  }
  return 'bg-blue-50 text-blue-700 border-blue-200'
}

export const esUrlFotoSupervision = (url) => {
  return typeof url === 'string' && /^\/api\/supervision\/estudiantes\/\d+\/foto(\?.*)?$/.test(url.trim())
}

export const cargarBlobFotoSupervision = async (url, { token, httpClient } = {}) => {
  if (!esUrlFotoSupervision(url) || !token || !httpClient) {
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

export const normalizarFiltrosEstudiantes = ({
  search = '',
  area = '',
  fase = '',
  supervisor_id = '',
  page = 1,
  per_page = 15
} = {}) => {
  const params = {
    page: Math.max(1, Number(page) || 1),
    per_page: Math.min(50, Math.max(1, Number(per_page) || 15))
  }

  const s = String(search || '').trim()
  if (s !== '') {
    params.search = s
  }

  const a = String(area || '').trim()
  if (a !== '' && a.toLowerCase() !== 'todos') {
    params.area = a
  }

  const f = String(fase || '').trim()
  if (f !== '' && f.toLowerCase() !== 'todos') {
    params.fase = f
  }

  const sup = Number(supervisor_id)
  if (Number.isInteger(sup) && sup > 0) {
    params.supervisor_id = sup
  }

  return params
}

const MESES_EXPEDIENTE = [
  'enero',
  'febrero',
  'marzo',
  'abril',
  'mayo',
  'junio',
  'julio',
  'agosto',
  'septiembre',
  'octubre',
  'noviembre',
  'diciembre'
]

/**
 * Formatea una fecha YYYY-MM-DD como "10 de enero de 2026" sin desplazamientos de zona horaria.
 */
export const formatearFechaExpediente = (valor) => {
  const limpio = String(valor || '').trim().slice(0, 10)
  const m = limpio.match(/^(\d{4})-(\d{2})-(\d{2})$/)
  if (!m) {
    return 'Sin dato'
  }
  const anio = Number(m[1])
  const mes = Number(m[2])
  const dia = Number(m[3])
  if (mes < 1 || mes > 12 || dia < 1 || dia > 31) {
    return 'Sin dato'
  }
  return `${dia} de ${MESES_EXPEDIENTE[mes - 1]} de ${anio}`
}

/**
 * Convierte un elemento de arreglo o texto de una sección del CV a texto legible.
 */
export const formatearItemCv = (item) => {
  if (typeof item === 'string') {
    return item.trim()
  }
  if (item && typeof item === 'object' && !Array.isArray(item)) {
    const partes = [
      item.titulo || item.nombre || item.cargo || item.idioma || '',
      item.institucion || item.nivel || item.empresa || item.descripcion || '',
      item.anio || item.periodo || ''
    ]
      .map((p) => String(p || '').trim())
      .filter(Boolean)
    return partes.join(' · ')
  }
  return ''
}

/**
 * Acorta una URL externa segura para mostrarla de forma limpia junto a su etiqueta.
 */
export const acortarUrlPortafolio = (url) => {
  const texto = String(url || '').trim()
  if (!texto) return 'Sin dato'
  return texto.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/+$/, '')
}

export const obtenerClaseBadgeHistorial = (estado) => {
  const norm = String(estado || '').trim().toLowerCase()
  if (norm === 'aprobado' || norm === 'aprobada' || norm === 'completado') {
    return 'bg-emerald-500 text-white'
  }
  if (norm === 'rechazado' || norm === 'rechazada') {
    return 'bg-rose-600 text-white'
  }
  return 'bg-amber-300/90 text-amber-950'
}
