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
