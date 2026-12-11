import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  MAX_BYTES_FOTO_PERFIL,
  validarArchivoFotoPerfil,
  esUrlFotoProtegida
} from '../../src/utils/fotoPerfil.js'

describe('fotoPerfil helpers (FASE 4)', () => {
  it('valida formatos JPG, PNG y WEBP hasta 2 MB y rechaza SVG o archivos grandes', () => {
    assert.equal(validarArchivoFotoPerfil(null).valido, false)

    assert.equal(
      validarArchivoFotoPerfil({ name: 'avatar.jpg', type: 'image/jpeg', size: 1024 }).valido,
      true
    )
    assert.equal(
      validarArchivoFotoPerfil({ name: 'avatar.png', type: 'image/png', size: 2048 }).valido,
      true
    )
    assert.equal(
      validarArchivoFotoPerfil({ name: 'avatar.webp', type: 'image/webp', size: 5000 }).valido,
      true
    )

    const svgPorMime = validarArchivoFotoPerfil({ name: 'hack.png', type: 'image/svg+xml', size: 120 })
    assert.equal(svgPorMime.valido, false)
    assert.match(svgPorMime.mensaje, /SVG/i)

    const svgPorExt = validarArchivoFotoPerfil({ name: 'hack.svg', type: '', size: 120 })
    assert.equal(svgPorExt.valido, false)

    const pdf = validarArchivoFotoPerfil({ name: 'doc.pdf', type: 'application/pdf', size: 500 })
    assert.equal(pdf.valido, false)

    const pesada = validarArchivoFotoPerfil({
      name: 'grande.jpg',
      type: 'image/jpeg',
      size: MAX_BYTES_FOTO_PERFIL + 1
    })
    assert.equal(pesada.valido, false)
    assert.match(pesada.mensaje, /2 MB/)
  })

  it('reconoce únicamente rutas protegidas /api/perfil/foto/', () => {
    assert.equal(esUrlFotoProtegida('/api/perfil/foto/14?v=abc123'), true)
    assert.equal(esUrlFotoProtegida('data:image/webp;base64,AAA'), false)
    assert.equal(esUrlFotoProtegida('/api/storage/cvs/foto.jpg'), false)
    assert.equal(esUrlFotoProtegida(null), false)
  })
})
