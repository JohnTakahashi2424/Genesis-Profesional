import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  resolverEstadoRuta,
  mapPathToItem,
  resolverBasePathPanel,
  resolverNavegacionPanel
} from '../../src/utils/routing.js'

describe('routing helpers (App.vue y PasantePanel.vue)', () => {
  it('redirige usuarios autenticados desde /, /login y /registro al panel', () => {
    const res = resolverEstadoRuta('/login', true)
    assert.equal(res.vistaActual, 'panel')
    assert.equal(res.replacePath, '/pasante')
    assert.equal(res.mostrarLogin, false)

    const yaEnPanel = resolverEstadoRuta('/pasante', true)
    assert.equal(yaEnPanel.vistaActual, 'panel')
    assert.equal(yaEnPanel.replacePath, null)
  })

  it('resuelve rutas de modales y tabs de landing cuando no esta autenticado con mostrarRegistro en false', () => {
    for (const ruta of ['/recuperar', '/recuperar-password', '/olvide-contrasena', '/RECUPERAR']) {
      assert.deepEqual(resolverEstadoRuta(ruta, false), {
        vistaActual: 'landing',
        mostrarLogin: false,
        mostrarRegistro: false,
        mostrarRecuperar: true,
        tabLandingActual: null,
        replacePath: null
      })
    }

    assert.equal(resolverEstadoRuta('/requisitos', false).tabLandingActual, 'requisitos')
    assert.equal(resolverEstadoRuta('/', false).tabLandingActual, 'inicio')
    assert.equal(resolverEstadoRuta('/dashboard', false).vistaActual, 'panel')
  })

  it('tabla de equivalencia (>=12 casos) de resolverEstadoRuta respecto a App.vue HEAD', () => {
    const casos = [
      ['/', true, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: '/pasante' }],
      ['', true, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: '/pasante' }],
      ['/LOGIN', true, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: '/pasante' }],
      ['/registro', true, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: '/pasante' }],
      ['/pasante', true, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/ESTUDIANTE/reportes', false, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/supervisor', false, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/vicedecano', false, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/panel-pasante', false, { vistaActual: 'panel', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/login', false, { vistaActual: 'landing', mostrarLogin: true, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/registro', false, { vistaActual: 'landing', mostrarLogin: false, mostrarRegistro: true, mostrarRecuperar: false, tabLandingActual: null, replacePath: null }],
      ['/empresas', true, { vistaActual: 'landing', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: 'empresas', replacePath: null }],
      ['/areas', false, { vistaActual: 'landing', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: 'areas', replacePath: null }],
      ['/alcance', false, { vistaActual: 'landing', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: 'alcance', replacePath: null }],
      ['', false, { vistaActual: 'landing', mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: false, tabLandingActual: 'inicio', replacePath: null }]
    ]

    for (const [pathname, auth, esperado] of casos) {
      assert.deepEqual(resolverEstadoRuta(pathname, auth), esperado)
    }
  })

  it('mapea paths de panel y navegacion interna de reportes e informe final', () => {
    assert.equal(mapPathToItem('/pasante/notificaciones'), 'notificaciones')
    assert.equal(mapPathToItem('/estudiante/cv'), 'cv')
    assert.equal(mapPathToItem('/pasante'), 'inicio')
    assert.equal(resolverBasePathPanel('/estudiante/reportes'), '/estudiante')
    assert.equal(resolverBasePathPanel('/otro'), '/pasante')

    const crearInf = resolverNavegacionPanel({
      item: 'reportes',
      currentPath: '/pasante',
      flagsStorage: { crearInformeFlag: 'true' }
    })
    assert.equal(crearInf.reportesVistaInicial, 'informe_final')
    assert.equal(crearInf.consumirCrearInformeFinal, true)
    assert.equal(crearInf.targetPath, '/pasante/reportes')

    const detalleRep = resolverNavegacionPanel({
      item: 'reportes',
      subvista: 'detalle',
      targetId: '42',
      currentPath: '/estudiante/inicio'
    })
    assert.equal(detalleRep.reportesVistaInicial, 'detalle')
    assert.equal(detalleRep.reportesDetalleId, '42')
    assert.equal(detalleRep.targetPath, '/estudiante/reportes')
  })
})
