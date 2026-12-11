<script setup>
import { computed, reactive, ref, watch } from 'vue'
import authService from '../services/authService'
import AyudaPublicaPanel from './common/AyudaPublicaPanel.vue'
import {
  esCorreoSintaxisValida,
  esCorreoInstitucionalUgb,
  ejecutarEnvioLogin,
  obtenerPropsBotonLogin
} from '../utils/authForms'

const emit = defineEmits(['close', 'abrir-registro', 'login-exitoso', 'olvide-contrasena'])

const mostrarAyuda = ref(false)

// Datos del formulario
const form = ref({
  correo: '',
  contrasena: ''
})

// Estados de interfaz
const mostrarPassword = ref(false)
const estadoLogin = reactive({
  loading: false,
  errorCorreo: '',
  errorContrasena: '',
  errorGeneral: ''
})

const propsBotonLogin = computed(() => obtenerPropsBotonLogin(estadoLogin.loading))

// Validación en vivo del correo institucional
watch(() => form.value.correo, (nuevoCorreo) => {
  const correoLimpio = (nuevoCorreo || '').trim().toLowerCase()
  if (!correoLimpio) {
    estadoLogin.errorCorreo = ''
    return
  }
  if (!esCorreoSintaxisValida(correoLimpio)) {
    estadoLogin.errorCorreo = 'El formato del correo institucional es inválido.'
    return
  }
  estadoLogin.errorCorreo = esCorreoInstitucionalUgb(correoLimpio)
    ? ''
    : 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv)'
})

// Manejo del envío del formulario y consumo de la API
const handleLogin = async () => {
  await ejecutarEnvioLogin({
    formState: form.value,
    estadoUi: estadoLogin,
    enviarLogin: (credenciales) => authService.login(credenciales),
    alExito: (res) => {
      emit('login-exitoso', res)

      if (res.redireccion && window.location.pathname !== res.redireccion) {
        window.location.href = res.redireccion
      } else {
        emit('close')
      }
    }
  })
}

// Handler para olvido de contraseña
const handleOlvideContrasena = () => {
  emit('olvide-contrasena', form.value.correo)
}
</script>

