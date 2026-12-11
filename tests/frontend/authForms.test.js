import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  esCorreoSintaxisValida,
  diagnosticarCorreoRegistro,
  validarCamposLogin,
  resolverErrorLogin,
  evaluarCorreoRegistro,
  mapearErroresRegistro,
  formatearTiempoSegundos,
  obtenerPropsBotonLogin,
  ejecutarEnvioLogin
} from '../../src/utils/authForms.js'

describe('authForms helpers (LoginModal, RegistroModal, RecuperarPasswordModal)', () => {
  it('valida sintaxis y campos obligatorios de login conservando mensajes exactos', () => {
    assert.equal(esCorreoSintaxisValida('estu@ugb.edu.sv'), true)
    assert.equal(esCorreoSintaxisValida('a'.repeat(245) + '@ugb.edu.sv'), false)
    assert.equal(diagnosticarCorreoRegistro(''), 'Este campo es requerido')
    assert.equal(diagnosticarCorreoRegistro('estu@ugb.edu.sv'), '')

    const vacio = validarCamposLogin('', '')
    assert.equal(vacio.valido, false)
    assert.equal(vacio.errorCorreo, 'Debe completar todos los campos para continuar')
    assert.equal(vacio.errorContrasena, 'Debe completar todos los campos para continuar')

    const dominio = validarCamposLogin('test@gmail.com', 'Clave123!')
    assert.equal(dominio.valido, false)
    assert.equal(dominio.errorCorreo, 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)')

    const subdominio = validarCamposLogin('test@sub.ugb.edu.sv', 'Clave123!')
    assert.equal(subdominio.valido, false)
    assert.equal(subdominio.errorCorreo, 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)')

    const variante = validarCamposLogin('test@ugb.edu.sv.com', 'Clave123!')
    assert.equal(variante.valido, false)
    assert.equal(variante.errorCorreo, 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)')

    assert.equal(
      diagnosticarCorreoRegistro('test@sub.ugb.edu.sv'),
      'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)'
    )

    const ok = validarCamposLogin('  ESTU@ugb.edu.sv ', 'Clave123!')
    assert.equal(ok.valido, true)
    assert.equal(ok.correoLimpio, 'estu@ugb.edu.sv')
  })

  it('mapea respuestas de error HTTP en login sin anidamientos ni cambios de contrato', () => {
    assert.deepEqual(resolverErrorLogin(new Error('network')), {
      errorCorreo: '',
      errorContrasena: '',
      errorGeneral: 'Error al conectar con el servidor. Intente más tarde.'
    })

    assert.equal(
      resolverErrorLogin({ response: { status: 401, data: {} } }).errorContrasena,
      'Correo o contraseña incorrectos. Intentalo de nuevo.'
    )

    assert.deepEqual(
      resolverErrorLogin({ response: { status: 422, data: { errores: { correo: ['Correo requerido'] } } } }),
      { errorCorreo: 'Correo requerido', errorContrasena: '', errorGeneral: '' }
    )

    assert.deepEqual(
      resolverErrorLogin({ response: { status: 422, data: { mensaje: 'Faltan datos' } } }, { correo: '', contrasena: '' }),
      { errorCorreo: 'Faltan datos', errorContrasena: 'Faltan datos', errorGeneral: '' }
    )

    assert.equal(
      resolverErrorLogin({ response: { status: 403, data: {} } }).errorGeneral,
      'La cuenta no se encuentra activa en el sistema.'
    )
  })

  it('evalua correo de registro secuencialmente y mapea errores de envio', () => {
    assert.deepEqual(
      evaluarCorreoRegistro('x@ugb.edu.sv', { nombresValido: false, apellidosValido: true, tocado: true }),
      { error: '', debeConsultarApi: false, correoLimpio: '' }
    )

    assert.equal(
      evaluarCorreoRegistro('bad@gmail.com', { nombresValido: true, apellidosValido: true, tocado: false }).error,
      undefined
    )

    assert.equal(
      evaluarCorreoRegistro('bad@gmail.com', { nombresValido: true, apellidosValido: true, tocado: true }).error,
      'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)'
    )

    assert.deepEqual(
      evaluarCorreoRegistro('Ana.UGB@ugb.edu.sv', { nombresValido: true, apellidosValido: true, tocado: true }),
      { error: '', debeConsultarApi: true, correoLimpio: 'ana.ugb@ugb.edu.sv' }
    )

    const mapped = mapearErroresRegistro({
      response: {
        data: {
          mensaje: 'Error de validacion',
          errores: { correo: ['Duplicado'], contrasena: ['Debil'] }
        }
      }
    })
    assert.equal(mapped.estadoFlujo, 1)
    assert.equal(mapped.erroresPorCampo.correo, 'Duplicado')
    assert.equal(mapped.erroresPorCampo.contrasena, 'Debil')
  })

  it('formatea temporizador a M:SS sin literales dependientes de variables no rastreadas', () => {
    assert.equal(formatearTiempoSegundos(90), '1:30')
    assert.equal(formatearTiempoSegundos(65), '1:05')
    assert.equal(formatearTiempoSegundos(5), '0:05')
    assert.equal(formatearTiempoSegundos(0), '0:00')
  })

  it('controla estado de carga en login, evita doble envío y restaura al terminar con éxito o error', async () => {
    assert.deepEqual(obtenerPropsBotonLogin(false), {
      disabled: false,
      ariaBusy: 'false',
      mostrarSpinner: false,
      texto: 'Iniciar sesión'
    })
    assert.deepEqual(obtenerPropsBotonLogin(true), {
      disabled: true,
      ariaBusy: 'true',
      mostrarSpinner: true,
      texto: 'Iniciando sesión...'
    })

    // Caso 1: validación local fallida no activa carga ni invoca API
    let llamadas = 0
    const estadoInvalido = { loading: false, errorCorreo: '', errorContrasena: '', errorGeneral: '' }
    const resInvalido = await ejecutarEnvioLogin({
      formState: { correo: '', contrasena: '' },
      estadoUi: estadoInvalido,
      enviarLogin: async () => { llamadas++ }
    })
    assert.equal(resInvalido.valido, false)
    assert.equal(estadoInvalido.loading, false)
    assert.equal(llamadas, 0)

    // Caso 2: petición en vuelo bloquea doble envío (ej. Enter repetido) y restaura tras éxito
    let resolverLogin
    const promesaPendiente = new Promise((resolve) => {
      resolverLogin = resolve
    })
    const estadoOk = { loading: false, errorCorreo: '', errorContrasena: '', errorGeneral: '' }
    let recibioExito = null

    const envio1 = ejecutarEnvioLogin({
      formState: { correo: 'usss000001@ugb.edu.sv', contrasena: 'Clave123!' },
      estadoUi: estadoOk,
      enviarLogin: async () => {
        llamadas++
        return promesaPendiente
      },
      alExito: (res) => { recibioExito = res }
    })

    assert.equal(estadoOk.loading, true)
    assert.equal(obtenerPropsBotonLogin(estadoOk.loading).ariaBusy, 'true')
    assert.equal(obtenerPropsBotonLogin(estadoOk.loading).texto, 'Iniciando sesión...')

    const envioDuplicado = await ejecutarEnvioLogin({
      formState: { correo: 'usss000001@ugb.edu.sv', contrasena: 'Clave123!' },
      estadoUi: estadoOk,
      enviarLogin: async () => { llamadas++ }
    })
    assert.equal(envioDuplicado.omitido, true)
    assert.equal(llamadas, 1)

    resolverLogin({ redireccion: '/panel' })
    const resOk = await envio1
    assert.equal(resOk.exito, true)
    assert.equal(estadoOk.loading, false)
    assert.deepEqual(recibioExito, { redireccion: '/panel' })
    assert.equal(obtenerPropsBotonLogin(estadoOk.loading).disabled, false)
    assert.equal(obtenerPropsBotonLogin(estadoOk.loading).texto, 'Iniciar sesión')

    // Caso 3: error de API restaura estado normal y conserva mensaje mapeado
    const estadoErr = { loading: false, errorCorreo: '', errorContrasena: '', errorGeneral: '' }
    const resErr = await ejecutarEnvioLogin({
      formState: { correo: 'usss000001@ugb.edu.sv', contrasena: 'Incorrecta!' },
      estadoUi: estadoErr,
      enviarLogin: async () => {
        throw { response: { status: 401, data: { mensaje: 'Credenciales inválidas' } } }
      }
    })
    assert.equal(resErr.exito, false)
    assert.equal(estadoErr.loading, false)
    assert.equal(estadoErr.errorContrasena, 'Credenciales inválidas')
    assert.equal(obtenerPropsBotonLogin(estadoErr.loading).ariaBusy, 'false')
  })
})
