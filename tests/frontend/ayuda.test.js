import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {
  agruparArticulosPorSeccion,
  calcularIndiceAcordeon,
  obtenerEtiquetaSeccionAyuda,
  resolverSeccionAyudaDesdePanel
} from '../../src/utils/ayuda.js'
import { mapPathToItem, resolverNavegacionPanel } from '../../src/utils/routing.js'

test('agruparArticulosPorSeccion agrupa preservando el orden y traduce etiquetas reales', () => {
  const entrada = [
    { id: 1, seccion: 'inicio', titulo: 'Login', contenido: 'Pasos...' },
    { id: 2, seccion: 'perfil', titulo: 'CV', contenido: 'Pasos CV' },
    { id: 3, seccion: 'perfil', titulo: 'Portafolio', contenido: 'Pasos Portafolio' }
  ]

  const grupos = agruparArticulosPorSeccion(entrada)
  assert.equal(grupos.length, 2)
  assert.equal(grupos[0].seccion, 'inicio')
  assert.equal(grupos[0].etiqueta, 'Inicio del portal')
  assert.equal(grupos[1].seccion, 'perfil')
  assert.equal(grupos[1].etiqueta, 'Mi perfil, CV y portafolio')
  assert.equal(grupos[1].articulos.length, 2)
  assert.equal(obtenerEtiquetaSeccionAyuda('desconocida'), 'Guía general')
})

test('resolverSeccionAyudaDesdePanel mapea pantallas de pasante y supervision correctamente', () => {
  assert.equal(resolverSeccionAyudaDesdePanel('inicio'), 'inicio')
  assert.equal(resolverSeccionAyudaDesdePanel('cv'), 'perfil')
  assert.equal(resolverSeccionAyudaDesdePanel('portafolio'), 'perfil')
  assert.equal(resolverSeccionAyudaDesdePanel('reportes'), 'reportes')
  assert.equal(resolverSeccionAyudaDesdePanel('historial'), 'historial')

  assert.equal(resolverSeccionAyudaDesdePanel('inicio', { esSupervision: true }), 'panel')
  assert.equal(resolverSeccionAyudaDesdePanel('estudiantes', { esSupervision: true }), 'estudiantes')
  assert.equal(
    resolverSeccionAyudaDesdePanel('estudiantes', { esSupervision: true, pasanteExpedienteId: 42 }),
    'expediente'
  )
  assert.equal(resolverSeccionAyudaDesdePanel('asignaciones', { esSupervision: true }), 'asignar')
})

test('calcularIndiceAcordeon soporta ArrowDown, ArrowUp, Home y End en teclado', () => {
  assert.equal(calcularIndiceAcordeon(0, 4, 'ArrowDown'), 1)
  assert.equal(calcularIndiceAcordeon(3, 4, 'ArrowDown'), 0)
  assert.equal(calcularIndiceAcordeon(0, 4, 'ArrowUp'), 3)
  assert.equal(calcularIndiceAcordeon(2, 4, 'Home'), 0)
  assert.equal(calcularIndiceAcordeon(1, 4, 'End'), 3)
  assert.equal(calcularIndiceAcordeon(0, 0, 'ArrowDown'), -1)
})

test('routing mapea /ayuda en pasante, supervisor y vicedecano sin alterar rutas previas', () => {
  assert.equal(mapPathToItem('/pasante/ayuda'), 'ayuda')
  assert.equal(mapPathToItem('/supervisor/ayuda'), 'ayuda')
  assert.equal(mapPathToItem('/vicedecano/ayuda'), 'ayuda')

  const nav = resolverNavegacionPanel({ item: 'ayuda', currentPath: '/supervisor/estudiantes' })
  assert.equal(nav.itemActivo, 'ayuda')
  assert.equal(nav.targetPath, '/supervisor/ayuda')
})

test('AyudaModulo se importa de forma dinámica en paneles y no usa v-html', () => {
  const raiz = process.cwd()
  const ayudaSrc = fs.readFileSync(path.join(raiz, 'src/components/AyudaModulo.vue'), 'utf8')
  const pasanteSrc = fs.readFileSync(path.join(raiz, 'src/components/PasantePanel.vue'), 'utf8')
  const supervisorSrc = fs.readFileSync(path.join(raiz, 'src/components/SupervisorPanel.vue'), 'utf8')

  assert.equal(/v-html\s*=/.test(ayudaSrc), false)
  assert.equal(ayudaSrc.includes('v-html'), false)
  assert.equal(ayudaSrc.includes('aria-expanded'), true)
  assert.equal(pasanteSrc.includes("defineAsyncComponent(() => import('./AyudaModulo.vue'))"), true)
  assert.equal(supervisorSrc.includes("defineAsyncComponent(() => import('./AyudaModulo.vue'))"), true)

  const ayudaPubSrc = fs.readFileSync(path.join(raiz, 'src/components/common/AyudaPublicaPanel.vue'), 'utf8')
  const loginSrc = fs.readFileSync(path.join(raiz, 'src/components/LoginModal.vue'), 'utf8')
  const registroSrc = fs.readFileSync(path.join(raiz, 'src/components/RegistroModal.vue'), 'utf8')

  assert.equal(ayudaPubSrc.includes('¿Te fue útil?'), false)
  assert.equal(ayudaPubSrc.includes('/api/ayuda/publica'), true)
  assert.equal(ayudaPubSrc.includes('Volver al formulario'), true)
  assert.equal(ayudaPubSrc.includes('aria-expanded'), true)
  assert.equal(ayudaPubSrc.includes('v-html'), false)
  assert.equal(loginSrc.includes('¿Necesitas ayuda?'), true)
  assert.equal(registroSrc.includes('¿Necesitas ayuda?'), true)
})