<template>
  <div 
    class="login-modal-overlay fixed inset-0 z-50 flex items-center justify-center p-4 bg-cover bg-center overflow-y-auto"
    style="background-image: url('/images/Fondo_login.png');"
  >
    <!-- Capa de oscurecimiento suave -->
    <div class="fixed inset-0 bg-[#071329]/45 backdrop-blur-[2px] pointer-events-none"></div>

    <!-- TARJETA PRINCIPAL -->
    <div class="relative w-full max-w-[400px] sm:max-w-[420px] bg-white rounded-[26px] shadow-2xl px-7 py-8 sm:px-9 sm:py-9 my-auto z-10 text-center">
      
      <!-- Botón de regreso / cerrar (Flecha izquierda arriba) -->
      <button 
        type="button" 
        @click="mostrarAyuda ? (mostrarAyuda = false) : emit('close')"
        class="absolute top-6 left-6 text-gray-800 hover:text-black p-1 rounded-full hover:bg-gray-100 transition-colors cursor-pointer"
        :title="mostrarAyuda ? 'Volver al formulario' : 'Regresar'"
        id="btn-close-login"
      >
        <svg xmlns="http://www.w3.org/2000/svg" width="25" height="18" viewBox="0 0 25 18" fill="none">
          <path d="M1 9H24M7.57143 1L1 9L7.57143 17" stroke="black" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </button>

      <!-- Logo UGB Centrado -->
      <div class="flex justify-center mb-2">
        <img 
          src="/images/logo_ugb.png" 
          alt="Universidad Gerardo Barrios" 
          class="h-16 w-auto object-contain"
        />
      </div>

      <AyudaPublicaPanel
        v-if="mostrarAyuda"
        @volver="mostrarAyuda = false"
      />

      <template v-else>
      <!-- Título y Subtítulo -->
      <div class="text-center mb-5">
        <h2 class="text-[26px] font-bold text-gray-950 font-serif tracking-tight" style="font-family: 'Lora', Georgia, serif;">
          Iniciar sesión
        </h2>
        <p class="text-[13px] font-medium text-gray-800 mt-1 font-sans">
          ¡Bienvenido!
        </p>
        <p class="text-[12px] text-gray-600 font-sans">
          Ingresa tu correo y contraseña para iniciar
        </p>
      </div>



      <!-- Alerta de Error General (Servidor / Inactivo / Timeout) -->
      <div v-if="estadoLogin.errorGeneral" class="mb-4 p-3 bg-red-50 border border-red-200 text-red-600 text-xs rounded-xl flex items-center justify-between gap-2 text-left">
        <div class="flex items-center gap-2">
          <svg class="w-4 h-4 shrink-0 text-red-500" fill="currentColor" viewBox="0 0 20 20">
            <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/>
          </svg>
          <span class="font-medium">{{ estadoLogin.errorGeneral }}</span>
        </div>
        <button type="button" @click="estadoLogin.errorGeneral = ''" class="text-red-400 hover:text-red-700 font-bold px-1 cursor-pointer">✕</button>
      </div>

      <!-- Formulario de inicio de sesión -->
      <form @submit.prevent="handleLogin" class="text-left" novalidate>
        
        <!-- Campo: Correo* -->
        <div class="mb-4">
          <label for="input-login-correo" class="block text-sm font-bold text-gray-900 mb-1" style="font-family: 'Lora', Georgia, serif;">
            Correo<span class="text-[#FF0000]">*</span>
          </label>
          <input 
            id="input-login-correo"
            v-model="form.correo"
            type="email"
            placeholder="usss000000@ugb.edu.sv"
            maxlength="100"
            :disabled="estadoLogin.loading"
            @input="estadoLogin.errorCorreo = ''; estadoLogin.errorGeneral = ''"
            class="w-full h-[61px] px-[10px] py-[10px] rounded-[18px] bg-[#ebebeb] text-gray-900 placeholder-gray-400 text-sm focus:bg-white focus:outline-none transition-all disabled:opacity-60 shrink-0 self-stretch flex items-center gap-[10px]"
            style="height: 61px; padding: 10px; flex-shrink: 0; align-self: stretch;"
            :class="estadoLogin.errorCorreo ? 'border border-[#FF0000]' : 'border border-black'"
          />
          <!-- Mensaje de error (Imagen 1) -->
          <p v-if="estadoLogin.errorCorreo" class="flex items-center gap-1 text-[#FF0000] text-[11px] mt-1.5 font-medium">
            <i class="bi bi-exclamation-circle text-[12px] shrink-0"></i>
            <span>{{ estadoLogin.errorCorreo }}</span>
          </p>
        </div>

        <!-- Campo: Contraseña* -->
        <div class="mb-2">
          <label for="input-login-contrasena" class="block text-sm font-bold text-gray-900 mb-1" style="font-family: 'Lora', Georgia, serif;">
            Contraseña<span class="text-[#FF0000]">*</span>
          </label>
          <div class="relative">
            <input 
              id="input-login-contrasena"
              v-model="form.contrasena"
              :type="mostrarPassword ? 'text' : 'password'"
              placeholder="•••••••••"
              maxlength="100"
              :disabled="estadoLogin.loading"
              @input="estadoLogin.errorContrasena = ''; estadoLogin.errorGeneral = ''"
              class="w-full h-[61px] px-[10px] py-[10px] pr-11 rounded-[18px] bg-[#ebebeb] text-gray-900 placeholder-gray-400 text-sm focus:bg-white focus:outline-none transition-all disabled:opacity-60 shrink-0 self-stretch flex items-center gap-[10px]"
              style="height: 61px; padding: 10px; flex-shrink: 0; align-self: stretch;"
              :class="estadoLogin.errorContrasena ? 'border border-[#FF0000]' : 'border border-black'"
            />
            <!-- Toggle de visibilidad de contraseña -->
            <button 
              type="button" 
              :disabled="estadoLogin.loading"
              @click="mostrarPassword = !mostrarPassword"
              class="absolute right-3.5 top-1/2 -translate-y-1/2 text-gray-600 hover:text-gray-900 p-1 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
              tabindex="-1"
              title="Mostrar / ocultar contraseña"
            >
              <i :class="mostrarPassword ? 'bi bi-eye' : 'bi bi-eye-slash'" class="text-base"></i>
            </button>
          </div>
          <!-- Mensaje de error (Imagen 2) -->
          <p v-if="estadoLogin.errorContrasena" class="flex items-center gap-1 text-[#FF0000] text-[11px] mt-1.5 font-medium">
            <i class="bi bi-exclamation-circle text-[12px] shrink-0"></i>
            <span>{{ estadoLogin.errorContrasena }}</span>
          </p>
        </div>

        <!-- Enlace: ¿Olvidaste tu contraseña? Centrado -->
        <div class="text-center my-3">
          <button 
            type="button" 
            :disabled="estadoLogin.loading"
            @click="handleOlvideContrasena" 
            class="text-[#00589B] text-xs underline font-medium hover:text-[#004073] cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
          >
            ¿Olvidaste tu contraseña?
          </button>
        </div>

        <!-- Botón Iniciar Sesión Centrado con color azul marino #010C67 -->
        <div class="text-center mt-3 mb-5 flex justify-center">
          <button 
            type="submit"
            id="btn-submit-login"
            :disabled="propsBotonLogin.disabled"
            :aria-busy="propsBotonLogin.ariaBusy"
            class="bg-[#010C67] hover:bg-[#01094f] active:scale-[0.98] border border-white text-white text-base font-medium transition-all flex items-center justify-center gap-[10px] mx-auto cursor-pointer select-none shadow-md whitespace-nowrap disabled:opacity-60 disabled:cursor-not-allowed disabled:pointer-events-none"
            style="display: flex; min-width: 171px; height: 51.286px; padding: 10px 18px; justify-content: center; align-items: center; gap: 10px; border-radius: 18px; font-family: 'Lora', Georgia, serif;"
          >
            <span v-if="propsBotonLogin.mostrarSpinner" class="login-spinner" aria-hidden="true"></span>
            <span>{{ propsBotonLogin.texto }}</span>
          </button>
        </div>

        <!-- Footer: ¿No tienes cuenta? Crear una cuenta -->
        <div class="text-center mt-2 space-y-2">
          <p class="text-xs text-gray-900">
            ¿No tienes cuenta? 
            <button 
              type="button" 
              :disabled="estadoLogin.loading"
              @click="emit('abrir-registro')" 
              class="text-[#00589B] underline font-medium hover:text-[#004073] cursor-pointer ml-1 disabled:opacity-50 disabled:cursor-not-allowed"
            >
              Crear una cuenta
            </button>
          </p>
          <p class="text-xs">
            <button
              type="button"
              :disabled="estadoLogin.loading"
              @click="mostrarAyuda = true"
              class="text-[#00589B] underline font-medium hover:text-[#004073] cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
            >
              ¿Necesitas ayuda?
            </button>
          </p>
        </div>

      </form>
      </template>

    </div>
  </div>
</template>

<style scoped>
.login-spinner {
  width: 16px;
  height: 16px;
  border-radius: 9999px;
  border: 2px solid currentColor;
  border-right-color: transparent;
  display: inline-block;
  flex-shrink: 0;
  animation: login-spin 0.75s linear infinite;
}

@keyframes login-spin {
  to {
    transform: rotate(360deg);
  }
}

@media (prefers-reduced-motion: reduce) {
  .login-spinner {
    animation: none;
    border-top-color: currentColor;
    border-left-color: transparent;
    opacity: 0.85;
  }
}
</style>
