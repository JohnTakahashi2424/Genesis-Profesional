<script setup>
import { ref, computed, onMounted, defineAsyncComponent, h } from 'vue'
import LandingPage from './components/LandingPage.vue'
import CargandoVista from './components/common/CargandoVista.vue'

// Paneles y modales en chunks aparte: la landing no descarga su código.
// Mientras llega el chunk se muestra CargandoVista para no dejar la pantalla en blanco.
const cargaAsincrona = (loader, variante) => defineAsyncComponent({
  loader,
  loadingComponent: () => h(CargandoVista, { variante }),
  delay: 150
})

const RegistroModal = cargaAsincrona(() => import('./components/RegistroModal.vue'), 'modal')
const LoginModal = cargaAsincrona(() => import('./components/LoginModal.vue'), 'modal')
const RecuperarPasswordModal = cargaAsincrona(() => import('./components/RecuperarPasswordModal.vue'), 'modal')
const PasantePanel = cargaAsincrona(() => import('./components/PasantePanel.vue'), 'panel')
const SupervisorPanel = cargaAsincrona(() => import('./components/SupervisorPanel.vue'), 'panel')
import authService from './services/authService'
import inactivityService from './services/inactivityService'
import { authStorage } from './utils/storage'
import { consumirAvisoSesion } from './utils/authSession'
import { esRolAdministrativo, resolverEstadoRuta, resolverRutaPorRol } from './utils/routing'
import { navegarHistorial } from './utils/navegacion'

const vistaActual = ref('landing')
const tabLandingActual = ref('inicio')
const mostrarRegistro = ref(false)
const mostrarLogin = ref(false)
const mostrarRecuperar = ref(false)
const origenRegistro = ref('landing') // 'landing' | 'login'
const rolUsuario = ref(authStorage.getUser()?.rol || '')
const avisoSesion = ref('')
const esUsuarioAdministrativo = computed(() => esRolAdministrativo(rolUsuario.value))

const sincronizarRuta = () => {
  const autenticado = authService.isAuthenticated()
  rolUsuario.value = autenticado ? (authStorage.getUser()?.rol || '') : ''
  const estado = resolverEstadoRuta(window.location.pathname, autenticado, rolUsuario.value)
  vistaActual.value = estado.vistaActual
  mostrarLogin.value = estado.mostrarLogin
  mostrarRegistro.value = estado.mostrarRegistro
  mostrarRecuperar.value = estado.mostrarRecuperar
  if (estado.tabLandingActual) {
    tabLandingActual.value = estado.tabLandingActual
  }
  if (estado.replacePath) {
    navegarHistorial(estado.replacePath, { vista: 'panel' }, { reemplazar: true })
  }
}

onMounted(() => {
  avisoSesion.value = consumirAvisoSesion()
  sincronizarRuta()
  window.addEventListener('popstate', sincronizarRuta)
  if (authService.isAuthenticated()) {
    inactivityService.iniciar(() => handleLogout())
  }
})

const handleLogin = () => {
  if (authService.isAuthenticated()) {
    rolUsuario.value = authStorage.getUser()?.rol || ''
    vistaActual.value = 'panel'
    cerrarModales()
    const rutaRol = resolverRutaPorRol(rolUsuario.value)
    if (window.location.pathname !== rutaRol) {
      navegarHistorial(rutaRol, { vista: 'panel' })
    }
    return
  }
  mostrarRegistro.value = false
  mostrarRecuperar.value = false
  mostrarLogin.value = true
  if (window.location.pathname !== '/login') {
    navegarHistorial('/login', { modal: 'login' })
  }
}

const handleRegistro = (origen = 'landing') => {
  origenRegistro.value = origen
  mostrarLogin.value = false
  mostrarRecuperar.value = false
  mostrarRegistro.value = true
  if (window.location.pathname !== '/registro') {
    navegarHistorial('/registro', { modal: 'registro' })
  }
}

const handleRecuperar = () => {
  mostrarLogin.value = false
  mostrarRegistro.value = false
  mostrarRecuperar.value = true
  if (window.location.pathname !== '/recuperar') {
    navegarHistorial('/recuperar', { modal: 'recuperar' })
  }
}

