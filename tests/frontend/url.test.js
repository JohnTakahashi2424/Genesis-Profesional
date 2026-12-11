import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  sanitizarUrlSegura,
  normalizarUrlFoto,
  abrirUrlSegura,
  descargarUrlSegura
} from '../../src/utils/url.js'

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

  it('abrirUrlSegura y descargarUrlSegura usan enlaces aislados sin window.open y bloquean URLs inseguras', () => {
    const winPrev = globalThis.window
    const docPrev = globalThis.document
    const eventos = []
    let windowOpenLlamado = false

    const crearEntornoMock = () => {
      globalThis.window = {
        location: { origin: 'https://app.ugb.edu.sv' },
        open: () => { windowOpenLlamado = true }
      }
      globalThis.document = {
        body: {
          appendChild: (el) => {
            eventos.push({ accion: 'append', el })
            return el
          }
        },
        createElement: (tag) => {
          const attrs = {}
          const el = {
            tag,
            style: {},
            setAttribute: (k, v) => { attrs[k] = v },
            getAttribute: (k) => attrs[k],
            click: () => { eventos.push({ accion: 'click', el, attrs }) },
            remove: () => { eventos.push({ accion: 'remove', el }) }
          }
          return el
        }
      }
    }

    crearEntornoMock()
    try {
      assert.equal(abrirUrlSegura('javascript:alert(1)'), false)
      assert.equal(descargarUrlSegura('//evil.example/a.pdf'), false)
      assert.equal(eventos.length, 0)

      assert.equal(abrirUrlSegura('github.com/ugb', { defaultHttps: true }), true)
      const clickExterno = eventos.find((e) => e.accion === 'click')
      assert.equal(clickExterno.el.href, 'https://github.com/ugb')
      assert.equal(clickExterno.el.target, '_blank')
      assert.equal(clickExterno.el.rel, 'noopener noreferrer')

      eventos.length = 0
      assert.equal(descargarUrlSegura('/storage/cvs/cv.pdf', 'mi-cv.pdf', { normalizarStorage: true }), true)
      const clickMismoOrigen = eventos.find((e) => e.accion === 'click')
      assert.equal(clickMismoOrigen.el.href, 'https://app.ugb.edu.sv/api/storage/cvs/cv.pdf')
      assert.equal(clickMismoOrigen.attrs.download, 'mi-cv.pdf')
      assert.equal(clickMismoOrigen.el.rel, 'noopener noreferrer')
      assert.equal(clickMismoOrigen.el.target, undefined)

      eventos.length = 0
      assert.equal(descargarUrlSegura('https://cdn.otro.org/archivo.pdf', 'a.pdf'), true)
      const clickOtroOrigen = eventos.find((e) => e.accion === 'click')
      assert.equal(clickOtroOrigen.el.href, 'https://cdn.otro.org/archivo.pdf')
      assert.equal(clickOtroOrigen.el.target, '_blank')
      assert.equal(clickOtroOrigen.el.rel, 'noopener noreferrer')

      assert.equal(windowOpenLlamado, false)
    } finally {
      globalThis.window = winPrev
      globalThis.document = docPrev
    }
  })
})
