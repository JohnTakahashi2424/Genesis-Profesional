const MAPA_MESES = {
  enero: 1, ene: 1, ener: 1,
  febrero: 2, feb: 2, febr: 2,
  marzo: 3, mar: 3,
  abril: 4, abr: 4,
  mayo: 5, may: 5,
  junio: 6, jun: 6,
  julio: 7, jul: 7,
  agosto: 8, ago: 8, agost: 8,
  septiembre: 9, sept: 9, sep: 9, setiembre: 9,
  octubre: 10, oct: 10,
  noviembre: 11, nov: 11,
  diciembre: 12, dic: 12
}

const EXTENSIONES_IMAGEN = ['.png', '.jpg', '.jpeg', '.webp', '.gif', '.bmp', '.avif']
const TIPOS_IMAGEN = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'image']
const CAMPOS_TEXTO_OBLIGATORIOS = [
  'nombre_pasante',
  'institucion',
  'presentacion',
  'generalidades',
  'procedimiento_pasantia',
  'descripcion_empresa',
  'descripcion_pasantia'
]

const extraerFechaInicio = (fechaInicio) => {
  if (!fechaInicio) return { anio: 2026, mesNum: 0 }
  const partes = String(fechaInicio).split('T')[0].split('-')
  if (partes.length < 2) return { anio: 2026, mesNum: 0 }
  return {
    anio: Number.parseInt(partes[0], 10) || 2026,
    mesNum: Number.parseInt(partes[1], 10) || 0
  }
}

const buscarMesEnTexto = (texto, usarStartsWith) => {
  if (!texto) return 0
  const textoLimpio = String(texto).toLowerCase().trim()
  for (const [clave, val] of Object.entries(MAPA_MESES)) {
    const coincide = usarStartsWith ? textoLimpio.startsWith(clave) : textoLimpio.includes(clave)
    if (coincide) return val
  }
  return 0
}

const extraerAnioDePeriodo = (periodo, anioActual) => {
  if (!periodo) return anioActual
  const matchAnio = String(periodo).match(/\b(20\d{2})\b/)
  return matchAnio ? Number.parseInt(matchAnio[1], 10) : anioActual
}

export const obtenerScoreMesInforme = (item) => {
  if (!item) return 0
  const fecha = extraerFechaInicio(item.fecha_inicio)
  const mesNum = fecha.mesNum || buscarMesEnTexto(item.mes, true) || buscarMesEnTexto(item.periodo, false)
  const anio = extraerAnioDePeriodo(item.periodo, fecha.anio)
  return (anio * 100) + mesNum
}

export const ordenarReportesPorMesDesc = (lista) => {
  if (!Array.isArray(lista)) return []
  return [...lista].sort((a, b) => {
    const scoreA = obtenerScoreMesInforme(a)
    const scoreB = obtenerScoreMesInforme(b)
    if (scoreB !== scoreA) return scoreB - scoreA
    return (Number(b.id) || 0) - (Number(a.id) || 0)
  })
}

const esUrlDataImagen = (url) => {
  return /^data:image\/(?:png|jpe?g|webp|gif|bmp);base64,/i.test(url)
}

const tieneExtensionImagen = (nombre, url) => {
  return EXTENSIONES_IMAGEN.some(ext => nombre.endsWith(ext) || url.includes(ext))
}

const esTipoMimeImagen = (tipo) => {
  if (TIPOS_IMAGEN.includes(tipo)) return true
  return tipo.startsWith('image/') && !tipo.includes('svg')
}

const clasificarAnexoPorMetadatos = (anx, src) => {
  const url = src.toLowerCase()
  const nombre = (anx.nombre || '').toLowerCase()
  const tipo = (anx.tipo || '').toLowerCase()

  return esUrlDataImagen(url) || tieneExtensionImagen(nombre, url) || esTipoMimeImagen(tipo)
}

export const esAnexoImagen = (anx, normalizarUrl) => {
  const src = anx?.url || anx?.preview || ''
  if (!normalizarUrl(src)) return false
  if (anx.es_imagen === true || anx.es_imagen === 'true') return true
  return clasificarAnexoPorMetadatos(anx, src)
}

export const validarCamposInformeFinal = (form, totalReportesSeleccionados) => {
  if (totalReportesSeleccionados === 0) return false
  return CAMPOS_TEXTO_OBLIGATORIOS.every(campo => Boolean(form?.[campo]?.trim()))
}

export const construirCamposTextoInforme = ({ form, userId, columnasMeses, filasPresupuesto, reportesDisponibles, anexos, calcularTotalFila }) => {
  const reportesSeleccionadosIds = reportesDisponibles
    .filter(r => r.seleccionado)
    .map(r => r.id)

  const itemsFormateados = filasPresupuesto.map((fila, idx) => ({
    gasto: fila.gasto.trim() || 'Gasto ' + (idx + 1),
    orden: idx + 1,
    montos: fila.montos,
    total: calcularTotalFila(fila)
  }))

  const anexosMeta = anexos.map(a => ({
    nombre: a.nombre,
    tipo: a.tipo,
    es_imagen: a.es_imagen,
    url: a.url && a.url.startsWith('data:') ? a.url : ''
  }))

  return {
    user_id: userId || '',
    nombre_pasante: form.nombre_pasante,
    institucion: form.institucion,
    presentacion: form.presentacion,
    generalidades: form.generalidades,
    procedimiento_pasantia: form.procedimiento_pasantia,
    descripcion_empresa: form.descripcion_empresa,
    descripcion_pasantia: form.descripcion_pasantia,
    estado: 'Enviado',
    reportes_ids: JSON.stringify(reportesSeleccionadosIds),
    presupuesto_columnas: JSON.stringify(columnasMeses),
    presupuesto_items: JSON.stringify(itemsFormateados),
    anexos_meta: JSON.stringify(anexosMeta)
  }
}
