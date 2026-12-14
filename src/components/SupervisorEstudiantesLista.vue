<script setup>
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import { cacheFotosSupervision, crearObservadorAvataresLista } from '../utils/fotoCache'
import {
  esUrlFotoSupervision,
  normalizarFiltrosEstudiantes
} from '../utils/supervision'
import { construirConfigPolling, crearControladorPolling, extraerEtagCabecera } from '../utils/pollingEnVivo'
import iconoFlechaFiltro from '../assets/icons/flecha-filtro.svg'
import iconoPersona from '../assets/icons/persona.svg'

const props = defineProps({
  esVicedecano: {
    type: Boolean,
    default: false
  },
  activo: {
    type: Boolean,
    default: true
  }
})

const emit = defineEmits(['ver-detalle', 'feedback'])

const estiloIconoMascara = (url) => ({
  backgroundColor: 'currentColor',
  '-webkit-mask-image': `url("${url}")`,
  'mask-image': `url("${url}")`,
  '-webkit-mask-repeat': 'no-repeat',
  'mask-repeat': 'no-repeat',
  '-webkit-mask-position': 'center',
  'mask-position': 'center',
  '-webkit-mask-size': 'contain',
  'mask-size': 'contain'
})

const obtenerConfigAuth = (params = undefined) => ({
  headers: {
    Authorization: `Bearer ${authStorage.getToken()}`
  },
  ...(params ? { params } : {})
})

const estudiantes = ref([])
const meta = ref({
  total_asignados: 0,
  total_filtrado: 0,
  pagina: 1,
  por_pagina: 15,
  ultima_pagina: 1
})

const areasFiltro = ref([])
const fasesCatalogo = ref([])
const supervisoresFiltro = ref([])

const cargandoCatalogos = ref(false)
const cargandoLista = ref(false)

const search = ref('')
const areaSeleccionada = ref('')
const faseSeleccionada = ref('')
const supervisorSeleccionado = ref('')
const paginaActual = ref(1)

// Mapa reactivo local reflejando los blobs presentes en cacheFotosSupervision
const fotosUiMap = ref({})
const fotosConError = ref({})
const contenedorListadoRef = ref(null)

let timerBusqueda = null

const hayFiltrosActivos = computed(() => {
  return Boolean(
    search.value.trim() ||
    (areaSeleccionada.value && areaSeleccionada.value !== 'todos') ||
    faseSeleccionada.value ||
    supervisorSeleccionado.value
  )
})

const cargarFotoSiPendiente = async (url) => {
  if (!esUrlFotoSupervision(url) || fotosUiMap.value[url] || fotosConError.value[url]) {
    return
  }

  const yaEnCache = cacheFotosSupervision.obtener(url)
  if (yaEnCache) {
    fotosUiMap.value = { ...fotosUiMap.value, [url]: yaEnCache }
    return
  }

  const blobUrl = await cacheFotosSupervision.solicitar(url)
  if (blobUrl) {
    fotosUiMap.value = { ...fotosUiMap.value, [url]: blobUrl }
  } else if (cacheFotosSupervision.esFallida(url)) {
    fotosConError.value = { ...fotosConError.value, [url]: true }
  }
}

const sincronizarFotosEnCache = (lista) => {
  cacheFotosSupervision.sincronizarVersiones(lista)

  const nuevoUiMap = {}
  for (const item of lista) {
    const url = item?.foto_url
    if (!esUrlFotoSupervision(url)) continue
    const blobCache = cacheFotosSupervision.obtener(url)
    if (blobCache) {
      nuevoUiMap[url] = blobCache
    }
  }
  fotosUiMap.value = nuevoUiMap
}

const controladorAvatares = crearObservadorAvataresLista({
  obtenerRaiz: () => contenedorListadoRef.value,
  estaActivo: () => props.activo && !cargandoLista.value,
  debeOmitirUrl: (url) => Boolean(fotosUiMap.value[url] || fotosConError.value[url]),
  alSerVisible: (url) => {
    cargarFotoSiPendiente(url)
  },
  rootMargin: '120px'
})

const desconectarObservador = () => {
  controladorAvatares.desconectar()
}

const observarAvataresVisibles = () => {
  controladorAvatares.observar()
}

