<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import { cacheFotosSupervision } from '../utils/fotoCache'
import { construirConfigPolling, crearControladorPolling, extraerEtagCabecera } from '../utils/pollingEnVivo'
import { sanitizarUrlSegura, dispararEnlaceSeguro } from '../utils/url'
import {
  acortarUrlPortafolio,
  formatearFechaExpediente,
  formatearItemCv,
  obtenerClaseBadgeHistorial
} from '../utils/supervision'
import iconoPersona from '../assets/icons/persona.svg'
import iconoHistorial from '../assets/icons/historial.svg'
import iconoEnlaceCadena from '../assets/icons/enlace-cadena.svg'
import iconoAbrirEnlace from '../assets/icons/abrir-enlace.svg'

const props = defineProps({
  pasanteId: {
    type: Number,
    required: true
  }
})

const emit = defineEmits(['volver', 'sin-acceso', 'feedback'])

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

const obtenerConfigAuth = () => ({
  headers: {
    Authorization: `Bearer ${authStorage.getToken()}`
  }
})

const cargando = ref(false)
const noEncontrado = ref(false)
const expediente = ref(null)
const fotoBlobUrl = ref('')
const fotoUrlActual = ref('')
const errorFoto = ref(false)

const sincronizarFotoExpediente = async (url) => {
  errorFoto.value = false
  if (!url) {
    fotoUrlActual.value = ''
    fotoBlobUrl.value = ''
    return
  }

  if (fotoUrlActual.value === url && fotoBlobUrl.value) {
    return
  }

  fotoUrlActual.value = url
  fotoBlobUrl.value = ''

  // Reutilizar caché compartida de la lista si la versión ya está cargada
  const enCache = cacheFotosSupervision.obtener(url)
  if (enCache) {
    fotoBlobUrl.value = enCache
    return
  }

  const blob = await cacheFotosSupervision.solicitar(url)
  if (blob) {
    fotoBlobUrl.value = blob
  } else {
    errorFoto.value = true
  }
}

const cargarExpediente = async ({ silencioso = false, etag = null, resetEtag = false } = {}) => {
  if (!props.pasanteId || props.pasanteId <= 0) {
    noEncontrado.value = true
    return { detenerPolling: true }
  }

  if (!silencioso) {
    cargando.value = true
    noEncontrado.value = false
  }
  try {
    const res = await axios.get(
      `/api/supervision/estudiantes/${props.pasanteId}`,
      construirConfigPolling(authStorage.getToken(), {
        etag: resetEtag ? null : etag
      })
    )
    if (res.status === 304) {
      return { status: 304, etag }
    }

    const nuevoEtag = extraerEtagCabecera(res.headers)
    const datos = res.data?.data || null
    if (!datos) {
      if (expediente.value !== null) {
        emit('sin-acceso', 'Ya no tienes acceso a este estudiante')
      } else {
        noEncontrado.value = true
      }
      return { detenerPolling: true }
    }

    expediente.value = datos
    await sincronizarFotoExpediente(datos.foto_url)

    if (!silencioso) {
      pollingExpediente.registrarCargaManual(nuevoEtag)
    }

    return { status: 200, etag: nuevoEtag }
  } catch (err) {
    logger.warn('No se pudo cargar el expediente del pasante:', err?.message)
    const status = err.response?.status
    const codigo = err.response?.data?.codigo

    if (status === 404 || (status === 403 && codigo !== 'CUENTA_INACTIVA')) {
      if (expediente.value !== null) {
        emit('sin-acceso', 'Ya no tienes acceso a este estudiante')
      } else {
        noEncontrado.value = true
      }
      return { detenerPolling: true }
    }

    if (!silencioso) {
      emit('feedback', 'error', err.response?.data?.mensaje || 'No fue posible cargar el expediente.')
      return null
    }
    throw err
  } finally {
    if (!silencioso) {
      cargando.value = false
    }
  }
}

