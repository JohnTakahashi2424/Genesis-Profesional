export const construirNombreCompletoUsuario = (usuario) => {
  if (usuario?.nombre_completo) return usuario.nombre_completo
  const primerSegmento = usuario?.nombres || usuario?.nombre || ''
  const segundoSegmento = usuario?.apellidos || usuario?.apellido || ''
  const combinado = [primerSegmento, segundoSegmento].filter(Boolean).join(' ').trim()
  return combinado || 'Usuario'
}

export const construirConfigContadorNotificaciones = (usuario, token) => {
  const idUsuario = usuario?.id || usuario?.user_id
  const correo = usuario?.correo || usuario?.email || ''
  if (!idUsuario && !correo) {
    return { valido: false, config: null }
  }

  const params = {}
  if (idUsuario) params.user_id = idUsuario
  if (correo) params.correo = correo

  const config = { params }
  if (token) {
    config.headers = { Authorization: 'Bearer ' + token }
  }

  return { valido: true, config }
}

export const construirConfigRespaldoNotificaciones = (usuario, token) => {
  const idUsuario = usuario?.id || usuario?.user_id
  const config = {
    params: { user_id: idUsuario, limit: 1 }
  }
  if (token) {
    config.headers = { Authorization: 'Bearer ' + token }
  }
  return config
}

export const asegurarEstructuraFases = (fases) => {
  if (fases) return fases
  return {
    fase_1: { nombre: 'Fase 1: Currículum', estado: 'pendiente' },
    fase_2: { nombre: 'Fase 2: Aceptado', estado: 'pendiente' },
    fase_3: { nombre: 'Fase 3: Prácticas', estado: 'pendiente' },
    fase_4: { nombre: 'Fase 4: Informe final', estado: 'pendiente' }
  }
}

export const calcularEstadoFasesEnVivo = ({ tieneCv, tieneReporte, tieneInformeFinal }) => {
  const estadoFase3 = tieneInformeFinal
    ? 'completado'
    : (tieneReporte ? 'en_revision' : 'pendiente')

  return {
    fase_1: tieneCv ? 'completado' : 'pendiente',
    fase_2: (tieneReporte || tieneInformeFinal) ? 'completado' : 'pendiente',
    fase_3: estadoFase3,
    fase_4: tieneInformeFinal ? 'en_revision' : 'pendiente'
  }
}

export const extraerArrayRespuestaSettled = (resSettled) => {
  if (resSettled?.status !== 'fulfilled') return []
  const data = resSettled.value?.data?.data
  return Array.isArray(data) ? data : []
}

export const extraerFotoCvSettled = (cvSettled, normalizarUrl) => {
  if (cvSettled?.status !== 'fulfilled') return null
  const cvs = cvSettled.value?.data?.cvs
  if (!Array.isArray(cvs) || cvs.length === 0) return null
  const cv = cvs[0]
  const fotoBD = cv?.foto_url || cv?.foto || cv?.avatar
  return fotoBD ? normalizarUrl(fotoBD) : null
}

const tieneCvSettled = (cvRes) => {
  return cvRes?.status === 'fulfilled' && Boolean(cvRes.value?.data?.cvs?.length)
}

export const calcularEstadosDesdeRespuestas = ({ cvRes, repRes, infRes, fases, hasLocalCv }) => {
  const tieneCv = tieneCvSettled(cvRes) || hasLocalCv || fases.fase_1.estado === 'completado'
  const tieneReporte = extraerArrayRespuestaSettled(repRes).length > 0 || fases.fase_2.estado === 'completado'
  const tieneInformeFinal = extraerArrayRespuestaSettled(infRes).length > 0
    || fases.fase_4.estado === 'en_revision'
    || fases.fase_4.estado === 'completado'

  return calcularEstadoFasesEnVivo({ tieneCv, tieneReporte, tieneInformeFinal })
}
