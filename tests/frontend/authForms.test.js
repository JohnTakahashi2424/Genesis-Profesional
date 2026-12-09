import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  esCorreoSintaxisValida,
  diagnosticarCorreoRegistro,
  validarCamposLogin,
  resolverErrorLogin,
  evaluarCorreoRegistro,
  mapearErroresRegistro,
  formatearTiempoSegundos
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
})