const pollingExpediente = crearControladorPolling({
  estaActivo: () => Boolean(props.pasanteId && props.pasanteId > 0),
  tieneSesion: () => Boolean(authStorage.getToken()),
  alConsultar: async ({ etag, silencioso }) => cargarExpediente({ silencioso, etag })
})

const formatearLista = (arr) => {
  if (!Array.isArray(arr)) return []
  return arr.map((item) => formatearItemCv(item)).filter(Boolean)
}

const educacionItems = computed(() => formatearLista(expediente.value?.cv?.educacion))
const idiomasItems = computed(() => formatearLista(expediente.value?.cv?.idiomas))
const conocimientosItems = computed(() => formatearLista(expediente.value?.cv?.conocimientos))
const valoresItems = computed(() => formatearLista(expediente.value?.cv?.valores))
const certificadosItems = computed(() => formatearLista(expediente.value?.cv?.certificados))
const logrosItems = computed(() => formatearLista(expediente.value?.cv?.logros))

const tarjetasPortafolio = computed(() => {
  const port = expediente.value?.portafolio || {}
  const base = [
    { clave: 'github', etiqueta: 'Github', raw: port.github || null },
    { clave: 'linkedin', etiqueta: 'Linkedin', raw: port.linkedin || null },
    { clave: 'web', etiqueta: 'Portafolio web', raw: port.web || null }
  ]

  const principales = base.map((slot) => {
    const href = sanitizarUrlSegura(slot.raw)
    return {
      ...slot,
      href,
      texto: href ? acortarUrlPortafolio(href) : 'Sin dato'
    }
  })

  const usadas = new Set(principales.map((p) => p.href).filter(Boolean))
  const extras = Array.isArray(port.enlaces)
    ? port.enlaces
        .map((e) => {
          const href = sanitizarUrlSegura(e?.url)
          if (!href || usadas.has(href)) return null
          usadas.add(href)
          return {
            clave: `extra-${e.id}`,
            etiqueta: e.titulo || 'Enlace',
            href,
            texto: acortarUrlPortafolio(href)
          }
        })
        .filter(Boolean)
    : []

  return [...principales, ...extras]
})

const abrirEnlace = (href) => {
  if (typeof href !== 'string' || href === '') return
  dispararEnlaceSeguro({ href, target: '_blank' })
}

const esEstadoAprobado = (estado) => {
  const s = String(estado || '').trim().toLowerCase()
  return s === 'aprobado' || s === 'aprobada' || s === 'completado'
}

watch(
  () => props.pasanteId,
  () => {
    expediente.value = null
    fotoUrlActual.value = ''
    fotoBlobUrl.value = ''
    cargarExpediente({ resetEtag: true })
  }
)

onMounted(async () => {
  await cargarExpediente({ resetEtag: true })
  pollingExpediente.iniciar({ consultarInmediato: false })
})

onUnmounted(() => {
  pollingExpediente.detener()
})
</script>