const cargarCatalogos = async () => {
  cargandoCatalogos.value = true
  try {
    const peticiones = [axios.get('/api/supervision/catalogos', obtenerConfigAuth())]
    if (props.esVicedecano) {
      peticiones.push(axios.get('/api/supervision/supervisores', obtenerConfigAuth()))
    }

    const respuestas = await Promise.all(peticiones)
    const catData = respuestas[0]?.data?.data || {}
    areasFiltro.value = Array.isArray(catData.areas_filtro) ? catData.areas_filtro : []
    fasesCatalogo.value = Array.isArray(catData.fases) ? catData.fases : []

    if (props.esVicedecano && respuestas[1]) {
      supervisoresFiltro.value = Array.isArray(respuestas[1]?.data?.data) ? respuestas[1].data.data : []
    }
  } catch (err) {
    logger.warn('No se pudieron cargar los catálogos de estudiantes asignados:', err?.message)
  } finally {
    cargandoCatalogos.value = false
  }
}

const cargarEstudiantes = async ({ silencioso = false, etag = null, resetEtag = false } = {}) => {
  if (!silencioso) {
    cargandoLista.value = true
  }
  try {
    const params = normalizarFiltrosEstudiantes({
      search: search.value,
      area: areaSeleccionada.value,
      fase: faseSeleccionada.value,
      supervisor_id: props.esVicedecano ? supervisorSeleccionado.value : '',
      page: paginaActual.value,
      per_page: 15
    })

    const res = await axios.get(
      '/api/supervision/estudiantes',
      construirConfigPolling(authStorage.getToken(), {
        params,
        etag: resetEtag ? null : etag
      })
    )

    if (res.status === 304) {
      if (props.activo) {
        await nextTick()
        observarAvataresVisibles()
      }
      return { status: 304, etag }
    }

    const nuevoEtag = extraerEtagCabecera(res.headers)
    const lista = Array.isArray(res.data?.data) ? res.data.data : []
    estudiantes.value = lista

    if (res.data?.meta) {
      meta.value = res.data.meta
    }

    sincronizarFotosEnCache(lista)

    // Quitar el indicador de carga antes de nextTick() para que las filas existan en el DOM al observarlas
    if (!silencioso) {
      cargandoLista.value = false
    }

    await nextTick()
    observarAvataresVisibles()

    if (!silencioso) {
      pollingLista.registrarCargaManual(nuevoEtag)
    }

    return { status: 200, etag: nuevoEtag }
  } catch (err) {
    logger.warn('Error al cargar estudiantes asignados:', err?.message)
    if (!silencioso) {
      emit('feedback', 'error', err.response?.data?.mensaje || 'No se pudo cargar la lista de estudiantes asignados.')
      return null
    }
    throw err
  } finally {
    if (!silencioso) {
      cargandoLista.value = false
    }
  }
}

const pollingLista = crearControladorPolling({
  estaActivo: () => props.activo,
  tieneSesion: () => Boolean(authStorage.getToken()),
  alConsultar: async ({ etag, silencioso }) => cargarEstudiantes({ silencioso, etag })
})

const limpiarFiltros = () => {
  search.value = ''
  areaSeleccionada.value = ''
  faseSeleccionada.value = ''
  supervisorSeleccionado.value = ''
  paginaActual.value = 1
  clearTimeout(timerBusqueda)
  cargarEstudiantes({ resetEtag: true })
}

const irAPagina = (nuevaPagina) => {
  if (nuevaPagina < 1 || nuevaPagina > meta.value.ultima_pagina || cargandoLista.value) {
    return
  }
  paginaActual.value = nuevaPagina
  cargarEstudiantes({ resetEtag: true })
}

watch(search, () => {
  clearTimeout(timerBusqueda)
  timerBusqueda = setTimeout(() => {
    paginaActual.value = 1
    cargarEstudiantes({ resetEtag: true })
  }, 300)
})

watch([areaSeleccionada, faseSeleccionada, supervisorSeleccionado], () => {
  paginaActual.value = 1
  cargarEstudiantes({ resetEtag: true })
})

watch(
  () => props.activo,
  async (estaActiva) => {
    if (estaActiva) {
      await nextTick()
      observarAvataresVisibles()
      pollingLista.reanudar({ inmediato: true })
    } else {
      desconectarObservador()
      pollingLista.pausar()
    }
  }
)

const buscarInmediato = () => {
  clearTimeout(timerBusqueda)
  paginaActual.value = 1
  cargarEstudiantes({ resetEtag: true })
}

