const PREFIJOS_PANEL = [
  '/pasante',
  '/estudiante',
  '/supervisor',
  '/vicedecano',
  '/panel-pasante',
  '/dashboard'
]

const RUTAS_AUTENTICADO_REDIRIGIR = new Set(['/login', '/registro', '/', ''])

const RUTAS_MODALES = {
  '/login': { mostrarLogin: true, mostrarRegistro: false, mostrarRecuperar: false },
  '/registro': { mostrarLogin: false, mostrarRegistro: true, mostrarRecuperar: false },
  '/recuperar': { mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: true },
  '/recuperar-password': { mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: true },
  '/olvide-contrasena': { mostrarLogin: false, mostrarRegistro: false, mostrarRecuperar: true }
}

const TABS_LANDING = ['/empresas', '/areas', '/requisitos', '/alcance']

const ITEMS_PANEL = [
  { patrones: ['/perfil'], item: 'perfil' },
  { patrones: ['/portafolio'], item: 'portafolio' },
  { patrones: ['/reportes', '/reporte'], item: 'reportes' },
  { patrones: ['/historial'], item: 'historial' },
  { patrones: ['/ia'], item: 'ia' },
  { patrones: ['/configuracion'], item: 'configuracion' },
  { patrones: ['/notificaciones', '/notificacion'], item: 'notificaciones' },
  { patrones: ['/cv'], item: 'cv' }
]

const BASES_PANEL = ['/estudiante', '/pasante', '/panel-pasante']

const crearEstadoPanel = (replacePath = null) => ({
  vistaActual: 'panel',
  mostrarLogin: false,
  mostrarRegistro: false,
  mostrarRecuperar: false,
  tabLandingActual: null,
  replacePath
})

export const resolverEstadoRuta = (pathname, isAuthenticated) => {
  const path = String(pathname || '').toLowerCase()

  if (isAuthenticated && RUTAS_AUTENTICADO_REDIRIGIR.has(path)) {
    return crearEstadoPanel(pathname !== '/pasante' ? '/pasante' : null)
  }

  if (PREFIJOS_PANEL.some(prefijo => path.includes(prefijo))) {
    return crearEstadoPanel()
  }

  const modal = RUTAS_MODALES[path]
  if (modal) {
    return { vistaActual: 'landing', ...modal, tabLandingActual: null, replacePath: null }
  }

  const tabMatch = TABS_LANDING.find(tab => path.includes(tab))
  return {
    vistaActual: 'landing',
    mostrarLogin: false,
    mostrarRegistro: false,
    mostrarRecuperar: false,
    tabLandingActual: tabMatch ? tabMatch.slice(1) : 'inicio',
    replacePath: null
  }
}

export const mapPathToItem = (path) => {
  const pathStr = String(path || '')
  const match = ITEMS_PANEL.find(entry => entry.patrones.some(p => pathStr.includes(p)))
  return match ? match.item : 'inicio'
}

export const resolverBasePathPanel = (currentPath) => {
  const pathStr = String(currentPath || '')
  return BASES_PANEL.find(base => pathStr.includes(base)) || '/pasante'
}

const crearSubvistaReportes = (vista, { informeFinalId = null, detalleId = null, consumirCrear = false } = {}) => ({
  reportesVistaInicial: vista,
  reportesInformeFinalId: informeFinalId,
  reportesDetalleId: detalleId,
  consumirCrearInformeFinal: consumirCrear
})

const esCrearInforme = (subvista, crearInformeFlag) => {
  return subvista === 'informe_final' || crearInformeFlag === 'true'
}

const esVerInformeDetalle = (subvista, verInformeFlag) => {
  return subvista === 'informe_final_detalle' || verInformeFlag === 'true'
}

const resolverIdDetalleReporte = (targetId, verReporteId) => {
  return targetId || verReporteId || null
}

const resolverSubvistaReportes = ({ subvista, targetId, crearInformeFlag, verInformeFlag, verInformeId, verReporteId }) => {
  if (esCrearInforme(subvista, crearInformeFlag)) {
    return crearSubvistaReportes('informe_final', { consumirCrear: true })
  }
  if (esVerInformeDetalle(subvista, verInformeFlag)) {
    return crearSubvistaReportes('informe_final_detalle', { informeFinalId: targetId || verInformeId || null })
  }
  const detalleId = resolverIdDetalleReporte(targetId, verReporteId)
  if (subvista === 'detalle' || detalleId) {
    return crearSubvistaReportes('detalle', { detalleId })
  }
  return crearSubvistaReportes('tabla')
}

export const resolverNavegacionPanel = ({ item, subvista = null, targetId = null, currentPath = '', flagsStorage = {} }) => {
  const estadoReportes = item === 'reportes'
    ? resolverSubvistaReportes({ subvista, targetId, ...flagsStorage })
    : crearSubvistaReportes('tabla')

  const basePath = resolverBasePathPanel(currentPath)
  const targetPath = item === 'inicio' ? basePath : basePath + '/' + item

  return {
    itemActivo: item,
    ...estadoReportes,
    targetPath
  }
}
