const CATEGORIAS_REPORTE = new Set(['reportes', 'reportes_aprobados', 'reportes_rechazados'])

const MESES_HISTORIAL = [
  'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
  'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'
]

const CLAVES_BORDE_TARJETA = {
  cv: 'border-2 border-[#9E2A2B]',
  reportes: 'border-2 border-[#1E3A8A]',
  anexos: 'border-2 border-[#F59E0B]',
  reportes_rechazados: 'border-2 border-[#DC2626]',
  reportes_aprobados: 'border-2 border-[#16A34A]',
  cambio_estado: 'border-2 border-[#0284C7]',
  perfil: 'border-2 border-[#9CA3AF]'
}

const normalizarTextoComparacion = (partes) => {
  return partes
    .map(p => p || '')
    .join(' ')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
}

const obtenerClaveReporte = (item, textoCompleto) => {
  const matchMes = textoCompleto.match(/mes de ([a-záéíóúñ]+)/i)
  if (matchMes) return 'mes_' + matchMes[1].trim().toLowerCase()

  const matchId = (item.accion_url || '').match(/reportes\/(\d+)/i)
  if (matchId) return 'id_' + matchId[1]

  return 'fecha_' + (item.fecha_agrupada || item.id)
}

const asignarProgresoReporteMensual = (item, texto, estado) => {
  const clave = obtenerClaveReporte(item, texto)
  if (!estado.reportesVistos[clave]) {
    estado.contadorReportes++
    estado.reportesVistos[clave] = Math.min(70, Math.max(10, estado.contadorReportes * 10))
  }
  item.progreso = estado.reportesVistos[clave]
  estado.ultimoProgreso = item.progreso
}

const actualizarProgresoItem = (item, estado) => {
  const texto = [item.titulo || '', item.descripcion || '', item.accion_url || ''].join(' ').toLowerCase()

  if (texto.includes('final')) {
    estado.ultimoProgreso = 100
    item.progreso = 100
    return
  }

  if (CATEGORIAS_REPORTE.has(item.categoria) || texto.includes('reporte')) {
    asignarProgresoReporteMensual(item, texto, estado)
    return
  }

  item.progreso = estado.ultimoProgreso > 0 ? estado.ultimoProgreso : (Number(item.progreso) || 0)
}

export const obtenerEstadoInicialIndicadores = () => true

export const alternarEstadoIndicadores = (abierto) => !abierto

export const normalizarProgresos = (lista) => {
  if (!Array.isArray(lista) || lista.length === 0) return []

  const listaAsc = [...lista].sort((a, b) => {
    const tA = new Date(a.fecha_exacta_raw || 0).getTime()
    const tB = new Date(b.fecha_exacta_raw || 0).getTime()
    return tA - tB
  })

  const estado = { reportesVistos: {}, contadorReportes: 0, ultimoProgreso: 0 }
  listaAsc.forEach(item => actualizarProgresoItem(item, estado))
  return listaAsc
}

export const construirConfigApiHistorial = (usuario, token) => {
  const idUsuario = usuario?.id || usuario?.user_id || usuario?.usuario_id
  const config = {}
  if (token) config.headers = { Authorization: 'Bearer ' + token }
  if (idUsuario) config.params = { user_id: idUsuario }
  return config
}

const inferirDestinoAccion = (accionUrl) => {
  if (!accionUrl) return 'reportes'
  if (accionUrl.includes('perfil')) return 'perfil'
  if (accionUrl.includes('cv')) return 'cv'
  return 'reportes'
}

export const mapearItemHistorial = (item) => {
  return {
    id: item.id,
    fecha_agrupada: item.fecha_agrupada || item.fecha,
    fecha_exacta_raw: item.fecha_exacta || item.created_at,
    titulo: item.titulo,
    descripcion: item.descripcion,
    fecha_exacta_formato: item.fecha_hora_formateada || item.fecha_exacta,
    accion_texto: item.accion_texto || 'Ver reporte',
    accion_url: item.accion_url,
    accion_destino: inferirDestinoAccion(item.accion_url),
    progreso: Number(item.progreso) || 0,
    categoria: item.categoria || 'reportes'
  }
}

export const obtenerBordeTarjetaHistorial = (categoria) => {
  return CLAVES_BORDE_TARJETA[categoria] || 'border-2 border-[#1E3A8A]'
}

