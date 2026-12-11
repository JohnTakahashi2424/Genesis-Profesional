const PREFIJOS_PANEL = [
  '/pasante',
  '/estudiante',
  '/supervisor',
  '/vicedecano',
  '/panel-pasante',
  '/dashboard'
]

const RUTAS_AUTENTICADO_REDIRIGIR = new Set(['/login', '/registro', '/', ''])

const ROLES_ADMINISTRATIVOS = new Set(['supervisor', 'vice_decano'])
const ROLES_PERMITIDOS = new Set(['estudiante', 'pasante', 'supervisor', 'vice_decano'])

export const normalizarRolUsuario = (rol) => String(rol || '').trim().toLowerCase()

export const esRolAdministrativo = (rol) => ROLES_ADMINISTRATIVOS.has(normalizarRolUsuario(rol))

export const resolverRutaPorRol = (rol) => {
  const r = normalizarRolUsuario(rol)
  if (!r) return '/pasante'
  if (r === 'supervisor') return '/supervisor'
  if (r === 'vice_decano') return '/vicedecano'
  if (r === 'estudiante' || r === 'pasante') return '/pasante'
  return '/'
}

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
  { patrones: ['/estudiantes'], item: 'estudiantes' },
  { patrones: ['/progreso'], item: 'progreso' },
  { patrones: ['/asignaciones'], item: 'asignaciones' },
  { patrones: ['/portafolio'], item: 'portafolio' },
  { patrones: ['/reportes', '/reporte'], item: 'reportes' },
  { patrones: ['/historial'], item: 'historial' },
  { patrones: ['/ia'], item: 'ia' },
  { patrones: ['/configuracion'], item: 'configuracion' },
  { patrones: ['/notificaciones', '/notificacion'], item: 'notificaciones' },
  { patrones: ['/usuarios'], item: 'usuarios' },
  { patrones: ['/ayuda'], item: 'ayuda' },
  { patrones: ['/cv'], item: 'cv' }
]

const BASES_PANEL = ['/supervisor', '/vicedecano', '/estudiante', '/pasante', '/panel-pasante']

const crearEstadoPanel = (replacePath = null) => ({
  vistaActual: 'panel',
  mostrarLogin: false,
  mostrarRegistro: false,
  mostrarRecuperar: false,
  tabLandingActual: null,
  replacePath
})

const rutaCorrespondeARol = (path, rol) => {
  const rolNorm = normalizarRolUsuario(rol)
  if (!rolNorm) return true
  if (rolNorm === 'supervisor') return path.startsWith('/supervisor')
  if (rolNorm === 'vice_decano') return path.startsWith('/vicedecano')
  return !path.startsWith('/supervisor') && !path.startsWith('/vicedecano')
}

export const resolverEstadoRuta = (pathname, isAuthenticated, rolUsuario = null) => {
  const path = String(pathname || '').toLowerCase()
  const rolNorm = normalizarRolUsuario(rolUsuario)
  const rolValido = !rolNorm || ROLES_PERMITIDOS.has(rolNorm)
  const rutaDestinoRol = resolverRutaPorRol(rolUsuario)

  if (isAuthenticated && !rolValido) {
    return {
      vistaActual: 'landing',
      mostrarLogin: false,
      mostrarRegistro: false,
      mostrarRecuperar: false,
      tabLandingActual: 'inicio',
      replacePath: PREFIJOS_PANEL.some(prefijo => path.includes(prefijo)) ? '/' : null
    }
  }

  if (isAuthenticated && RUTAS_AUTENTICADO_REDIRIGIR.has(path)) {
    return crearEstadoPanel(path !== rutaDestinoRol ? rutaDestinoRol : null)
  }

  if (PREFIJOS_PANEL.some(prefijo => path.includes(prefijo))) {
    if (isAuthenticated && rolUsuario && !rutaCorrespondeARol(path, rolUsuario)) {
      return crearEstadoPanel(rutaDestinoRol)
    }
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
  const pathStr = String(path || '').trim().toLowerCase()
  const match = ITEMS_PANEL.find(entry => entry.patrones.some(p => pathStr.includes(p)))
  return match ? match.item : 'inicio'
}

export const extraerPasanteIdDeRuta = (path) => {
  const pathStr = String(path || '').trim().toLowerCase()
  const match = pathStr.match(/^\/(?:supervisor|vicedecano)\/estudiantes\/(\d+)\/?$/)
  return match ? Number(match[1]) : null
}

export const resolverBasePathPanel = (currentPath) => {
  const pathStr = String(currentPath || '').trim().toLowerCase()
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