<template>
  <div class="space-y-5">
    <!-- ESTADO DE CARGA -->
    <section
      v-if="cargando"
      class="bg-white rounded-[16px] p-10 border border-gray-200/80 shadow-xs text-center text-sm text-gray-500"
    >
      Cargando expediente del estudiante...
    </section>

    <!-- NO ENCONTRADO / SIN PERMISO -->
    <section
      v-else-if="noEncontrado || !expediente"
      class="bg-white rounded-[16px] p-8 border border-gray-200/80 shadow-xs text-center space-y-4"
    >
      <p class="text-sm text-gray-600">Expediente no encontrado.</p>
      <button
        type="button"
        @click="emit('volver')"
        class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-[#000B58] text-[#000B58] text-xs font-semibold hover:bg-[#000B58]/5 cursor-pointer"
      >
        <span aria-hidden="true">←</span>
        <span>Volver a Estudiantes asignados</span>
      </button>
    </section>

    <template v-else>
      <!-- TARJETA SUPERIOR DEL EXPEDIENTE -->
      <section class="bg-white rounded-[16px] px-6 py-5 border border-gray-200/80 shadow-xs">
        <div class="mb-3">
          <button
            type="button"
            @click="emit('volver')"
            aria-label="Volver a Estudiantes asignados"
            class="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-[#000B58] transition-colors cursor-pointer py-1 pr-2"
          >
            <span aria-hidden="true" class="text-lg leading-none">←</span>
            <span class="text-xs font-medium">Volver</span>
          </button>
        </div>

        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-5">
          <!-- Foto e información principal -->
          <div class="flex flex-col sm:flex-row sm:items-center gap-5 min-w-0">
            <div class="w-24 h-24 sm:w-28 sm:h-28 rounded-full overflow-hidden shrink-0 flex items-center justify-center bg-gray-100 border border-gray-200">
              <img
                v-if="fotoBlobUrl && !errorFoto"
                :src="fotoBlobUrl"
                :alt="expediente.nombre"
                class="w-full h-full object-cover"
                @error="errorFoto = true"
              />
              <span
                v-else
                aria-hidden="true"
                class="inline-block w-24 h-24 text-black"
                :style="estiloIconoMascara(iconoPersona)"
              />
            </div>

            <div class="min-w-0">
              <h2 class="text-[22px] sm:text-[24px] font-bold text-black leading-snug">
                {{ expediente.nombre }}
              </h2>
              <p class="text-[13px] sm:text-sm text-gray-800 mt-0.5">
                {{ expediente.subtitulo || 'Sin dato' }}
              </p>

              <div class="mt-2.5 space-y-1 text-xs sm:text-[13px] text-gray-800">
                <div class="flex items-center gap-2">
                  <span
                    aria-hidden="true"
                    class="inline-block w-4 h-4 text-black shrink-0"
                    :style="estiloIconoMascara(iconoPersona)"
                  />
                  <span>Supervisor: {{ expediente.supervisor || 'Sin dato' }}</span>
                </div>
                <div class="flex items-center gap-2">
                  <span
                    aria-hidden="true"
                    class="inline-block w-4 h-4 text-black shrink-0"
                    :style="estiloIconoMascara(iconoPersona)"
                  />
                  <span>
                    Encargado en la empresa:
                    <template v-if="expediente.encargado">{{ expediente.encargado }}</template>
                    <span v-else class="text-gray-400">Sin registrar</span>
                  </span>
                </div>
                <div class="flex items-center gap-2">
                  <svg aria-hidden="true" class="w-4 h-4 text-black shrink-0" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M10 4h4a2 2 0 0 1 2 2v1h4a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h4V6a2 2 0 0 1 2-2Zm0 3h4V6h-4v1Z" />
                  </svg>
                  <span>Empresa: {{ expediente.empresa || 'Sin dato' }}</span>
                </div>
                <div class="flex items-center gap-2">
                  <svg aria-hidden="true" class="w-4 h-4 text-black shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <path d="M4 6h16M4 12h10M4 18h14" stroke-linecap="round" />
                  </svg>
                  <span>Área de pasantía: {{ expediente.area || 'Sin dato' }}</span>
                </div>
              </div>
            </div>
          </div>

          <!-- Fase actual y Fecha de inicio -->
          <div class="bg-[#F6F8FC] border border-gray-200/80 rounded-[12px] p-4 flex flex-wrap gap-4 items-center shrink-0">
            <div>
              <div class="text-[11px] text-gray-400 mb-1">Fase actual</div>
              <span class="inline-block bg-white border border-gray-300 rounded-md px-3 py-1.5 text-xs text-gray-700 whitespace-nowrap">
                {{ expediente.fase?.etiqueta || 'Fase 1: Inicio' }}
              </span>
            </div>
            <div>
              <div class="text-[11px] text-gray-400 mb-1">Fecha de inicio</div>
              <span class="inline-block bg-white border border-gray-300 rounded-md px-3 py-1.5 text-xs font-medium text-[#000B58] whitespace-nowrap">
                {{ formatearFechaExpediente(expediente.fecha_inicio) }}
              </span>
            </div>
          </div>
        </div>
      </section>

      <!-- CUERPO PRINCIPAL DE DOS COLUMNAS -->
      <section class="bg-white rounded-[16px] p-6 border border-gray-200/80 shadow-xs">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
          <!-- COLUMNA IZQUIERDA: CONTACTO Y CURRICULUM VITAE -->
          <div class="lg:col-span-7 space-y-6 text-[13px] text-gray-800">
            <!-- Contacto + Educación e Idiomas -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
              <div class="space-y-4">
                <div>
                  <div class="flex items-center gap-2 text-[#000B58] font-medium">
                    <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                      <path d="M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7Zm0 9.5a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5Z" />
                    </svg>
                    <span>Dirección:</span>
                  </div>
                  <p class="mt-0.5 pl-6 text-gray-800">{{ expediente.contacto?.direccion || 'Sin dato' }}</p>
                </div>

                <div>
                  <div class="flex items-center gap-2 text-[#000B58] font-medium">
                    <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                      <path d="M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2Zm0 3.2V17h16V8.2l-8 5-8-5Zm8 2.8 7.5-4H4.5l7.5 4Z" />
                    </svg>
                    <span>Email:</span>
                  </div>
                  <p class="mt-0.5 pl-6 text-gray-800 break-all">{{ expediente.contacto?.email || 'Sin dato' }}</p>
                </div>

                <div>
                  <div class="flex items-center gap-2 text-[#000B58] font-medium">
                    <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                      <path d="M6.62 10.79a15.05 15.05 0 0 0 6.59 6.59l2.2-2.2a1 1 0 0 1 1.01-.24c1.12.37 2.33.57 3.58.57a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1C10.61 21 3 13.39 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.46.57 3.58a1 1 0 0 1-.25 1.01l-2.2 2.2Z" />
                    </svg>
                    <span>Teléfono:</span>
                  </div>
                  <p class="mt-0.5 pl-6 text-gray-800">{{ expediente.contacto?.telefono || 'Sin dato' }}</p>
                </div>
              </div>

              <div class="space-y-4">
                <div>
                  <div class="flex items-center gap-2 text-[#000B58] font-medium">
                    <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                      <path d="M12 3 1 9l11 6 9-4.91V17h2V9L12 3Zm-7 8.18V16l7 3.82 7-3.82v-4.82L12 15l-7-3.82Z" />
                    </svg>
                    <span>Educación:</span>
                  </div>
                  <ul v-if="educacionItems.length > 0" class="mt-1 pl-6 space-y-1 text-gray-800">
                    <li v-for="(ed, idx) in educacionItems" :key="'ed-' + idx">{{ ed }}</li>
                  </ul>
                  <p v-else class="mt-1 pl-6 text-gray-800">
                    {{ expediente.subtitulo && expediente.subtitulo !== 'Sin dato' ? expediente.subtitulo : 'Sin dato' }}
                  </p>
                </div>

                <div>
                  <div class="flex items-center gap-2 text-[#000B58] font-medium">
                    <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                      <path d="M5 3h9l1 2h5v9h-7l-1-2H7v9H5V3Z" />
                    </svg>
                    <span>Idiomas:</span>
                  </div>
                  <ul v-if="idiomasItems.length > 0" class="mt-1 pl-6 space-y-0.5 text-gray-800">
                    <li v-for="(idioma, idx) in idiomasItems" :key="'id-' + idx">– {{ idioma }}</li>
                  </ul>
                  <p v-else class="mt-1 pl-6 text-gray-500">Sin dato</p>
                </div>
              </div>
            </div>

            <!-- Sobre mí -->
            <div>
              <div class="flex items-center gap-2 text-[#000B58] font-medium">
                <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                  <path d="M4 3h16a1 1 0 0 1 1 1v16a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Zm3 5v2h10V8H7Zm0 4v2h10v-2H7Zm0 4v2h6v-2H7Z" />
                </svg>
                <span>Sobre mí:</span>
              </div>
              <p class="mt-1 text-gray-800 leading-relaxed">
                {{ expediente.cv?.sobre_mi || 'Sin dato' }}
              </p>
            </div>

            <!-- Conocimientos y Valores profesionales -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
              <div>
                <div class="flex items-center gap-2 text-[#000B58] font-medium">
                  <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M10 4h4a2 2 0 0 1 2 2v1h4a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h4V6a2 2 0 0 1 2-2Z" />
                  </svg>
                  <span>Conocimientos</span>
                </div>
                <ul v-if="conocimientosItems.length > 0" class="mt-1.5 space-y-1 text-gray-800">
                  <li v-for="(con, idx) in conocimientosItems" :key="'con-' + idx">– {{ con }}</li>
                </ul>
                <p v-else class="mt-1.5 text-gray-500">Sin dato</p>
              </div>

              <div>
                <div class="flex items-center gap-2 text-[#000B58] font-medium">
                  <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                    <path d="M12 2a4 4 0 0 1 3.74 5.42A4 4 0 0 1 20 12a4 4 0 0 1-5.42 3.74A4 4 0 0 1 12 22a4 4 0 0 1-3.74-5.42A4 4 0 0 1 4 12a4 4 0 0 1 5.42-3.74A4 4 0 0 1 12 2Z" />
                  </svg>
                  <span>Valores profesionales:</span>
                </div>
                <ul v-if="valoresItems.length > 0" class="mt-1.5 space-y-1 text-gray-800">
                  <li v-for="(val, idx) in valoresItems" :key="'val-' + idx">– {{ val }}</li>
                </ul>
                <p v-else class="mt-1.5 text-gray-500">Sin dato</p>
              </div>
            </div>

            <!-- Certificados -->
            <div>
              <div class="flex items-center gap-2 text-[#000B58] font-medium">
                <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                  <path d="M10 4h4a2 2 0 0 1 2 2v1h4a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h4V6a2 2 0 0 1 2-2Z" />
                </svg>
                <span>Certificados:</span>
              </div>
              <ul v-if="certificadosItems.length > 0" class="mt-1.5 space-y-1 text-gray-800">
                <li v-for="(cert, idx) in certificadosItems" :key="'cert-' + idx">– {{ cert }}</li>
              </ul>
              <p v-else class="mt-1.5 text-gray-500">Sin dato</p>
            </div>

            <!-- Logros -->
            <div>
              <div class="flex items-center gap-2 text-[#000B58] font-medium">
                <svg aria-hidden="true" class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="currentColor">
                  <path d="M12 2a6 6 0 0 0-3.5 10.87L7 22l5-2.5L17 22l-1.5-9.13A6 6 0 0 0 12 2Z" />
                </svg>
                <span>Logros:</span>
              </div>
              <ul v-if="logrosItems.length > 0" class="mt-1.5 space-y-1 text-gray-800">
                <li v-for="(logro, idx) in logrosItems" :key="'log-' + idx">– {{ logro }}</li>
              </ul>
              <p v-else class="mt-1.5 text-gray-500">Sin dato</p>
            </div>
          </div>

          <!-- COLUMNA DERECHA: PORTAFOLIO PROFESIONAL E HISTORIAL DE PROGRESO -->
          <div class="lg:col-span-5 space-y-5">
            <!-- Portafolio profesional -->
            <div class="bg-[#F6F8FC] border border-gray-200/80 rounded-[14px] p-5 space-y-3">
              <div class="flex items-center gap-2 text-[#000B58] font-medium text-sm">
                <span
                  aria-hidden="true"
                  class="inline-block w-5 h-5 text-black shrink-0"
                  :style="estiloIconoMascara(iconoEnlaceCadena)"
                />
                <span>Portafolio profesional</span>
              </div>

              <div class="space-y-2.5">
                <template v-for="item in tarjetasPortafolio" :key="item.clave">
                  <button
                    v-if="item.href"
                    type="button"
                    @click="abrirEnlace(item.href)"
                    :aria-label="`Abrir ${item.etiqueta}: ${item.texto}`"
                    class="w-full text-left flex items-center justify-between gap-3 bg-white border border-gray-200 hover:border-[#000B58]/50 rounded-lg px-3.5 py-2.5 text-xs transition-colors group cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#000B58]/40"
                  >
                    <span class="font-medium text-gray-900 shrink-0">{{ item.etiqueta }}</span>
                    <span class="flex items-center gap-2 min-w-0">
                      <span class="text-gray-600 truncate">{{ item.texto }}</span>
                      <span
                        aria-hidden="true"
                        class="inline-block w-3.5 h-3.5 text-gray-400 group-hover:text-[#000B58] shrink-0"
                        :style="estiloIconoMascara(iconoAbrirEnlace)"
                      />
                    </span>
                  </button>
                  <div
                    v-else
                    class="flex items-center justify-between gap-3 bg-white/80 border border-gray-200 rounded-lg px-3.5 py-2.5 text-xs"
                  >
                    <span class="font-medium text-gray-800 shrink-0">{{ item.etiqueta }}</span>
                    <span class="text-gray-400">Sin dato</span>
                  </div>
                </template>
              </div>
            </div>

            <!-- Historial de progreso -->
            <div class="bg-[#F6F8FC] border border-gray-200/80 rounded-[14px] p-5 space-y-4">
              <div class="flex items-center gap-2 text-[#000B58] font-medium text-sm">
                <span
                  aria-hidden="true"
                  class="inline-block w-5 h-5 text-black shrink-0"
                  :style="estiloIconoMascara(iconoHistorial)"
                />
                <span>Historial de progreso</span>
              </div>

              <p
                v-if="!expediente.historial_progreso || expediente.historial_progreso.length === 0"
                class="text-xs text-gray-500"
              >
                Sin dato
              </p>

              <div v-else class="space-y-4">
                <div v-for="grupo in expediente.historial_progreso" :key="grupo.fecha">
                  <div class="text-sm font-medium text-[#000B58] mb-2">
                    {{ grupo.fecha }}
                  </div>
                  <div class="border-l-2 border-[#000B58]/80 pl-3.5 space-y-2.5">
                    <div
                      v-for="ev in grupo.eventos"
                      :key="ev.id"
                      class="bg-white border border-gray-200 rounded-xl p-3 flex items-center justify-between gap-3 shadow-2xs"
                    >
                      <div class="min-w-0">
                        <div class="text-xs font-semibold text-gray-900 truncate">{{ ev.titulo }}</div>
                        <div class="text-[11px] text-gray-500 mt-0.5">{{ ev.fecha_hora }}</div>
                        <span class="mt-2 inline-block bg-[#EBF0FF] text-[#000B58] text-[11px] font-medium px-3 py-0.5 rounded-full">
                          {{ ev.progreso }}% de progreso
                        </span>
                      </div>

                      <span
                        class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-medium shrink-0"
                        :class="obtenerClaseBadgeHistorial(ev.estado)"
                      >
                        <svg
                          v-if="esEstadoAprobado(ev.estado)"
                          aria-hidden="true"
                          class="w-3.5 h-3.5"
                          viewBox="0 0 24 24"
                          fill="none"
                          stroke="currentColor"
                          stroke-width="2.5"
                        >
                          <path d="M5 13l4 4L19 7" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                        <svg
                          v-else
                          aria-hidden="true"
                          class="w-3.5 h-3.5"
                          viewBox="0 0 24 24"
                          fill="none"
                          stroke="currentColor"
                          stroke-width="2"
                        >
                          <circle cx="12" cy="12" r="9" />
                          <path d="M12 7v5l3 2" stroke-linecap="round" />
                        </svg>
                        <span>{{ ev.estado }}</span>
                      </span>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </section>
    </template>
  </div>
</template>
