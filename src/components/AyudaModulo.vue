<script setup>
import { ref, computed, watch, onMounted, onUnmounted, nextTick } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import {
  agruparArticulosPorSeccion,
  calcularIndiceAcordeon,
  obtenerEtiquetaSeccionAyuda
} from '../utils/ayuda'

const props = defineProps({
  seccionInicial: {
    type: String,
    default: ''
  },
  mostrarVolver: {
    type: Boolean,
    default: true
  }
})

const emit = defineEmits(['volver'])

const articulos = ref([])
const cargando = ref(false)
const errorCarga = ref('')
const searchInput = ref('')
const seccionFiltro = ref(String(props.seccionInicial || '').trim().toLowerCase())
const abiertos = ref({})
const enviandoVoto = ref({})
const confirmacionVoto = ref({})
const errorVoto = ref({})
const botonesAcordeonRef = ref([])

let timerBusqueda = null

const grupos = computed(() => agruparArticulosPorSeccion(articulos.value))

const listaPlanaIds = computed(() => {
  const ids = []
  for (const grupo of grupos.value) {
    for (const art of grupo.articulos) {
      ids.push(art.id)
    }
  }
  return ids
})

const obtenerConfigAuth = (params = undefined) => ({
  headers: {
    Authorization: `Bearer ${authStorage.getToken()}`
  },
  ...(params ? { params } : {})
})

const cargarArticulos = async () => {
  cargando.value = true
  errorCarga.value = ''

  try {
    const params = {}
    if (seccionFiltro.value) {
      params.seccion = seccionFiltro.value
    }
    const termino = searchInput.value.trim()
    if (termino) {
      params.search = termino
    }

    const res = await axios.get('/api/ayuda', obtenerConfigAuth(params))
    const lista = Array.isArray(res.data?.data) ? res.data.data : []
    articulos.value = lista

    if (seccionFiltro.value && lista.length > 0) {
      abiertos.value = { [lista[0].id]: true }
    } else {
      abiertos.value = {}
    }
  } catch (err) {
    logger.warn('Error al cargar artículos de ayuda:', err?.message)
    errorCarga.value = err.response?.data?.mensaje || 'No se pudieron cargar los artículos de ayuda.'
    articulos.value = []
  } finally {
    cargando.value = false
  }
}

const alternarArticulo = (id) => {
  abiertos.value = {
    ...abiertos.value,
    [id]: !abiertos.value[id]
  }
}

const estaAbierto = (id) => Boolean(abiertos.value[id])

const quitarFiltroSeccion = () => {
  seccionFiltro.value = ''
  cargarArticulos()
}

const asignarRefBoton = (el, id) => {
  if (!el) return
  const indice = listaPlanaIds.value.indexOf(id)
  if (indice >= 0) {
    botonesAcordeonRef.value[indice] = el
  }
}

const manejarTecladoAcordeon = async (event, articuloId) => {
  const teclas = ['ArrowDown', 'ArrowUp', 'Home', 'End']
  if (!teclas.includes(event.key)) {
    return
  }

  event.preventDefault()
  const ids = listaPlanaIds.value
  const indiceActual = ids.indexOf(articuloId)
  const siguiente = calcularIndiceAcordeon(indiceActual, ids.length, event.key)

  if (siguiente >= 0) {
    await nextTick()
    const target = botonesAcordeonRef.value[siguiente]
    if (target && typeof target.focus === 'function') {
      target.focus()
    }
  }
}

const enviarValoracion = async (articulo, util) => {
  if (enviandoVoto.value[articulo.id]) {
    return
  }

  enviandoVoto.value = { ...enviandoVoto.value, [articulo.id]: true }
  errorVoto.value = { ...errorVoto.value, [articulo.id]: '' }

  try {
    const res = await axios.post(
      `/api/ayuda/${articulo.id}/valoracion`,
      { util: Boolean(util) },
      obtenerConfigAuth()
    )
    const valorGuardado = Boolean(res.data?.data?.util ?? util)
    articulo.mi_valoracion = valorGuardado
    confirmacionVoto.value = {
      ...confirmacionVoto.value,
      [articulo.id]: valorGuardado
        ? '¡Gracias! Nos alegra que te haya sido útil.'
        : 'Gracias por tu opinión, la tendremos en cuenta.'
    }
  } catch (err) {
    logger.warn('Error al registrar valoración de ayuda:', err?.message)
    errorVoto.value = {
      ...errorVoto.value,
      [articulo.id]: err.response?.data?.mensaje || 'No se pudo guardar tu valoración.'
    }
  } finally {
    enviandoVoto.value = { ...enviandoVoto.value, [articulo.id]: false }
  }
}

