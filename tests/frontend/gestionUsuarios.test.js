import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {
  obtenerEtiquetaRolUsuario,
  validarCambioEstadoUsuario,
  validarFormularioPersonal
} from '../../src/utils/gestionUsuarios.js'
import { mapPathToItem } from '../../src/utils/routing.js'

test('obtenerEtiquetaRolUsuario mapea los 3 roles permitidos y fallback', () => {
  assert.equal(obtenerEtiquetaRolUsuario('estudiante'), 'Pasante')
  assert.equal(obtenerEtiquetaRolUsuario('supervisor'), 'Supervisor')
  assert.equal(obtenerEtiquetaRolUsuario('vice_decano'), 'Vicedecano')
  assert.equal(obtenerEtiquetaRolUsuario('otro'), 'Sin rol')
})

test('validarCambioEstadoUsuario exige motivo obligatorio al desactivar y tope 255', () => {
  const sinMotivo = validarCambioEstadoUsuario({ estado: 'inactivo', motivo: '   ' })
  assert.equal(sinMotivo.valido, false)
  assert.ok(sinMotivo.errores.motivo)

  const largo = validarCambioEstadoUsuario({ estado: 'inactivo', motivo: 'a'.repeat(256) })
  assert.equal(largo.valido, false)
  assert.ok(largo.errores.motivo)

  const activarSinMotivo = validarCambioEstadoUsuario({ estado: 'activo', motivo: '' })
  assert.equal(activarSinMotivo.valido, true)
})

test('validarFormularioPersonal valida correo @ugb.edu.sv en minúsculas, rol y longitudes', () => {
  const invalido = validarFormularioPersonal({
    nombres: '',
    apellidos: 'Lopez',
    correo: 'Mayus@gmail.com',
    rol: 'admin',
    titulo: 'X'.repeat(21)
  })
  assert.equal(invalido.valido, false)
  assert.ok(invalido.errores.nombres)
  assert.ok(invalido.errores.correo)
  assert.ok(invalido.errores.rol)
  assert.ok(invalido.errores.titulo)

  const valido = validarFormularioPersonal({
    nombres: 'Elena',
    apellidos: 'Ramirez',
    correo: 'elena.ramirez@ugb.edu.sv',
    rol: 'supervisor',
    estado: 'activo',
    titulo: 'Ing.',
    facultad: 'Ingeniería'
  })
  assert.equal(valido.valido, true)
  assert.equal(valido.payload.correo, 'elena.ramirez@ugb.edu.sv')
})

test('routing y menú del vicedecano integran Usuarios en /usuarios después de Asignar pasantes', () => {
  assert.equal(mapPathToItem('/vicedecano/usuarios'), 'usuarios')

  const raiz = process.cwd()
  const supSrc = fs.readFileSync(path.join(raiz, 'src/components/SupervisorPanel.vue'), 'utf8')
  const usuariosSrc = fs.readFileSync(path.join(raiz, 'src/components/VicedecanoUsuarios.vue'), 'utf8')

  const idxAsignar = supSrc.indexOf("navegarA('asignaciones')")
  const idxUsuarios = supSrc.indexOf("navegarA('usuarios')")
  const idxAyuda = supSrc.indexOf("abrirAyuda('')")
  assert.ok(idxAsignar > 0 && idxUsuarios > idxAsignar && idxAyuda > idxUsuarios)
  assert.equal(usuariosSrc.includes('role="tablist"'), true)
  assert.equal(usuariosSrc.includes('aria-describedby'), true)
})
