import test from 'node:test'
import assert from 'node:assert/strict'
import {
  VALOR_AREA_OTRO,
  buscarCoincidenciaCatalogo,
  calcularSiguienteIndiceLista,
  obtenerAvisoEmpresaExistente,
  obtenerAvisoReasignacion,
  normalizarEncargadoNombre,
  obtenerFechaMaximaPasantia,
  validarEncargadoNombre,
  validarFormularioAsignacion
} from '../../src/utils/asignacionVicedecano.js'

test('validarFormularioAsignacion exige campos obligatorios y valida área del catálogo o Otro', () => {
  const fechaMax = obtenerFechaMaximaPasantia(new Date('2026-12-10T12:00:00Z'))
  assert.equal(fechaMax, '2027-12-10')

  const vacio = validarFormularioAsignacion({}, { fechaMaxima: fechaMax })
  assert.equal(vacio.valido, false)
  assert.ok(vacio.errores.pasante)
  assert.ok(vacio.errores.supervisor)
  assert.ok(vacio.errores.area)
  assert.ok(vacio.errores.empresa)
  assert.ok(vacio.errores.encargado_nombre)
  assert.ok(vacio.errores.fecha_inicio)

  const otroVacio = validarFormularioAsignacion(
    {
      user_id: 10,
      supervisor_id: 3,
      area_seleccion: VALOR_AREA_OTRO,
      area_otro: '   ',
      empresa: 'CASS',
      fecha_inicio: '2026-06-01'
    },
    { fechaMaxima: fechaMax }
  )
  assert.equal(otroVacio.valido, false)
  assert.ok(otroVacio.errores.area_otro)

  const validoCatalogo = validarFormularioAsignacion(
    {
      user_id: 10,
      supervisor_id: 3,
      area_seleccion: '2',
      area_otro: '',
      empresa: 'Banco Agrícola',
      encargado_nombre: 'Ing. Ana Ramírez',
      fecha_inicio: '2026-06-01',
      observaciones: 'Inicio ciclo I'
    },
    { fechaMaxima: fechaMax }
  )
  assert.equal(validoCatalogo.valido, true)
  assert.deepEqual(validoCatalogo.errores, {})

  const validoOtro = validarFormularioAsignacion(
    {
      user_id: 10,
      supervisor_id: 3,
      area_seleccion: VALOR_AREA_OTRO,
      area_otro: '  Ciencia de Datos ',
      empresa: 'CASS',
      encargado_nombre: 'María López',
      fecha_inicio: '2026-06-01'
    },
    { fechaMaxima: fechaMax }
  )
  assert.equal(validoOtro.valido, true)
})

test('validarFormularioAsignacion rechaza fechas fuera de rango, textos largos y calendario inexistente', () => {
  const fechaMax = '2027-12-10'

  const antesDe2000 = validarFormularioAsignacion(
    {
      user_id: 1,
      supervisor_id: 2,
      area_seleccion: '1',
      empresa: 'CASS',
      fecha_inicio: '1999-12-31'
    },
    { fechaMaxima: fechaMax }
  )
  assert.equal(antesDe2000.valido, false)
  assert.ok(antesDe2000.errores.fecha_inicio)

  const muyFutura = validarFormularioAsignacion(
    {
      user_id: 1,
      supervisor_id: 2,
      area_seleccion: '1',
      empresa: 'CASS',
      fecha_inicio: '2027-12-11'
    },
    { fechaMaxima: fechaMax }
  )
  assert.equal(muyFutura.valido, false)
  assert.ok(muyFutura.errores.fecha_inicio)

  const febInvalido = validarFormularioAsignacion(
    {
      user_id: 1,
      supervisor_id: 2,
      area_seleccion: '1',
      empresa: 'CASS',
      fecha_inicio: '2026-02-30'
    },
    { fechaMaxima: fechaMax }
  )
  assert.equal(febInvalido.valido, false)
  assert.ok(febInvalido.errores.fecha_inicio)

  const modoEditarSinUserNiSup = validarFormularioAsignacion(
    {
      area_seleccion: '1',
      empresa: 'CASS',
      fecha_inicio: '2026-06-01'
    },
    { modo: 'editar', fechaMaxima: fechaMax }
  )
  assert.equal(modoEditarSinUserNiSup.valido, true)
})