watch(searchInput, () => {
  if (timerBusqueda) {
    clearTimeout(timerBusqueda)
  }
  timerBusqueda = setTimeout(() => {
    cargarArticulos()
  }, 250)
})

watch(
  () => props.seccionInicial,
  (nueva) => {
    const normalizada = String(nueva || '').trim().toLowerCase()
    if (normalizada !== seccionFiltro.value) {
      seccionFiltro.value = normalizada
      cargarArticulos()
    }
  }
)

onMounted(() => {
  cargarArticulos()
})

onUnmounted(() => {
  if (timerBusqueda) {
    clearTimeout(timerBusqueda)
    timerBusqueda = null
  }
})
</script>

<template>
  <section class="bg-white rounded-[16px] p-5 lg:p-7 shadow-xs border border-gray-200/80 space-y-6">
    <!-- ENCABEZADO -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 pb-4">
      <div>
        <div class="flex items-center gap-3">
          <h1
            class="text-[24px] lg:text-[26px] font-normal text-[#000B58] tracking-tight leading-snug"
            style="font-family: 'Lora', Georgia, serif;"
          >
            Ayuda
          </h1>
          <span
            v-if="seccionFiltro"
            class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-blue-50 text-[#000B58] border border-blue-200 text-xs font-medium"
          >
            <span>Sección: {{ obtenerEtiquetaSeccionAyuda(seccionFiltro) }}</span>
            <button
              type="button"
              @click="quitarFiltroSeccion"
              class="text-[#000B58] hover:text-blue-950 font-bold underline cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#000B58]/40 rounded"
            >
              Ver toda la ayuda
            </button>
          </span>
        </div>
        <p class="text-xs sm:text-sm text-gray-600 mt-1">
          Guías rápidas paso a paso según tu rol dentro de Génesis Profesional.
        </p>
      </div>

      <button
        v-if="mostrarVolver"
        type="button"
        @click="emit('volver')"
        class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg border border-gray-300 text-gray-700 hover:bg-gray-50 text-xs font-semibold transition cursor-pointer self-start sm:self-auto focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
      >
        <span aria-hidden="true">←</span>
        <span>Volver al panel</span>
      </button>
    </div>

    <!-- BUSCADOR -->
    <div class="max-w-xl">
      <label for="ayuda-busqueda" class="block text-xs font-medium text-gray-600 mb-1.5">
        Buscar en la ayuda
      </label>
      <div class="relative">
        <input
          id="ayuda-busqueda"
          v-model="searchInput"
          type="search"
          maxlength="100"
          placeholder="Ej. contraseña, reporte, expediente, asignar..."
          class="w-full rounded-full border border-[#005596]/50 bg-white pl-4 pr-10 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-[#000B58]/30 focus:border-[#000B58]"
        />
        <svg
          aria-hidden="true"
          xmlns="http://www.w3.org/2000/svg"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          class="w-4 h-4 text-[#005596] absolute right-4 top-1/2 -translate-y-1/2 pointer-events-none"
        >
          <circle cx="11" cy="11" r="8" />
          <path d="m21 21-4.3-4.3" />
        </svg>
      </div>
    </div>

    <!-- ESTADOS DE CARGA O ERROR -->
    <div v-if="cargando" class="py-10 text-center text-sm text-gray-500">
      Cargando guías de ayuda...
    </div>

    <div
      v-else-if="errorCarga"
      class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-sm flex items-center justify-between gap-3"
    >
      <span>{{ errorCarga }}</span>
      <button
        type="button"
        @click="cargarArticulos"
        class="text-xs font-semibold underline cursor-pointer"
      >
        Reintentar
      </button>
    </div>

    <div
      v-else-if="grupos.length === 0"
      class="rounded-xl border border-dashed border-gray-300 bg-gray-50/60 px-6 py-10 text-center space-y-2"
    >
      <p class="text-sm font-medium text-gray-700">
        No se encontraron artículos de ayuda con ese criterio.
      </p>
      <div class="flex items-center justify-center gap-3">
        <button
          v-if="searchInput.trim()"
          type="button"
          @click="searchInput = ''"
          class="text-xs font-semibold text-[#000B58] underline cursor-pointer"
        >
          Limpiar búsqueda
        </button>
        <button
          v-if="seccionFiltro"
          type="button"
          @click="quitarFiltroSeccion"
          class="text-xs font-semibold text-[#000B58] underline cursor-pointer"
        >
          Ver todas las secciones
        </button>
      </div>
    </div>

    <!-- ACORDEONES AGRUPADOS POR SECCIÓN -->
    <div v-else class="space-y-6">
      <div v-for="grupo in grupos" :key="grupo.seccion" class="space-y-2.5">
        <h2
          class="text-[17px] font-normal text-[#000B58] border-b border-gray-100 pb-1.5"
          style="font-family: 'Lora', Georgia, serif;"
        >
          {{ grupo.etiqueta }}
        </h2>

        <div class="divide-y divide-gray-200 rounded-xl border border-gray-200 overflow-hidden bg-white">
          <div v-for="articulo in grupo.articulos" :key="articulo.id">
            <h3>
              <button
                :id="'ayuda-btn-' + articulo.id"
                :ref="(el) => asignarRefBoton(el, articulo.id)"
                type="button"
                :aria-expanded="estaAbierto(articulo.id) ? 'true' : 'false'"
                :aria-controls="'ayuda-panel-' + articulo.id"
                @click="alternarArticulo(articulo.id)"
                @keydown="manejarTecladoAcordeon($event, articulo.id)"
                class="w-full flex items-center justify-between gap-4 px-5 py-3.5 text-left text-sm sm:text-[15px] font-medium text-gray-900 hover:bg-gray-50/90 transition-colors cursor-pointer focus:outline-none focus:ring-2 focus:ring-inset focus:ring-[#000B58]"
              >
                <span>{{ articulo.titulo }}</span>
                <svg
                  aria-hidden="true"
                  xmlns="http://www.w3.org/2000/svg"
                  viewBox="0 0 20 20"
                  fill="currentColor"
                  class="w-5 h-5 text-[#000B58] shrink-0 transition-transform duration-200"
                  :class="estaAbierto(articulo.id) ? 'rotate-180' : ''"
                >
                  <path
                    fill-rule="evenodd"
                    d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z"
                    clip-rule="evenodd"
                  />
                </svg>
              </button>
            </h3>

            <div
              v-show="estaAbierto(articulo.id)"
              :id="'ayuda-panel-' + articulo.id"
              role="region"
              :aria-labelledby="'ayuda-btn-' + articulo.id"
              class="px-5 pb-4 pt-1 bg-gray-50/40 border-t border-gray-100 space-y-4"
            >
              <!-- Contenido estrictamente escapado como texto plano -->
              <p class="text-sm text-gray-700 leading-relaxed whitespace-pre-line">
                {{ articulo.contenido }}
              </p>

              <!-- Valoración de utilidad -->
              <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-gray-200/70">
                <div class="flex flex-wrap items-center gap-2">
                  <span class="text-xs font-medium text-gray-600">¿Te fue útil?</span>
                  <button
                    type="button"
                    :disabled="Boolean(enviandoVoto[articulo.id])"
                    :aria-pressed="articulo.mi_valoracion === true ? 'true' : 'false'"
                    @click="enviarValoracion(articulo, true)"
                    class="px-3 py-1 rounded-full text-xs font-semibold border transition cursor-pointer disabled:opacity-60 focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
                    :class="articulo.mi_valoracion === true
                      ? 'bg-[#000B58] text-white border-[#000B58]'
                      : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
                  >
                    Sí
                  </button>
                  <button
                    type="button"
                    :disabled="Boolean(enviandoVoto[articulo.id])"
                    :aria-pressed="articulo.mi_valoracion === false ? 'true' : 'false'"
                    @click="enviarValoracion(articulo, false)"
                    class="px-3 py-1 rounded-full text-xs font-semibold border transition cursor-pointer disabled:opacity-60 focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
                    :class="articulo.mi_valoracion === false
                      ? 'bg-[#000B58] text-white border-[#000B58]'
                      : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
                  >
                    No
                  </button>
                </div>

                <span
                  v-if="confirmacionVoto[articulo.id]"
                  role="status"
                  class="text-xs font-medium text-emerald-700"
                >
                  {{ confirmacionVoto[articulo.id] }}
                </span>
                <span
                  v-else-if="articulo.mi_valoracion !== null && articulo.mi_valoracion !== undefined"
                  class="text-xs text-gray-500"
                >
                  Valoración registrada ({{ articulo.mi_valoracion ? 'Útil' : 'Poco útil' }})
                </span>
                <span
                  v-if="errorVoto[articulo.id]"
                  role="alert"
                  class="text-xs text-rose-700"
                >
                  {{ errorVoto[articulo.id] }}
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
