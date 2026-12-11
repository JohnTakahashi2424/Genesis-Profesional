const REGEX_EMAIL_BASICO = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/
const REGEX_CORREO_INSTITUCIONAL = /^[a-zA-Z0-9._%+-]+@ugb\.edu\.sv$/i

export const esCorreoSintaxisValida = (correoLimpio) => {
  return correoLimpio.length <= 254 && REGEX_EMAIL_BASICO.test(correoLimpio)
}

export const esCorreoInstitucionalUgb = (correo) => {
  const correoLimpio = String(correo || '').trim().toLowerCase()
  return correoLimpio.length <= 254 && REGEX_CORREO_INSTITUCIONAL.test(correoLimpio)
}

const validarFormatoCorreoLogin = (correoLimpio) => {
  if (!correoLimpio) return 'Debe completar todos los campos para continuar'
  if (!esCorreoSintaxisValida(correoLimpio)) return 'El formato del correo institucional es inválido.'
  if (!esCorreoInstitucionalUgb(correoLimpio)) {
    return 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)'
  }
  return ''
}

export const validarCamposLogin = (correo, contrasena) => {
  const correoLimpio = (correo || '').trim().toLowerCase()
  const pass = contrasena || ''
  const errorCorreo = validarFormatoCorreoLogin(correoLimpio)
  const errorContrasena = pass ? '' : 'Debe completar todos los campos para continuar'

  return {
    correoLimpio,
    pass,
    errorCorreo,
    errorContrasena,
    valido: !errorCorreo && !errorContrasena
  }
}

const aplicarFallback422Login = (mensajeFallback, formState) => {
  return {
    errorCorreo: String(formState?.correo || '').trim() ? '' : mensajeFallback,
    errorContrasena: formState?.contrasena ? '' : mensajeFallback,
    errorGeneral: ''
  }
}

const mapearError422Login = (data, formState) => {
  const errores = data?.errores || {}
  const errorCorreo = errores.correo?.[0] || ''
  const errorContrasena = errores.contrasena?.[0] || ''

  if (errorCorreo || errorContrasena) {
    return { errorCorreo, errorContrasena, errorGeneral: '' }
  }

  return aplicarFallback422Login(
    data?.mensaje || 'Debe completar todos los campos para continuar',
    formState
  )
}

const HANDLERS_ERROR_LOGIN = {
  401: (data) => ({
    errorCorreo: '',
    errorContrasena: data?.mensaje || 'Correo o contraseña incorrectos. Intentalo de nuevo.',
    errorGeneral: ''
  }),
  422: (data, formState) => mapearError422Login(data, formState),
  403: (data) => ({
    errorCorreo: '',
    errorContrasena: '',
    errorGeneral: data?.mensaje || 'La cuenta no se encuentra activa en el sistema.'
  })
}

export const resolverErrorLogin = (err, formState = {}) => {
  if (!err?.response?.data) {
    return {
      errorCorreo: '',
      errorContrasena: '',
      errorGeneral: 'Error al conectar con el servidor. Intente más tarde.'
    }
  }

  const handler = HANDLERS_ERROR_LOGIN[err.response.status]
  if (handler) return handler(err.response.data, formState)

  return {
    errorCorreo: '',
    errorContrasena: '',
    errorGeneral: err.response.data?.mensaje || 'Error al procesar la solicitud. Intente de nuevo.'
  }
}

export const diagnosticarCorreoRegistro = (correoLimpio) => {
  if (!correoLimpio) return 'Este campo es requerido'
  if (!esCorreoSintaxisValida(correoLimpio)) return 'Ingrese un correo electrónico válido'
  if (!esCorreoInstitucionalUgb(correoLimpio)) {
    return 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)'
  }
  return ''
}

export const evaluarCorreoRegistro = (nuevoCorreo, { nombresValido, apellidosValido, tocado }) => {
  if (!nombresValido || !apellidosValido) {
    return { error: '', debeConsultarApi: false, correoLimpio: '' }
  }

  const correoLimpio = (nuevoCorreo || '').trim().toLowerCase()
  const mensaje = diagnosticarCorreoRegistro(correoLimpio)

  if (mensaje) {
    return {
      error: tocado ? mensaje : undefined,
      debeConsultarApi: false,
      correoLimpio
    }
  }

  return { error: '', debeConsultarApi: true, correoLimpio }
}

export const mapearErroresRegistro = (err) => {
  if (!err?.response?.data) {
    return {
      estadoFlujo: 2,
      erroresPorCampo: {},
      errorGeneral: 'Error de conexión con el servidor. Intente más tarde.'
    }
  }

  const datos = err.response.data
  const erroresBackend = datos.errores || {}
  const erroresPorCampo = {}
  let estadoFlujo = 2

  for (const campo of ['correo', 'nombres', 'apellidos']) {
    if (erroresBackend[campo]) {
      estadoFlujo = 1
      erroresPorCampo[campo] = erroresBackend[campo][0]
    }
  }

  if (erroresBackend.contrasena) {
    erroresPorCampo.contrasena = erroresBackend.contrasena[0]
  }

  return {
    estadoFlujo,
    erroresPorCampo,
    errorGeneral: datos.mensaje || 'No fue posible completar el registro. Intente nuevamente.'
  }
}

export const formatearTiempoSegundos = (totalSegundos) => {
  const minutos = Math.floor(totalSegundos / 60)
  const segundos = totalSegundos % 60
  return String(minutos) + ':' + String(segundos).padStart(2, '0')
}

export const obtenerPropsBotonLogin = (loading) => {
  const activo = Boolean(loading)
  return {
    disabled: activo,
    ariaBusy: activo ? 'true' : 'false',
    mostrarSpinner: activo,
    texto: activo ? 'Iniciando sesión...' : 'Iniciar sesión'
  }
}

export const ejecutarEnvioLogin = async ({
  formState,
  estadoUi,
  enviarLogin,
  alExito
}) => {
  if (estadoUi.loading) {
    return { omitido: true, valido: false }
  }

  estadoUi.errorCorreo = ''
  estadoUi.errorContrasena = ''
  estadoUi.errorGeneral = ''

  const validacion = validarCamposLogin(formState.correo, formState.contrasena)
  if (!validacion.valido) {
    estadoUi.errorCorreo = validacion.errorCorreo
    estadoUi.errorContrasena = validacion.errorContrasena
    return { omitido: false, valido: false }
  }

  estadoUi.loading = true

  try {
    const res = await enviarLogin({
      correo: validacion.correoLimpio,
      contrasena: validacion.pass
    })
    if (alExito) {
      alExito(res)
    }
    return { omitido: false, valido: true, exito: true, res }
  } catch (err) {
    const erroresMapeados = resolverErrorLogin(err, formState)
    estadoUi.errorCorreo = erroresMapeados.errorCorreo
    estadoUi.errorContrasena = erroresMapeados.errorContrasena
    estadoUi.errorGeneral = erroresMapeados.errorGeneral
    return { omitido: false, valido: true, exito: false }
  } finally {
    estadoUi.loading = false
  }
}
