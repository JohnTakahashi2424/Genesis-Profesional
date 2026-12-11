<script setup>
import { ref, onUnmounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { validarArchivoFotoPerfil } from '../utils/fotoPerfil'

const props = defineProps({
  fotoActualUrl: {
    type: String,
    default: ''
  },
  iniciales: {
    type: String,
    default: 'US'
  },
  nombreUsuario: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['cerrar', 'actualizada'])

const archivoSeleccionado = ref(null)
const vistaPreviaLocal = ref('')
const enviando = ref(false)
const confirmandoQuitar = ref(false)
const errorMensaje = ref('')
const exitoMensaje = ref('')
const inputArchivo = ref(null)

const limpiarVistaPrevia = () => {
  if (vistaPreviaLocal.value && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
    URL.revokeObjectURL(vistaPreviaLocal.value)
  }
  vistaPreviaLocal.value = ''
}

onUnmounted(() => {
  limpiarVistaPrevia()
})

const alSeleccionarArchivo = (event) => {
  errorMensaje.value = ''
  exitoMensaje.value = ''
  const archivo = event?.target?.files?.[0] || null
  if (!archivo) {
    archivoSeleccionado.value = null
    limpiarVistaPrevia()
    return
  }

  const validacion = validarArchivoFotoPerfil(archivo)
  if (!validacion.valido) {
    archivoSeleccionado.value = null
    limpiarVistaPrevia()
    errorMensaje.value = validacion.mensaje
    if (inputArchivo.value) {
      inputArchivo.value.value = ''
    }
    return
  }

  limpiarVistaPrevia()
  archivoSeleccionado.value = archivo
  if (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
    vistaPreviaLocal.value = URL.createObjectURL(archivo)
  }
}

const subirFoto = async () => {
  if (!archivoSeleccionado.value) {
    errorMensaje.value = 'Selecciona primero una imagen JPG, PNG o WEBP.'
    return
  }

  enviando.value = true
  errorMensaje.value = ''
  exitoMensaje.value = ''

  try {
    const token = authStorage.getToken()
    const formData = new FormData()
    formData.append('foto', archivoSeleccionado.value)

    const res = await axios.post('/api/perfil/foto', formData, {
      headers: {
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        'Content-Type': 'multipart/form-data'
      }
    })

    const nuevaUrl = res.data?.foto_url || null
    exitoMensaje.value = res.data?.mensaje || 'Foto de perfil actualizada.'
    archivoSeleccionado.value = null
    limpiarVistaPrevia()
    emit('actualizada', nuevaUrl)
  } catch (err) {
    errorMensaje.value = err.response?.data?.mensaje || 'No se pudo subir la foto de perfil.'
  } finally {
    enviando.value = false
  }
}

const solicitarQuitarFoto = () => {
  if (enviando.value || !props.fotoActualUrl) return
  confirmandoQuitar.value = true
}

const cancelarQuitarFoto = () => {
  if (enviando.value) return
  confirmandoQuitar.value = false
}

const quitarFoto = async () => {
  confirmandoQuitar.value = false
  enviando.value = true
  errorMensaje.value = ''
  exitoMensaje.value = ''

  try {
    const token = authStorage.getToken()
    const res = await axios.delete('/api/perfil/foto', {
      headers: token ? { Authorization: `Bearer ${token}` } : {}
    })

    archivoSeleccionado.value = null
    limpiarVistaPrevia()
    exitoMensaje.value = res.data?.mensaje || 'Foto de perfil eliminada.'
    emit('actualizada', null)
  } catch (err) {
    errorMensaje.value = err.response?.data?.mensaje || 'No se pudo eliminar la foto de perfil.'
  } finally {
    enviando.value = false
  }
}
</script>

<template>
  <div
    class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="titulo-modal-foto-perfil"
  >
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl space-y-5">
      <div class="flex items-start justify-between gap-4 border-b border-gray-200 pb-3">
        <div>
          <h3
            id="titulo-modal-foto-perfil"
            class="text-lg font-medium text-[#000B58]"
            style="font-family: 'Lora', Georgia, serif;"
          >
            Foto de perfil
          </h3>
          <p v-if="nombreUsuario" class="text-xs text-gray-500 mt-0.5">
            {{ nombreUsuario }}
          </p>
        </div>
        <button
          type="button"
          :disabled="enviando"
          @click="emit('cerrar')"
          class="px-3 py-1 text-xs font-semibold rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 cursor-pointer"
        >
          Cerrar
        </button>
      </div>

      <div class="flex flex-col items-center gap-4">
        <div class="w-28 h-28 rounded-full bg-[#000B58] text-white border border-gray-300 flex items-center justify-center overflow-hidden shadow-xs text-xl font-medium">
          <img
            v-if="vistaPreviaLocal || fotoActualUrl"
            :src="vistaPreviaLocal || fotoActualUrl"
            :alt="nombreUsuario || 'Foto de perfil'"
            class="w-full h-full object-cover"
          />
          <span v-else>{{ iniciales }}</span>
        </div>

        <label class="inline-flex items-center justify-center px-4 py-2 rounded-lg border border-[#000B58] text-[#000B58] text-xs font-semibold hover:bg-blue-50 cursor-pointer">
          <span>{{ fotoActualUrl ? 'Cambiar imagen' : 'Elegir imagen' }}</span>
          <input
            ref="inputArchivo"
            type="file"
            accept="image/jpeg,image/png,image/webp"
            class="sr-only"
            :disabled="enviando"
            @change="alSeleccionarArchivo"
          />
        </label>

        <p class="text-[11px] text-gray-500 text-center">
          Formatos permitidos: JPG, PNG o WEBP (máximo 2 MB).
        </p>
      </div>

      <div v-if="errorMensaje" class="bg-rose-50 border border-rose-200 text-rose-700 px-3 py-2 rounded-lg text-xs">
        {{ errorMensaje }}
      </div>

      <div v-if="exitoMensaje" class="bg-emerald-50 border border-emerald-200 text-emerald-700 px-3 py-2 rounded-lg text-xs">
        {{ exitoMensaje }}
      </div>

      <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-200">
        <button
          v-if="fotoActualUrl"
          type="button"
          :disabled="enviando"
          @click="solicitarQuitarFoto"
          class="px-4 py-2 text-xs font-semibold rounded-lg bg-[#000B58] text-white hover:bg-[#001489] cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-[#000B58] focus-visible:ring-offset-2 transition"
        >
          Quitar foto
        </button>
        <div class="flex items-center gap-2 ml-auto">
          <button
            type="button"
            :disabled="enviando"
            @click="emit('cerrar')"
            class="px-4 py-2 text-xs font-semibold rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 cursor-pointer"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="enviando || !archivoSeleccionado"
            @click="subirFoto"
            class="px-4 py-2 text-xs font-semibold rounded-lg bg-[#000B58] text-white hover:bg-[#001489] cursor-pointer disabled:opacity-50"
          >
            {{ enviando ? 'Guardando...' : 'Guardar foto' }}
          </button>
        </div>
      </div>
    </div>

    <!-- MODAL DE CONFIRMACIÓN PARA QUITAR FOTO -->
    <div
      v-if="confirmandoQuitar"
      class="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 px-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="titulo-confirmacion-quitar-foto"
    >
      <div class="bg-white rounded-[16px] max-w-md w-full p-6 shadow-xl space-y-4">
        <h3
          id="titulo-confirmacion-quitar-foto"
          class="text-lg font-normal text-[#000B58]"
          style="font-family: 'Lora', Georgia, serif;"
        >
          Quitar foto de perfil
        </h3>
        <p class="text-sm text-gray-700">
          ¿Seguro que quieres quitar tu foto de perfil?
        </p>
        <div class="flex justify-end gap-2.5 pt-2">
          <button
            type="button"
            :disabled="enviando"
            @click="cancelarQuitarFoto"
            class="min-h-[40px] px-4 py-2 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-[#000B58] focus-visible:ring-offset-2"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="enviando"
            @click="quitarFoto"
            class="min-h-[40px] px-4 py-2 rounded-lg bg-[#000B58] hover:bg-[#001489] text-sm font-semibold text-white cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-[#000B58] focus-visible:ring-offset-2"
          >
            Quitar
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