test('aviso de reasignación y detección de empresa y catálogo existentes', () => {
  assert.equal(obtenerAvisoReasignacion(null), '')
  assert.equal(obtenerAvisoReasignacion({ user_id: 5, supervisor_id: null }), '')

  const avisoReasig = obtenerAvisoReasignacion({
    user_id: 5,
    supervisor_id: 2,
    supervisor_nombre: 'Juan Herrera'
  })
  assert.equal(avisoReasig, 'Este pasante ya está asignado a Juan Herrera. Al guardar se reasignará')

  const empresas = [
    { id: 1, nombre: 'CASS' },
    { id: 2, nombre: 'Banco Agrícola' }
  ]
  assert.equal(obtenerAvisoEmpresaExistente('  cass ', empresas), 'Se usará la empresa existente: CASS')
  assert.equal(obtenerAvisoEmpresaExistente('Banco   Agrícola', empresas), 'Se usará la empresa existente: Banco Agrícola')
  assert.equal(obtenerAvisoEmpresaExistente('Nueva S.A.', empresas), '')

  const catalogo = [
    { id: 2, codigo: 'backend', nombre: 'Backend' },
    { id: 4, codigo: 'ux_ui', nombre: 'UX/UI' }
  ]
  const matchCat = buscarCoincidenciaCatalogo('  BaCkEnD ', catalogo)
  assert.equal(matchCat?.id, 2)
  assert.equal(buscarCoincidenciaCatalogo('Robótica', catalogo), null)
})

test('calcularSiguienteIndiceLista navega opciones con flechas de arriba y abajo', () => {
  assert.equal(calcularSiguienteIndiceLista(-1, 0, 'down'), -1)
  assert.equal(calcularSiguienteIndiceLista(-1, 3, 'down'), 0)
  assert.equal(calcularSiguienteIndiceLista(0, 3, 'down'), 1)
  assert.equal(calcularSiguienteIndiceLista(2, 3, 'down'), 0)
  assert.equal(calcularSiguienteIndiceLista(0, 3, 'up'), 2)
  assert.equal(calcularSiguienteIndiceLista(2, 3, 'up'), 1)
})

test('validarEncargadoNombre acepta títulos y nombres compuestos y rechaza valores inválidos', () => {
  for (const valido of ['Ing. Ana Ramírez', 'Lic. José-Luis Pérez', 'María López', 'Ñoño Güell', 'Ana M.']) {
    assert.equal(validarEncargadoNombre(valido), '', valido)
  }

  for (const invalido of ['...', '--', '123', '<b>Ana</b>', "O'Neill", 'Ana2', 'Ana..López', '-Ana']) {
    assert.match(validarEncargadoNombre(invalido), /solo admite letras/, invalido)
  }

  assert.equal(validarEncargadoNombre('   '), 'El encargado en la empresa es obligatorio.')
  assert.equal(validarEncargadoNombre('', { obligatorio: false }), '')
  assert.match(validarEncargadoNombre('a'.repeat(151)), /150/)
  assert.equal(validarEncargadoNombre('a'.repeat(150)), '')
  assert.equal(normalizarEncargadoNombre('  Ing.   Ana \t Ramírez '), 'Ing. Ana Ramírez')
})

test('al corregir, el encargado es opcional si no estaba registrado y obligatorio si ya existía', () => {
  const base = { area_seleccion: '1', empresa: 'CASS', fecha_inicio: '2026-06-01' }
  const fechaMaxima = '2027-12-10'

  const antiguoSinEncargado = validarFormularioAsignacion(
    { ...base, encargado_nombre: '' },
    { modo: 'editar', fechaMaxima, encargadoObligatorio: false }
  )
  assert.equal(antiguoSinEncargado.valido, true)

  const vaciarExistente = validarFormularioAsignacion(
    { ...base, encargado_nombre: '' },
    { modo: 'editar', fechaMaxima, encargadoObligatorio: true }
  )
  assert.equal(vaciarExistente.valido, false)
  assert.ok(vaciarExistente.errores.encargado_nombre)

  const invalidoAunqueOpcional = validarFormularioAsignacion(
    { ...base, encargado_nombre: '<b>Ana</b>' },
    { modo: 'editar', fechaMaxima, encargadoObligatorio: false }
  )
  assert.equal(invalidoAunqueOpcional.valido, false)
})
