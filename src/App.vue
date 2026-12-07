<script setup>
import { ref, onMounted } from 'vue'
import LandingPage from './components/LandingPage.vue'
import RegistroModal from './components/RegistroModal.vue'
import LoginModal from './components/LoginModal.vue'
import RecuperarPasswordModal from './components/RecuperarPasswordModal.vue'
import PasantePanel from './components/PasantePanel.vue'
import authService from './services/authService'
import inactivityService from './services/inactivityService'
import { resolverEstadoRuta } from './utils/routing'
import { navegarHistorial } from './utils/navegacion'

const vistaActual = ref('landing')
const tabLandingActual = ref('inicio')
const mostrarRegistro = ref(false)
const mostrarLogin = ref(false)
const mostrarRecuperar = ref(false)
const origenRegistro = ref('landing') // 'landing' | 'login'

const sincronizarRuta = () => {
  const estado = resolverEstadoRuta(window.location.pathname, authService.isAuthenticated())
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
  sincronizarRuta()
  window.addEventListener('popstate', sincronizarRuta)
  if (authService.isAuthenticated()) {
    inactivityService.iniciar(() => handleLogout())
  }
})

const handleLogin = () => {
  if (authService.isAuthenticated()) {
    vistaActual.value = 'panel'
    cerrarModales()
    if (window.location.pathname !== '/pasante') {
      navegarHistorial('/pasante', { vista: 'panel' })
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
  cerrarModales()
  vistaActual.value = 'panel'
  let rutaDestino = '/pasante'
  if (respuesta?.redireccion && typeof respuesta.redireccion === 'string') {
    rutaDestino = respuesta.redireccion.replace('/dashboard', '')
    if (!rutaDestino.startsWith('/')) rutaDestino = '/' + rutaDestino
    if (rutaDestino === '') rutaDestino = '/pasante'
  }
  if (window.location.pathname !== rutaDestino) {
    navegarHistorial(rutaDestino, { vista: 'panel' })
  }
  inactivityService.iniciar(() => handleLogout())
}

const handleLogout = async () => {
  inactivityService.detener()
  await authService.logout()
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
    <!-- Vista Panel Pasante -->
    <PasantePanel 
      v-if="vistaActual === 'panel'" 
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