const formatearHoraDoce = (date) => {
  const bruto = date.getHours()
  const periodo = bruto >= 12 ? 'p.m.' : 'a.m.'
  const hora12 = String(bruto % 12 || 12).padStart(2, '0')
  const mins = String(date.getMinutes()).padStart(2, '0')
  const segs = String(date.getSeconds()).padStart(2, '0')
  return hora12 + ':' + mins + ':' + segs + ' ' + periodo
}

const formatearDesdeStringSeparado = (fechaStr) => {
  const partes = fechaStr.split(' - ')
  return { fecha: partes[0].trim() + ' -', hora: partes[1].trim() }
}

export const formatearFechaHoraPartes = (item) => {
  if (item.fecha_linea1 && item.fecha_linea2) {
    return { fecha: item.fecha_linea1, hora: item.fecha_linea2 }
  }

  const fechaStr = item.fecha_exacta_formato
  if (typeof fechaStr === 'string' && fechaStr.includes(' - ')) {
    return formatearDesdeStringSeparado(fechaStr)
  }

  const parsed = new Date(item.fecha_exacta_raw || fechaStr)
  if (Number.isNaN(parsed.getTime())) {
    return { fecha: fechaStr || '', hora: '' }
  }

  const fecha = [
    String(parsed.getDate()).padStart(2, '0'),
    'de',
    MESES_HISTORIAL[parsed.getMonth()],
    'de',
    String(parsed.getFullYear()),
    '-'
  ].join(' ')

  return { fecha, hora: formatearHoraDoce(parsed) }
}

export const obtenerDescripcionItemHistorial = (item) => {
  const txt = normalizarTextoComparacion([
    item?.titulo,
    item?.descripcion,
    item?.accion_texto,
    item?.accion_url
  ])
  if (txt.includes('informe final') || txt.includes('reporte final')) {
    return 'Se ha enviado el informe final'
  }
  return item?.descripcion || ''
}

const esAccionInformeFinal = (item, textoNormalizado) => {
  if (Number(item?.progreso) === 100) return true
  const frases = ['informe final', 'reporte final', 'informe-final', 'informe_final']
  if (frases.some(f => textoNormalizado.includes(f))) return true
  return textoNormalizado.includes('final') && (textoNormalizado.includes('informe') || textoNormalizado.includes('reporte'))
}

const extraerIdInformeHistorial = (url, descripcion) => {
  const patrones = [/informe-final\/(\d+)/, /reportes\/(\d+)/, /(\d+)/]
  for (const patron of patrones) {
    const match = url.match(patron)
    if (match?.[1]) return match[1]
  }
  const matchDesc = descripcion.match(/(\d+)/)
  return matchDesc?.[1] || null
}

const resolverInformeFinalHistorial = (url, descripcion) => {
  const matchId = extraerIdInformeHistorial(url, descripcion)
  const storageUpdates = { genesis_ver_informe_final: 'true' }
  if (matchId) storageUpdates.genesis_ver_informe_final_id = matchId
  return {
    storageUpdates,
    navArgs: ['reportes', 'informe_final_detalle', matchId]
  }
}

const resolverRutaNoInforme = (accionUrl, accionDestino) => {
  if (accionUrl.includes('reporte')) {
    const match = accionUrl.match(/reportes\/(\d+)/)
    return match?.[1]
      ? { storageUpdates: { genesis_ver_reporte_id: match[1] }, navArgs: ['reportes', 'detalle', match[1]] }
      : { storageUpdates: {}, navArgs: ['reportes'] }
  }

  if (accionUrl.includes('perfil') || accionUrl.includes('cv')) {
    return { storageUpdates: {}, navArgs: [accionDestino || 'perfil'] }
  }

  return { storageUpdates: {}, navArgs: [accionDestino || 'reportes'] }
}

export const clasificarAccionHistorial = (item) => {
  const url = String(item?.accion_url || '').toLowerCase()
  const descripcion = String(item?.descripcion || '').toLowerCase()
  const textoCompleto = normalizarTextoComparacion([
    item?.titulo,
    descripcion,
    url,
    item?.accion_texto,
    item?.categoria
  ])

  if (esAccionInformeFinal(item, textoCompleto)) {
    return resolverInformeFinalHistorial(url, descripcion)
  }

  return resolverRutaNoInforme(item?.accion_url || '', item?.accion_destino)
}
