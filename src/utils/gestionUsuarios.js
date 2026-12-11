/**
 * Helpers puros y validaciones de VicedecanoUsuarios.vue.
 */

export const REGEX_CORREO_UGB_ESTRICTO = /^[a-z0-9._%+-]+@ugb\.edu\.sv$/

export const ETIQUETAS_ROL_GESTION = {
  estudiante: 'Pasante',
  pasante: 'Pasante',
  supervisor: 'Supervisor',
  vice_decano: 'Vicedecano'
}

export const obtenerEtiquetaRolUsuario = (rol) => {
  const clave = String(rol || '').trim().toLowerCase()
  return ETIQUETAS_ROL_GESTION[clave] || 'Sin rol'
}

export const validarCambioEstadoUsuario = ({ estado, motivo }) => {
  const errores = {}
  const estadoNorm = String(estado || '').trim().toLowerCase()
  const motivoLimpio = String(motivo || '').trim()

  if (!['activo', 'inactivo'].includes(estadoNorm)) {
    errores.estado = 'Selecciona un estado válido.'
  }

  if (estadoNorm === 'inactivo' && motivoLimpio === '') {
    errores.motivo = 'El motivo es obligatorio para desactivar una cuenta.'
  } else if (motivoLimpio.length > 255) {
    errores.motivo = 'El motivo no puede superar los 255 caracteres.'
  }

  return {
    valido: Object.keys(errores).length === 0,
    errores,
    payload: {
      estado: estadoNorm,
      motivo: motivoLimpio
    }
  }
}

export const validarFormularioPersonal = (form = {}) => {
  const errores = {}
  const nombres = String(form.nombres || '').replace(/\s+/g, ' ').trim()
  const apellidos = String(form.apellidos || '').replace(/\s+/g, ' ').trim()
  const correo = String(form.correo || '').trim()
  const rol = String(form.rol || '').trim().toLowerCase()
  const estado = String(form.estado || 'activo').trim().toLowerCase()
  const titulo = String(form.titulo || '').replace(/\s+/g, ' ').trim()
  const facultad = String(form.facultad || '').replace(/\s+/g, ' ').trim()

  if (!nombres || nombres.length > 100) {
    errores.nombres = 'Los nombres son obligatorios (máximo 100 caracteres).'
  }
  if (!apellidos || apellidos.length > 100) {
    errores.apellidos = 'Los apellidos son obligatorios (máximo 100 caracteres).'
  }
  if (
    !correo
    || /\s/.test(correo)
    || correo !== correo.toLowerCase()
    || correo.length > 100
    || !REGEX_CORREO_UGB_ESTRICTO.test(correo)
  ) {
    errores.correo = 'Usa un correo @ugb.edu.sv en minúsculas y sin espacios (máximo 100 caracteres).'
  }
  if (!['supervisor', 'vice_decano'].includes(rol)) {
    errores.rol = 'Selecciona supervisor o vice_decano.'
  }
  if (!['activo', 'inactivo'].includes(estado)) {
    errores.estado = 'Selecciona activo o inactivo.'
  }
  if (titulo.length > 20) {
    errores.titulo = 'El título no puede superar los 20 caracteres.'
  }
  if (facultad.length > 150) {
    errores.facultad = 'La facultad no puede superar los 150 caracteres.'
  }

  return {
    valido: Object.keys(errores).length === 0,
    errores,
    payload: {
      nombres,
      apellidos,
      correo,
      rol,
      estado,
      titulo: titulo || null,
      facultad: facultad || null
    }
  }
}
