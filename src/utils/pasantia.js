export const CATALOGO_FASES_PASANTIA = {
  fase_1: 'Fase 1: Inicio',
  fase_2: 'Fase 2: Proceso',
  fase_3: 'Fase 3: Informe final',
  fase_4: 'Fase 4: Finalizado'
}

export const BADGE_ESTADO_FASE = {
  completado: {
    texto: '✓ Completado',
    clase: 'bg-[#10b981] text-black shadow-xs'
  },
  en_proceso: {
    texto: '✓ En proceso',
    clase: 'bg-[#FFC071] text-gray-900 shadow-xs'
  },
  pendiente: {
    texto: '✓ Pendiente',
    clase: 'bg-gray-200 text-gray-700'
  }
}

export const obtenerBadgeEstadoFase = (estado) => {
  const normalizado = String(estado || '').trim().toLowerCase()
  if (normalizado === 'completado') {
    return BADGE_ESTADO_FASE.completado
  }
  if (normalizado === 'en_proceso' || normalizado === 'en_revision') {
    return BADGE_ESTADO_FASE.en_proceso
  }
  return BADGE_ESTADO_FASE.pendiente
}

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
  const base = fases && typeof fases === 'object' ? fases : {}
  return {
    fase_1: {
      nombre: base.fase_1?.etiqueta || base.fase_1?.nombre || CATALOGO_FASES_PASANTIA.fase_1,
      estado: base.fase_1?.estado || 'pendiente'
    },
    fase_2: {
      nombre: base.fase_2?.etiqueta || base.fase_2?.nombre || CATALOGO_FASES_PASANTIA.fase_2,
      estado: base.fase_2?.estado || 'pendiente'
    },
    fase_3: {
      nombre: base.fase_3?.etiqueta || base.fase_3?.nombre || CATALOGO_FASES_PASANTIA.fase_3,
      estado: base.fase_3?.estado || 'pendiente'
    },
    fase_4: {
      nombre: base.fase_4?.etiqueta || base.fase_4?.nombre || CATALOGO_FASES_PASANTIA.fase_4,
      estado: base.fase_4?.estado || 'pendiente'
    }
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