const obtenerFotoSrc = (est) => {
  if (!est?.foto_url || fotosConError.value[est.foto_url]) {
    return ''
  }
  return fotosUiMap.value[est.foto_url] || cacheFotosSupervision.obtener(est.foto_url) || ''
}

onMounted(async () => {
  await Promise.all([cargarCatalogos(), cargarEstudiantes({ resetEtag: true })])
  pollingLista.iniciar({ consultarInmediato: false })
})

onUnmounted(() => {
  clearTimeout(timerBusqueda)
  pollingLista.detener()
  desconectarObservador()
})

defineExpose({
  recargar: async () => {
    await Promise.all([cargarCatalogos(), cargarEstudiantes({ resetEtag: true })])
  }
})
</script>

<template>
  <div class="space-y-5">
    <!-- TARJETA ENCABEZADO -->
    <section class="bg-white rounded-[16px] px-6 py-5 border border-gray-200/80 shadow-xs">
      <div class="flex flex-wrap items-baseline gap-3">
        <h2
          class="text-[26px] lg:text-[28px] font-normal text-black leading-tight"
          style="font-family: 'Lora', Georgia, serif;"
        >
          Estudiantes asignados
        </h2>
        <span
          class="text-[24px] lg:text-[26px] font-normal text-[#000B58] leading-tight"
          style="font-family: 'Lora', Georgia, serif;"
        >
          {{ meta.total_asignados }}
        </span>
      </div>
      <p class="text-[13px] text-gray-600 mt-1">
        Consultar los estudiantes asignados
      </p>
    </section>

    <!-- TARJETA DE BÚSQUEDA Y FILTROS -->
    <section class="bg-white rounded-[16px] px-6 py-5 border border-gray-200/80 shadow-xs">
      <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-end">
        <!-- Búsqueda rápida -->
        <div :class="esVicedecano ? 'lg:col-span-5' : 'lg:col-span-6'">
          <label for="estudiantes-busqueda" class="block text-xs text-gray-400 font-normal mb-1.5">
            Búsqueda rápida
          </label>
          <div class="relative">
            <input
              id="estudiantes-busqueda"
              v-model="search"
              type="search"
              placeholder="Buscar"
              @keyup.enter="buscarInmediato"
              class="w-full rounded-full border-[1.5px] border-[#005596] pl-4 pr-10 py-2 text-sm text-gray-800 placeholder:text-[#005596]/70 bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
            />
            <span
              aria-hidden="true"
              class="pointer-events-none absolute right-3.5 top-1/2 -translate-y-1/2 text-[#005596]"
            >
              <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="7" />
                <path d="M20 20L16.65 16.65" stroke-linecap="round" />
              </svg>
            </span>
          </div>
        </div>

        <!-- Filtro por área de pasantía -->
        <div class="lg:col-span-3">
          <label for="estudiantes-filtro-area" class="block text-xs text-gray-400 font-normal mb-1.5">
            Buscar por área de pasantía
          </label>
          <div class="relative">
            <select
              id="estudiantes-filtro-area"
              v-model="areaSeleccionada"
              :disabled="cargandoCatalogos"
              class="w-full appearance-none rounded-lg border border-gray-300 bg-white pl-3.5 pr-9 py-2 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58] cursor-pointer"
            >
              <option value="">Seleccionar</option>
              <option
                v-for="area in areasFiltro"
                :key="area.valor"
                :value="area.valor"
              >
                {{ area.etiqueta }}
              </option>
              <option value="todos">Todos</option>
            </select>
            <span
              aria-hidden="true"
              class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 inline-block w-4 h-4 text-black"
              :style="estiloIconoMascara(iconoFlechaFiltro)"
            />
          </div>
        </div>

        <!-- Filtro por fases -->
        <div :class="esVicedecano ? 'lg:col-span-2' : 'lg:col-span-3'">
          <label for="estudiantes-filtro-fase" class="block text-xs text-gray-400 font-normal mb-1.5">
            Buscar por fases
          </label>
          <div class="relative">
            <select
              id="estudiantes-filtro-fase"
              v-model="faseSeleccionada"
              :disabled="cargandoCatalogos"
              class="w-full appearance-none rounded-lg border border-gray-300 bg-white pl-3.5 pr-9 py-2 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58] cursor-pointer"
            >
              <option value="">Ver todos</option>
              <option
                v-for="fase in fasesCatalogo"
                :key="fase.codigo"
                :value="fase.codigo"
              >
                {{ fase.etiqueta }}
              </option>
            </select>
            <span
              aria-hidden="true"
              class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 inline-block w-4 h-4 text-black"
              :style="estiloIconoMascara(iconoFlechaFiltro)"
            />
          </div>
        </div>

        <!-- Filtro adicional de supervisor (exclusivo Vicedecano) -->
        <div v-if="esVicedecano" class="lg:col-span-2">
          <label for="estudiantes-filtro-supervisor" class="block text-xs text-gray-400 font-normal mb-1.5">
            Supervisor
          </label>
          <div class="relative">
            <select
              id="estudiantes-filtro-supervisor"
              v-model="supervisorSeleccionado"
              class="w-full appearance-none rounded-lg border border-gray-300 bg-white pl-3.5 pr-9 py-2 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58] cursor-pointer"
            >
              <option value="">Todos</option>
              <option
                v-for="sup in supervisoresFiltro"
                :key="sup.user_id || sup.correo"
                :value="sup.user_id ? String(sup.user_id) : ''"
                :disabled="!sup.user_id"
              >
                {{ sup.nombre_completo }}
              </option>
            </select>
            <span
              aria-hidden="true"
              class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 inline-block w-4 h-4 text-black"
              :style="estiloIconoMascara(iconoFlechaFiltro)"
            />
          </div>
        </div>
      </div>
    </section>

    <!-- LISTADO PRINCIPAL -->
    <section ref="contenedorListadoRef" class="bg-white rounded-[16px] border border-gray-200/80 shadow-xs overflow-hidden">
      <div v-if="cargandoLista" class="py-12 px-6 text-center text-sm text-gray-500">
        Cargando estudiantes asignados...
      </div>

      <div
        v-else-if="estudiantes.length === 0"
        class="py-12 px-6 text-center space-y-3"
      >
        <p class="text-sm text-gray-500">
          No se encontraron estudiantes asignados con los filtros seleccionados.
        </p>
        <button
          v-if="hayFiltrosActivos"
          type="button"
          @click="limpiarFiltros"
          class="px-4 py-2 text-xs font-semibold rounded-lg border border-[#000B58] text-[#000B58] hover:bg-[#000B58]/5 cursor-pointer"
        >
          Limpiar filtros
        </button>
      </div>

      <template v-else>
        <!-- TABLA EN ESCRITORIO (>= 1024px) -->
        <div class="hidden lg:block overflow-x-auto">
          <table class="w-full table-fixed text-left border-collapse text-sm">
            <colgroup v-if="esVicedecano">
              <col class="w-[16%]" />
              <col class="w-[14%]" />
              <col class="w-[11%]" />
              <col class="w-[10%]" />
              <col class="w-[11%]" />
              <col class="w-[11%]" />
              <col class="w-[14%]" />
              <col class="w-[13%]" />
            </colgroup>
            <colgroup v-else>
              <col class="w-[18%]" />
              <col class="w-[16%]" />
              <col class="w-[12%]" />
              <col class="w-[11%]" />
              <col class="w-[12%]" />
              <col class="w-[17%]" />
              <col class="w-[14%]" />
            </colgroup>
            <thead>
              <tr class="border-b border-gray-200 text-xs font-normal text-gray-400">
                <th class="py-4 pl-4 pr-2 xl:pl-6 xl:pr-3 align-middle text-left">Estudiante</th>
                <th class="py-4 px-1.5 xl:px-3 align-middle text-left">Correo</th>
                <th class="py-4 px-1.5 xl:px-3 align-middle text-left leading-tight">Área de pasantía</th>
                <th class="py-4 px-1.5 xl:px-3 align-middle text-left">Empresa</th>
                <th class="py-4 px-1.5 xl:px-3 align-middle text-left">Encargado</th>
                <th v-if="esVicedecano" class="py-4 px-1.5 xl:px-3 align-middle text-left">Supervisor</th>
                <th class="py-4 px-1.5 xl:px-3 align-middle text-left">Fase actual</th>
                <th class="py-4 pl-1.5 pr-3 xl:pl-3 xl:pr-6 align-middle text-center">Acción</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
              <tr
                v-for="est in estudiantes"
                :key="est.pasante_id"
                class="hover:bg-gray-50/70 transition-colors"
              >
                <td class="py-4 pl-4 pr-2 xl:pl-6 xl:pr-3 align-middle text-left">
                  <div class="flex items-center gap-2.5 xl:gap-3 min-w-0">
                    <div
                      :data-foto-url="est.foto_url || ''"
                      class="w-9 h-9 xl:w-11 xl:h-11 rounded-full overflow-hidden shrink-0 flex items-center justify-center bg-gray-100 border border-gray-200"
                    >
                      <img
                        v-if="obtenerFotoSrc(est)"
                        :src="obtenerFotoSrc(est)"
                        :alt="est.nombre"
                        class="w-full h-full object-cover"
                        @error="fotosConError = { ...fotosConError, [est.foto_url]: true }"
                      />
                      <span
                        v-else
                        aria-hidden="true"
                        class="inline-block w-9 h-9 xl:w-11 xl:h-11 text-black"
                        :style="estiloIconoMascara(iconoPersona)"
                      />
                    </div>
                    <div
                      class="min-w-0 flex-1 text-[12px] xl:text-[13px] font-normal text-gray-800 leading-snug line-clamp-2 break-words"
                      :title="est.nombre"
                    >
                      {{ est.nombre }}
                    </div>
                  </div>
                </td>
                <td class="py-4 px-1.5 xl:px-3 align-middle text-left text-[12px] xl:text-[13px] text-gray-700">
                  <div
                    class="line-clamp-2 break-words leading-snug"
                    :title="est.correo"
                  >
                    <template v-if="est.correo && est.correo.includes('@')">
                      {{ est.correo.slice(0, est.correo.indexOf('@')) }}<wbr />{{ est.correo.slice(est.correo.indexOf('@')) }}
                    </template>
                    <template v-else>{{ est.correo }}</template>
                  </div>
                </td>
                <td class="py-4 px-1.5 xl:px-3 align-middle text-left text-[12px] xl:text-[13px] text-gray-700">
                  <div
                    class="line-clamp-2 break-words leading-snug"
                    :title="est.area"
                  >
                    {{ est.area }}
                  </div>
                </td>
                <td class="py-4 px-1.5 xl:px-3 align-middle text-left text-[12px] xl:text-[13px] text-gray-700">
                  <div
                    class="line-clamp-2 break-words leading-snug"
                    :title="est.empresa"
                  >
                    {{ est.empresa }}
                  </div>
                </td>
                <td class="py-4 px-1.5 xl:px-3 align-middle text-left text-[12px] xl:text-[13px] text-gray-700">
                  <div
                    v-if="est.encargado"
                    class="line-clamp-2 break-words leading-snug"
                    :title="est.encargado"
                  >
                    {{ est.encargado }}
                  </div>
                  <span v-else class="text-gray-400">Sin registrar</span>
                </td>
                <td v-if="esVicedecano" class="py-4 px-1.5 xl:px-3 align-middle text-left text-[12px] xl:text-[13px] text-gray-700">
                  <div
                    class="line-clamp-2 break-words leading-snug"
                    :title="est.supervisor"
                  >
                    {{ est.supervisor || 'Sin dato' }}
                  </div>
                </td>
                <td class="py-4 px-1.5 xl:px-3 align-middle text-left">
                  <span
                    class="inline-flex items-center max-w-full px-2 xl:px-2.5 2xl:px-3 py-1 rounded-full border border-gray-300 bg-white text-[11px] xl:text-xs text-gray-700 whitespace-nowrap"
                    :title="est.fase?.etiqueta || 'Fase 1: Inicio'"
                  >
                    {{ est.fase?.etiqueta || 'Fase 1: Inicio' }}
                  </span>
                </td>
                <td class="py-4 pl-1.5 pr-3 xl:pl-3 xl:pr-6 align-middle text-center">
                  <button
                    type="button"
                    @click="emit('ver-detalle', est.pasante_id)"
                    class="inline-flex items-center justify-center gap-1.5 px-2.5 xl:px-3.5 py-1.5 rounded-full bg-[#000B58] hover:bg-[#001489] text-white text-[11px] xl:text-xs font-normal transition cursor-pointer whitespace-nowrap"
                  >
                    <svg aria-hidden="true" class="w-3 h-3 xl:w-3.5 xl:h-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                      <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z" stroke-linecap="round" stroke-linejoin="round" />
                      <circle cx="12" cy="12" r="3" />
                    </svg>
                    <span>ver detalles</span>
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- TARJETAS EN MÓVIL Y TABLET (< 1024px) -->
        <div class="lg:hidden divide-y divide-gray-200">
          <article
            v-for="est in estudiantes"
            :key="'card-' + est.pasante_id"
            class="p-4 space-y-3 bg-white"
          >
            <div class="flex items-start justify-between gap-3">
              <div class="flex items-center gap-3 min-w-0">
                <div
                  :data-foto-url="est.foto_url || ''"
                  class="w-11 h-11 rounded-full overflow-hidden shrink-0 flex items-center justify-center bg-gray-100 border border-gray-200"
                >
                  <img
                    v-if="obtenerFotoSrc(est)"
                    :src="obtenerFotoSrc(est)"
                    :alt="est.nombre"
                    class="w-full h-full object-cover"
                    @error="fotosConError = { ...fotosConError, [est.foto_url]: true }"
                  />
                  <span
                    v-else
                    aria-hidden="true"
                    class="inline-block w-11 h-11 text-black"
                    :style="estiloIconoMascara(iconoPersona)"
                  />
                </div>
                <div class="min-w-0">
                  <div class="text-sm font-semibold text-gray-900 truncate">{{ est.nombre }}</div>
                  <div class="text-xs text-gray-500 break-all">{{ est.correo }}</div>
                </div>
              </div>
              <span class="inline-flex items-center px-2.5 py-1 rounded-full border border-gray-300 bg-white text-[11px] text-gray-700 shrink-0">
                {{ est.fase?.etiqueta || 'Fase 1: Inicio' }}
              </span>
            </div>

            <div class="grid grid-cols-2 gap-2 text-xs text-gray-700 bg-gray-50/80 rounded-xl p-3 border border-gray-100">
              <div>
                <span class="text-gray-400 block">Área de pasantía</span>
                <span class="font-medium text-gray-800">{{ est.area }}</span>
              </div>
              <div>
                <span class="text-gray-400 block">Empresa</span>
                <span class="font-medium text-gray-800">{{ est.empresa }}</span>
              </div>
              <div>
                <span class="text-gray-400 block">Encargado</span>
                <span v-if="est.encargado" class="font-medium text-gray-800">{{ est.encargado }}</span>
                <span v-else class="text-gray-400">Sin registrar</span>
              </div>
              <div v-if="esVicedecano">
                <span class="text-gray-400 block">Supervisor</span>
                <span class="font-medium text-gray-800">{{ est.supervisor || 'Sin dato' }}</span>
              </div>
              <div>
                <span class="text-gray-400 block">Fecha de inicio</span>
                <span class="font-medium text-gray-800">{{ est.fecha_inicio || 'Sin dato' }}</span>
              </div>
            </div>

            <button
              type="button"
              @click="emit('ver-detalle', est.pasante_id)"
              class="w-full min-h-[42px] inline-flex items-center justify-center gap-2 px-4 py-2 rounded-full bg-[#000B58] hover:bg-[#001489] text-white text-xs font-medium transition cursor-pointer"
            >
              <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z" stroke-linecap="round" stroke-linejoin="round" />
                <circle cx="12" cy="12" r="3" />
              </svg>
              <span>ver detalles</span>
            </button>
          </article>
        </div>

        <!-- PAGINACIÓN -->
        <div class="px-6 py-4 border-t border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs text-gray-600">
          <span>
            Mostrando {{ estudiantes.length }} de {{ meta.total_filtrado }} estudiantes asignados
          </span>
          <div class="flex items-center gap-2">
            <button
              type="button"
              :disabled="meta.pagina <= 1 || cargandoLista"
              @click="irAPagina(meta.pagina - 1)"
              class="px-3 py-1.5 rounded-lg border border-gray-300 bg-white font-semibold disabled:opacity-40 cursor-pointer"
            >
              Anterior
            </button>
            <span>Página {{ meta.pagina }} de {{ meta.ultima_pagina }}</span>
            <button
              type="button"
              :disabled="meta.pagina >= meta.ultima_pagina || cargandoLista"
              @click="irAPagina(meta.pagina + 1)"
              class="px-3 py-1.5 rounded-lg border border-gray-300 bg-white font-semibold disabled:opacity-40 cursor-pointer"
            >
              Siguiente
            </button>
          </div>
        </div>
      </template>
    </section>
  </div>
</template>
