import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { construirPerfilInicial } from '../../src/utils/perfil.js'
import { normalizarUrlFoto } from '../../src/utils/url.js'

describe('perfil helpers (PerfilModulo.vue)', () => {
  it('construye perfil inicial normalizando foto y nombre completo', () => {
    const perfil = construirPerfilInicial({
      nombres: 'Carlos',
      apellidos: 'Lopez',
      correo: 'carlos@ugb.edu.sv',
      carrera: 'Ingeniería en Sistemas',
      foto: '/storage/cvs/foto.jpg'
    }, normalizarUrlFoto)

    assert.equal(perfil.nombre, 'Carlos Lopez')
    assert.equal(perfil.fotoUrl, '/api/storage/cvs/foto.jpg')
    assert.equal(perfil.educacion, 'Estudiante de Ingeniería en Sistemas')
    assert.equal(perfil.email, 'carlos@ugb.edu.sv')

    const vacio = construirPerfilInicial(null, normalizarUrlFoto)
    assert.equal(vacio.nombre, 'Estudiante Pasante')
    assert.equal(vacio.fotoUrl, '')
  })
})
