import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { sanitizarUrlSegura, normalizarUrlFoto } from '../../src/utils/url.js'

describe('sanitizarUrlSegura y normalizarUrlFoto (CWE-79)', () => {
  const payloadsPeligrosos = [
    'javascript:alert(1)',
    'JavaScript:alert(1)',
    'JAVASCRIPT:alert(1)',
    ' javascript:alert(1)',
    'jav\tascript:alert(1)',
    'java\nscript:alert(1)',
    'java\rscript:alert(1)',
    'java script:alert(1)',
    'vbscript:msgbox(1)',
    'data:text/html,<script>alert(1)</script>',
    'data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9ImFsZXJ0KDEpIj48L3N2Zz4=',
    '//evil.com/phish',
    '/\\evil.com/phish',
    '\\evil.com/phish',
    'http:javascript:alert(1)'
  ]

  for (const payload of payloadsPeligrosos) {
    it(`rechaza payload peligroso en href y src: ${JSON.stringify(payload)}`, () => {
      assert.equal(sanitizarUrlSegura(payload), '')
      assert.equal(sanitizarUrlSegura(payload, { defaultHttps: true }), '')
      assert.equal(sanitizarUrlSegura(payload, { normalizarStorage: true }), '')
      assert.equal(normalizarUrlFoto(payload), '')
    })
  }

  it('permite dominios sin esquema solo cuando defaultHttps esta activo', () => {
    assert.equal(sanitizarUrlSegura('github.com/x', { defaultHttps: true }), 'https://github.com/x')
    assert.equal(sanitizarUrlSegura('github.com/x'), '')
  })

  it('permite rutas relativas seguras de almacenamiento y URLs https validas', () => {
    assert.equal(sanitizarUrlSegura('/api/storage/cvs/1/cv.pdf'), '/api/storage/cvs/1/cv.pdf')
    assert.equal(sanitizarUrlSegura('/storage/cvs/1/cv.pdf', { normalizarStorage: true }), '/api/storage/cvs/1/cv.pdf')
    assert.equal(sanitizarUrlSegura('storage/cvs/1/cv.pdf', { normalizarStorage: true }), '/api/storage/cvs/1/cv.pdf')
    assert.equal(sanitizarUrlSegura('https://portafolio.ejemplo.com/demo'), 'https://portafolio.ejemplo.com/demo')
  })

  it('permite data:image/png;base64 valido solo para <img> (normalizarUrlFoto) y no para enlaces', () => {
    const pngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='
    assert.equal(sanitizarUrlSegura(pngBase64), '')
    assert.equal(sanitizarUrlSegura(pngBase64, { normalizarStorage: true }), '')
    assert.equal(normalizarUrlFoto(pngBase64), pngBase64)
  })

  it('descarta rutas legacy cv_fotos que ya no existen', () => {
    assert.equal(normalizarUrlFoto('cv_fotos/12/foto_123.png'), '')
    assert.equal(sanitizarUrlSegura('cv_fotos/12/foto_123.png', { normalizarStorage: true }), '')
  })

  it('normalizarUrlFoto bloquea entradas peligrosas tipicas de :src (svg inline, //evil, javascript:) y normaliza evidencias validas', () => {
    assert.equal(normalizarUrlFoto('data:image/svg+xml,<svg onload=alert(1)></svg>'), '')
    assert.equal(normalizarUrlFoto('data:image/svg+xml;utf8,%3Csvg%3E%3C/svg%3E'), '')
    assert.equal(normalizarUrlFoto('//evil.example/tracker.png'), '')
    assert.equal(normalizarUrlFoto('javascript:alert(document.domain)'), '')
    assert.equal(normalizarUrlFoto(' javascript:alert(1)'), '')
    assert.equal(normalizarUrlFoto('storage/reportes/evidencias/foto1.png'), '/api/storage/reportes/evidencias/foto1.png')
    assert.equal(normalizarUrlFoto('/storage/reportes/evidencias/foto1.png'), '/api/storage/reportes/evidencias/foto1.png')
    assert.equal(normalizarUrlFoto('https://cdn.ejemplo.com/evidencia.webp'), 'https://cdn.ejemplo.com/evidencia.webp')
  })
})
