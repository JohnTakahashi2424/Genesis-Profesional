const MESES_CORTO = ['ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'sep.', 'oct.', 'nov.', 'dic.']

const ESTADOS_API_NOTIFICACION = {
  'No leídos': 'no_leidos',
  'Leídos': 'leidos'
}

const formatearHoraNotificacion = (d) => {
  const bruto = d.getHours()
  const periodo = bruto >= 12 ? 'p.m.' : 'a.m.'
  const horaStr = String(bruto % 12 || 12).padStart(2, '0')
  const minsStr = String(d.getMinutes()).padStart(2, '0')
  const segsStr = String(d.getSeconds()).padStart(2, '0')
  return horaStr + ':' + minsStr + ':' + segsStr + ' ' + periodo
}

export const formatearFechaNotificacion = (fechaRaw, formateadaBack) => {
  if (typeof formateadaBack === 'string' && formateadaBack.includes(' - ')) {
    return formateadaBack
  }
  if (!fechaRaw) return ''

  try {
    const d = new Date(fechaRaw)
    if (Number.isNaN(d.getTime())) return fechaRaw

    return [
      String(d.getDate()),
      'de',
      MESES_CORTO[d.getMonth()],
      String(d.getFullYear()),
      '-',
      formatearHoraNotificacion(d)
    ].join(' ')
  } catch {
    return fechaRaw
  }
}

export const construirConfigListaNotificaciones = ({ usuario, token, filtroOrden, filtroEstado }) => {
  const idUsuario = usuario?.id || usuario?.user_id || ''
  const params = {
    orden: filtroOrden,
    estado: ESTADOS_API_NOTIFICACION[filtroEstado] || 'todos'
  }
  if (idUsuario) params.user_id = idUsuario

  const config = { params }
  if (token) config.headers = { Authorization: 'Bearer ' + token }
  return config
}

export const construirConfigAccionNotificacion = (usuario, token) => {
  const idUsuario = usuario?.id || usuario?.user_id || ''
  const config = {
    params: idUsuario ? { user_id: idUsuario } : {}
  }
  if (token) config.headers = { Authorization: 'Bearer ' + token }
  return config
}

const esNotificacionGeneral = (titulo, tipo, mensaje) => {
  if (tipo === 'general' || tipo === 'bienvenida') return true
  if (titulo.includes('bienvenid')) return true
  return mensaje.includes('bienvenido') || mensaje.includes('cuenta ha sido creada')
}

export const debeMostrarBotonRecurso = (notif) => {
  if (!notif) return false

  const titulo = (notif.titulo || '').toLowerCase()
  const tipo = (notif.tipo || '').toLowerCase()
  const mensaje = (notif.mensaje || '').toLowerCase()

  if (esNotificacionGeneral(titulo, tipo, mensaje)) return false

  const palabrasTitulo = ['reporte', 'informe', 'observaci']
  const tiposRecurso = ['reporte', 'observacion', 'informe_final']

  return palabrasTitulo.some(p => titulo.includes(p))
    || tiposRecurso.includes(tipo)
    || String(notif.enlace || '').includes('reporte')
}

const esNotificacionInformeFinal = (textoCompleto) => {
  const claves = ['informe final', 'reporte final', 'informe-final', 'informe_final']
  if (claves.some(c => textoCompleto.includes(c))) return true
  return textoCompleto.includes('final') && (textoCompleto.includes('informe') || textoCompleto.includes('reporte'))
}

const extraerIdInformeNotificacion = (url, textoCompleto) => {
  const patrones = [/informe-final\/(\d+)/, /reportes\/(\d+)/, /(\d+)/]
  for (const patron of patrones) {
    const match = url.match(patron)
    if (match?.[1]) return match[1]
  }
  if (textoCompleto.includes('cass') && !textoCompleto.includes('empresas cass')) return '3'
  if (textoCompleto.includes('empresas cass')) return '2'
  return null
}

const resolverDestinoPorUrl = (urlFinal) => {
  if (!urlFinal) return { storageUpdates: {}, navArgs: ['reportes'] }

  if (urlFinal.includes('reporte')) {
    const matchId = urlFinal.match(/reportes\/(\d+)/)
    return matchId?.[1]
      ? { storageUpdates: { genesis_ver_reporte_id: matchId[1] }, navArgs: ['reportes', 'detalle', matchId[1]] }
      : { storageUpdates: {}, navArgs: ['reportes'] }
  }

  if (urlFinal.includes('perfil') || urlFinal.includes('cv')) {
    return { storageUpdates: {}, navArgs: ['perfil'] }
  }

  if (urlFinal.includes('historial')) {
    return { storageUpdates: {}, navArgs: ['historial'] }
  }

  return { storageUpdates: {}, navArgs: ['reportes'] }
}

export const resolverDestinoNotificacion = (enlace, notif) => {
  const url = String(enlace || notif?.enlace || '').toLowerCase()
  const textoCompleto = [notif?.titulo || '', notif?.mensaje || '', url]
    .join(' ')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')

  if (esNotificacionInformeFinal(textoCompleto)) {
    const targetId = extraerIdInformeNotificacion(url, textoCompleto)
    const storageUpdates = { genesis_ver_informe_final: 'true' }
    if (targetId) storageUpdates.genesis_ver_informe_final_id = String(targetId)
    return { storageUpdates, navArgs: ['reportes', 'informe_final_detalle', targetId] }
  }

  return resolverDestinoPorUrl(enlace || notif?.enlace || '')
}