const cerrarModales = () => {
  mostrarRegistro.value = false
  mostrarLogin.value = false
  mostrarRecuperar.value = false
  const rutasModal = ['/login', '/registro', '/recuperar', '/recuperar-password', '/olvide-contrasena']
  if (rutasModal.includes(window.location.pathname)) {
    const baseTarget = tabLandingActual.value === 'inicio' ? '/' : `/${tabLandingActual.value}`
    navegarHistorial(baseTarget, {})
  }
}

const handleCambioTabLanding = (tab) => {
  tabLandingActual.value = tab
  const targetPath = tab === 'inicio' ? '/' : `/${tab}`
  if (window.location.pathname !== targetPath && !mostrarLogin.value && !mostrarRegistro.value && !mostrarRecuperar.value) {
    navegarHistorial(targetPath, { tab })
  }
}

const handleRegistroExitoso = (respuesta) => {
  // Registro completado
}

const handleLoginExitoso = (respuesta) => {
  // Login completado
  rolUsuario.value = respuesta?.usuario?.rol || authStorage.getUser()?.rol || ''
  cerrarModales()
  vistaActual.value = 'panel'
  const rutaPorDefecto = resolverRutaPorRol(rolUsuario.value)
  let rutaDestino = rutaPorDefecto
  if (respuesta?.redireccion && typeof respuesta.redireccion === 'string') {
    rutaDestino = respuesta.redireccion.replace('/dashboard', '')
    if (!rutaDestino.startsWith('/')) rutaDestino = '/' + rutaDestino
    if (rutaDestino === '') rutaDestino = rutaPorDefecto
  }
  if (window.location.pathname !== rutaDestino) {
    navegarHistorial(rutaDestino, { vista: 'panel' })
  }
  inactivityService.iniciar(() => handleLogout())
}

const handleLogout = async () => {
  inactivityService.detener()
  await authService.logout()
  rolUsuario.value = ''
  vistaActual.value = 'landing'
  tabLandingActual.value = 'inicio'
  cerrarModales()
  if (window.location.pathname !== '/') {
    navegarHistorial('/', {})
  }
}
</script>

<template>
  <div class="relative min-h-screen">
    <div
      v-if="avisoSesion"
      role="alert"
      class="fixed top-4 left-1/2 -translate-x-1/2 z-50 max-w-md w-[92%] bg-rose-50 border border-rose-300 text-rose-800 px-4 py-3 rounded-xl shadow-lg text-xs sm:text-sm flex items-center justify-between gap-3"
    >
      <span class="font-medium">{{ avisoSesion }}</span>
      <button
        type="button"
        @click="avisoSesion = ''"
        class="text-rose-600 hover:text-rose-900 font-bold cursor-pointer shrink-0"
      >
        ✕
      </button>
    </div>

    <!-- Vista Panel Supervisor / Vicedecano -->
    <SupervisorPanel
      v-if="vistaActual === 'panel' && esUsuarioAdministrativo"
      :rol-usuario="rolUsuario"
      @logout="handleLogout"
    />

    <!-- Vista Panel Pasante -->
    <PasantePanel
      v-else-if="vistaActual === 'panel'"
      @logout="handleLogout"
    />

    <!-- Vista Landing Page -->
    <template v-else>
      <LandingPage 
        :ocultar-navbar="mostrarLogin || mostrarRegistro || mostrarRecuperar"
        :tab-actual="tabLandingActual"
        @login="handleLogin" 
        @registro="handleRegistro"
        @cambiar-tab="handleCambioTabLanding" 
      />

      <!-- Modal de Registro -->
      <RegistroModal 
        v-if="mostrarRegistro"
        :origen="origenRegistro"
        @close="cerrarModales"
        @abrir-login="handleLogin"
        @registro-exitoso="handleRegistroExitoso"
      />

      <!-- Modal de Login -->
      <LoginModal
        v-if="mostrarLogin"
        @close="cerrarModales"
        @abrir-registro="handleRegistro('login')"
        @olvide-contrasena="handleRecuperar"
        @login-exitoso="handleLoginExitoso"
      />

      <!-- Modal de Recuperación de Contraseña -->
      <RecuperarPasswordModal
        v-if="mostrarRecuperar"
        @close="cerrarModales"
        @volver-login="handleLogin"
      />
    </template>
  </div>
</template>

