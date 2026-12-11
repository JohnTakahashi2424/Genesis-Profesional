<script setup>
import { ref, computed, onMounted, onUnmounted, defineAsyncComponent } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import { normalizarRolUsuario, resolverNavegacionPanel, mapPathToItem, extraerPasanteIdDeRuta, resolverBasePathPanel } from '../utils/routing'
import { navegarHistorial } from '../utils/navegacion'
import { resolverSeccionAyudaDesdePanel } from '../utils/ayuda'
import ProximamenteModulo from './ProximamenteModulo.vue'
import FotoPerfilModal from './FotoPerfilModal.vue'
import VicedecanoAsignacion from './VicedecanoAsignacion.vue'
import SupervisorEstudiantesLista from './SupervisorEstudiantesLista.vue'
import SupervisorExpediente from './SupervisorExpediente.vue'

const AyudaModulo = defineAsyncComponent(() => import('./AyudaModulo.vue'))
const VicedecanoUsuarios = defineAsyncComponent(() => import('./VicedecanoUsuarios.vue'))
import { cargarBlobFotoProtegida, esUrlFotoProtegida } from '../utils/fotoPerfil'
import { cacheFotosSupervision } from '../utils/fotoCache'
import { construirConfigPolling, crearControladorPolling, extraerEtagCabecera } from '../utils/pollingEnVivo'
import {
  calcularMetricasResumen,
  calcularSegmentosDona,
  formatearSaludoPersonal,
  formatearSaludoConTitulo
} from '../utils/supervision'
import logoUgb from '../assets/icons/logo-ugb.webp'
import iconoPanel from '../assets/icons/panel.svg'
import iconoEstudiantes from '../assets/icons/estudiantes.svg'
import iconoProgreso from '../assets/icons/progreso.svg'
import iconoReportes from '../assets/icons/reportes.svg'
import iconoCerrarSesion from '../assets/icons/cerrar-sesion.svg'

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

const props = defineProps({
  rolUsuario: {
    type: String,
    default: 'supervisor'
  }
})

const emit = defineEmits(['logout'])

const usuario = ref(authStorage.getUser())
const itemActivo = ref('inicio')
const menuMovilAbierto = ref(false)

// Datos generales y estado de carga
const cargandoResumen = ref(false)
const resumenCargado = ref(false)
const errorResumen = ref('')
const errorGeneral = ref('')
const mensajeExito = ref('')

const modalFotoAbierto = ref(false)
const fotoPerfilUrl = ref(null)
const fotoPerfilBlobUrl = ref('')
const errorFotoPerfil = ref(false)

const perfil = ref({
  titulo: usuario.value?.titulo || '',
  nombres: usuario.value?.nombres || '',
  apellidos: usuario.value?.apellidos || '',
  nombre_completo: '',
  correo: usuario.value?.correo || '',
  rol: props.rolUsuario || usuario.value?.rol || 'supervisor',
  cargo: '',
  facultad: '',
  foto_url: null
})

const resumenRaw = ref({
  total_asignados: 0,
  en_proceso: 0,
  finalizados: 0,
  porcentaje_asignados: 0,
  porcentaje_en_proceso: 0,
  porcentaje_finalizados: 0
})

const pendientesRevision = ref({ reportes: 0, informes_finales: 0 })
const gestionVicedecano = ref({
  total_supervisores_activos: 0,
  total_pasantes_sistema: 0,
  sin_asignar: 0
})

// Expediente activo (FASE 5)
const pasanteExpedienteId = ref(null)
const ayudaSeccionInicial = ref('')

const abrirAyuda = (seccion = '') => {
  ayudaSeccionInicial.value = typeof seccion === 'string' ? seccion : ''
  navegarA('ayuda')
}

const rolActual = computed(() => {
  return normalizarRolUsuario(props.rolUsuario || perfil.value?.rol || usuario.value?.rol || 'supervisor')
})

const esVicedecano = computed(() => {
  return rolActual.value === 'vice_decano'
})

const tituloCargo = computed(() => {
  if (rolActual.value === 'vice_decano') return 'Vicedecano'
  return 'Supervisor'
})

const nombreCompleto = computed(() => {
  return formatearSaludoConTitulo(perfil.value, usuario.value) || 'Sin dato'
})

const facultadActual = computed(() => {
  const facultad = (perfil.value?.facultad || '').trim()
  if (facultad) return facultad
  return cargandoResumen.value ? '' : 'Sin dato'
})

const inicialesAvatar = computed(() => {
  const base = formatearSaludoPersonal(perfil.value, usuario.value)
  const partes = base.trim().split(/\s+/).filter(Boolean)
  if (partes.length >= 2) {
    return `${partes[0][0]}${partes[1][0]}`.toUpperCase()
  }
  return (partes[0]?.slice(0, 2) || '--').toUpperCase()
})

const metricas = computed(() => calcularMetricasResumen(resumenRaw.value))

const segmentosDona = computed(() => {
  return calcularSegmentosDona(
    metricas.value.porcentaje_finalizados,
    metricas.value.porcentaje_en_proceso,
    46
  )
})

const obtenerConfigAuth = (params = {}) => {
  const token = authStorage.getToken()
  return {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
    params
  }
}

const mostrarFeedback = (tipo, texto) => {
  if (tipo === 'error') {
    errorGeneral.value = texto
    mensajeExito.value = ''
  } else {
    mensajeExito.value = texto
    errorGeneral.value = ''
  }
}

const limpiarFeedback = () => {
  errorGeneral.value = ''
  mensajeExito.value = ''
}

const limpiarBlobFotoPerfil = () => {
  if (fotoPerfilBlobUrl.value && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
    URL.revokeObjectURL(fotoPerfilBlobUrl.value)
  }
  fotoPerfilBlobUrl.value = ''
}

const sincronizarFotoPerfil = async (url) => {
  errorFotoPerfil.value = false
  fotoPerfilUrl.value = url || null
  limpiarBlobFotoPerfil()
  if (!esUrlFotoProtegida(url)) {
    return
  }
  try {
    const token = authStorage.getToken()
    fotoPerfilBlobUrl.value = await cargarBlobFotoProtegida(url, { token, httpClient: axios })
  } catch (err) {
    logger.warn('No se pudo cargar la foto de perfil:', err?.message)
    errorFotoPerfil.value = true
  }
}

const manejarFotoPerfilActualizada = async (nuevaUrl) => {
  await sincronizarFotoPerfil(nuevaUrl)
  if (!nuevaUrl) {
    modalFotoAbierto.value = false
  }
}

const cargarResumen = async ({ silencioso = false, etag = null } = {}) => {
  if (!silencioso) {
    cargandoResumen.value = true
    errorResumen.value = ''
  }
  try {
    const res = await axios.get(
      '/api/supervision/resumen',
      construirConfigPolling(authStorage.getToken(), { etag })
    )
    if (res.status === 304) {
      return { status: 304, etag }
    }

    const nuevoEtag = extraerEtagCabecera(res.headers)
    if (res.data?.perfil) {
      const nuevaFotoUrl = res.data.perfil.foto_url ?? null
      const fotoCambio = Object.prototype.hasOwnProperty.call(res.data.perfil, 'foto_url') &&
        nuevaFotoUrl !== fotoPerfilUrl.value
      perfil.value = { ...perfil.value, ...res.data.perfil }
      if (fotoCambio) {
        await sincronizarFotoPerfil(nuevaFotoUrl)
      }
    }
    if (res.data?.resumen) {
      resumenRaw.value = res.data.resumen
    }
    if (res.data?.pendientes_revision) {
      pendientesRevision.value = res.data.pendientes_revision
    }
    if (res.data?.gestion_vicedecano) {
      gestionVicedecano.value = res.data.gestion_vicedecano
    }
    resumenCargado.value = true
    return { status: 200, etag: nuevoEtag }
  } catch (err) {
    logger.warn('Error al cargar resumen de supervisión:', err?.message)
    if (!silencioso) {
      errorResumen.value = err.response?.data?.mensaje || 'No fue posible cargar el resumen general de supervisión.'
      errorGeneral.value = errorResumen.value
    } else {
      throw err
    }
    return null
  } finally {
    if (!silencioso) {
      cargandoResumen.value = false
    }
  }
}

const pollingResumen = crearControladorPolling({
  estaActivo: () => itemActivo.value === 'inicio',
  tieneSesion: () => Boolean(authStorage.getToken()),
  alConsultar: async ({ etag, silencioso }) => cargarResumen({ silencioso, etag })
})

const obtenerBaseRutaSupervision = () => {
  const base = resolverBasePathPanel(window.location.pathname)
  if (base === '/supervisor' || base === '/vicedecano') return base
  return esVicedecano.value ? '/vicedecano' : '/supervisor'
}

const abrirExpediente = (pasanteId) => {
  const idNumerico = Number(pasanteId)
  if (!Number.isInteger(idNumerico) || idNumerico <= 0) return
  limpiarFeedback()
  pasanteExpedienteId.value = idNumerico
  const destino = `${obtenerBaseRutaSupervision()}/estudiantes/${idNumerico}`
  if (window.location.pathname !== destino) {
    navegarHistorial(destino, { item: 'estudiantes', pasanteId: idNumerico })
  }
}

const volverAListaEstudiantes = () => {
  limpiarFeedback()
  pasanteExpedienteId.value = null
  const destino = `${obtenerBaseRutaSupervision()}/estudiantes`
  if (window.location.pathname !== destino) {
    navegarHistorial(destino, { item: 'estudiantes' })
  }
}

const manejarSinAccesoExpediente = (mensaje) => {
  pasanteExpedienteId.value = null
  const destino = `${obtenerBaseRutaSupervision()}/estudiantes`
  if (window.location.pathname !== destino) {
    navegarHistorial(destino, { item: 'estudiantes' })
  }
  mostrarFeedback('error', mensaje || 'Ya no tienes acceso a este estudiante')
}

const sincronizarPollingResumenSegunVista = (item) => {
  if (item === 'inicio') {
    pollingResumen.reanudar({ inmediato: true })
  } else {
    pollingResumen.pausar()
  }
}

const navegarA = async (item) => {
  limpiarFeedback()
  menuMovilAbierto.value = false
  pasanteExpedienteId.value = null
  const nav = resolverNavegacionPanel({
    item,
    currentPath: window.location.pathname
  })
  itemActivo.value = nav.itemActivo
  if (window.location.pathname !== nav.targetPath) {
    navegarHistorial(nav.targetPath, { item })
  }
  sincronizarPollingResumenSegunVista(nav.itemActivo)
}

const manejarPopState = () => {
  const nuevoItem = mapPathToItem(window.location.pathname)
  itemActivo.value = nuevoItem
  pasanteExpedienteId.value = nuevoItem === 'estudiantes'
    ? extraerPasanteIdDeRuta(window.location.pathname)
    : null
  sincronizarPollingResumenSegunVista(nuevoItem)
}

onMounted(async () => {
  usuario.value = authStorage.getUser()
  const inicial = mapPathToItem(window.location.pathname)
  itemActivo.value = ['inicio', 'estudiantes', 'progreso', 'reportes', 'asignaciones', 'usuarios', 'ayuda'].includes(inicial)
    ? inicial
    : 'inicio'
  pasanteExpedienteId.value = itemActivo.value === 'estudiantes'
    ? extraerPasanteIdDeRuta(window.location.pathname)
    : null
  window.addEventListener('popstate', manejarPopState)

  const cargaInicial = await cargarResumen()
  if (itemActivo.value === 'inicio') {
    pollingResumen.iniciar({ consultarInmediato: false })
    if (cargaInicial?.etag) {
      pollingResumen.registrarCargaManual(cargaInicial.etag)
    }
  } else {
    pollingResumen.iniciar({ consultarInmediato: false })
    pollingResumen.pausar()
  }
})

onUnmounted(() => {
  pollingResumen.detener()
  limpiarBlobFotoPerfil()
  cacheFotosSupervision.limpiarTodo()
  window.removeEventListener('popstate', manejarPopState)
})

const handleLogout = () => {
  pollingResumen.detener()
  cacheFotosSupervision.limpiarTodo()
  emit('logout')
}
</script>

<template>
  <div class="min-h-screen flex flex-col lg:flex-row bg-[#F4F5F7] font-sans text-gray-800">
    <!-- BARRA SUPERIOR MÓVIL (< 1024px) -->
    <div class="lg:hidden bg-white border-b border-gray-200 px-4 py-2.5 flex items-center justify-between sticky top-0 z-30">
      <div class="w-16 shrink-0" aria-hidden="true" />
      <div class="flex-1 flex items-center justify-center">
        <img :src="logoUgb" alt="Logo UGB" class="h-14 w-auto object-contain mx-auto" />
      </div>
      <div class="w-16 flex justify-end shrink-0">
        <button
          type="button"
          @click="menuMovilAbierto = !menuMovilAbierto"
          class="p-2 rounded-lg border border-gray-200 text-[#000B58] text-sm font-semibold"
        >
          {{ menuMovilAbierto ? 'Cerrar' : 'Menú' }}
        </button>
      </div>
    </div>

    <!-- SIDEBAR IZQUIERDO -->
    <aside
      :class="menuMovilAbierto ? 'flex' : 'hidden lg:flex'"
      class="w-full lg:w-[235px] bg-white border-r border-gray-200/90 flex-col justify-between shrink-0 lg:sticky lg:top-0 lg:h-screen z-20 shadow-xs"
    >
      <div class="flex flex-col flex-1 overflow-y-auto overflow-x-hidden">
        <!-- LOGO UGB -->
        <div class="hidden lg:flex items-center justify-center py-6 px-4">
          <img
            :src="logoUgb"
            alt="Logo UGB"
            class="h-20 w-auto object-contain mx-auto"
          />
        </div>

        <!-- MENÚ DE NAVEGACIÓN -->
        <nav class="mt-2 flex flex-col gap-1.5">
          <button
            type="button"
            @click="navegarA('inicio')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'inicio' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <span
              aria-hidden="true"
              class="inline-block w-6 h-6 shrink-0"
              :class="itemActivo === 'inicio' ? 'text-white' : 'text-[#000B58]'"
              :style="estiloIconoMascara(iconoPanel)"
            />
            <span class="leading-tight">Panel<br class="hidden lg:inline" /> principal</span>
          </button>

          <button
            type="button"
            @click="navegarA('estudiantes')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'estudiantes' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <span
              aria-hidden="true"
              class="inline-block w-6 h-6 shrink-0"
              :class="itemActivo === 'estudiantes' ? 'text-white' : 'text-[#000B58]'"
              :style="estiloIconoMascara(iconoEstudiantes)"
            />
            <span class="leading-tight">Estudiantes<br class="hidden lg:inline" /> asignados</span>
          </button>

          <button
            type="button"
            @click="navegarA('progreso')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'progreso' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <span
              aria-hidden="true"
              class="inline-block w-6 h-6 shrink-0"
              :class="itemActivo === 'progreso' ? 'text-white' : 'text-[#000B58]'"
              :style="estiloIconoMascara(iconoProgreso)"
            />
            <span class="leading-tight">Progreso<br class="hidden lg:inline" /> académico</span>
          </button>

          <button
            type="button"
            @click="navegarA('reportes')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'reportes' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <span
              aria-hidden="true"
              class="inline-block w-6 h-6 shrink-0"
              :class="itemActivo === 'reportes' ? 'text-white' : 'text-[#000B58]'"
              :style="estiloIconoMascara(iconoReportes)"
            />
            <span>Reportes</span>
          </button>

          <button
            v-if="esVicedecano"
            type="button"
            @click="navegarA('asignaciones')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'asignaciones' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <svg
              aria-hidden="true"
              xmlns="http://www.w3.org/2000/svg"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              class="w-6 h-6 shrink-0"
              :class="itemActivo === 'asignaciones' ? 'text-white' : 'text-[#000B58]'"
            >
              <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" />
              <circle cx="8.5" cy="7" r="4" />
              <path d="M20 8v6M23 11h-6" />
            </svg>
            <span class="leading-tight">Asignar<br class="hidden lg:inline" /> pasantes</span>
          </button>

          <button
            v-if="esVicedecano"
            type="button"
            @click="navegarA('usuarios')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'usuarios' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <svg
              aria-hidden="true"
              xmlns="http://www.w3.org/2000/svg"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
              class="w-6 h-6 shrink-0"
              :class="itemActivo === 'usuarios' ? 'text-white' : 'text-[#000B58]'"
            >
              <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
              <circle cx="9" cy="7" r="4" />
              <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
              <path d="M16 3.13a4 4 0 0 1 0 7.75" />
            </svg>
            <span>Usuarios</span>
          </button>

          <button
            type="button"
            @click="abrirAyuda('')"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium transition-all cursor-pointer rounded-none text-left"
            :class="itemActivo === 'ayuda' ? 'bg-[#000B58] text-white' : 'text-gray-800 hover:bg-gray-50'"
          >
            <svg
              aria-hidden="true"
              xmlns="http://www.w3.org/2000/svg"
              viewBox="0 0 24 24"
              fill="none"
              stroke="currentColor"
              stroke-width="2"
              stroke-linecap="round"
              stroke-linejoin="round"
              class="w-6 h-6 shrink-0"
              :class="itemActivo === 'ayuda' ? 'text-white' : 'text-[#000B58]'"
            >
              <circle cx="12" cy="12" r="10" />
              <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
              <path d="M12 17h.01" />
            </svg>
            <span>Ayuda</span>
          </button>

          <button
            type="button"
            @click="handleLogout"
            class="w-full flex items-center gap-3.5 px-6 py-3 text-[15px] font-medium text-gray-800 hover:bg-gray-50 transition-all cursor-pointer rounded-none text-left mt-3"
          >
            <span
              aria-hidden="true"
              class="inline-block w-6 h-6 shrink-0 text-[#000B58]"
              :style="estiloIconoMascara(iconoCerrarSesion)"
            />
            <span class="leading-tight">Cerrar<br class="hidden lg:inline" /> sesión</span>
          </button>
        </nav>
      </div>
    </aside>

    <!-- ÁREA DERECHA -->
    <div class="flex-1 flex flex-col min-w-0">
      <!-- HEADER SUPERIOR -->
      <header class="bg-white border-b border-gray-200 px-6 lg:px-10 py-4">
        <div class="w-full max-w-[1200px] mx-auto flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <h1
              class="text-[22px] font-normal text-[#000B58] tracking-tight leading-snug"
              style="font-family: 'Lora', Georgia, serif;"
            >
              Bienvenido, {{ nombreCompleto }}
            </h1>
            <p v-if="facultadActual" class="font-sans text-[15px] font-normal text-[#000B58] mt-0.5">
              {{ facultadActual }}
            </p>
          </div>

          <div class="flex items-center gap-3.5 self-end sm:self-auto">
            <button
              v-if="itemActivo !== 'ayuda'"
              type="button"
              @click="abrirAyuda(resolverSeccionAyudaDesdePanel(itemActivo, { esSupervision: true, pasanteExpedienteId }))"
              aria-label="Abrir ayuda de esta sección"
              title="Ayuda de esta sección"
              class="w-9 h-9 rounded-full border border-[#000B58]/30 bg-white text-[#000B58] hover:bg-[#000B58] hover:text-white font-semibold text-sm flex items-center justify-center transition-colors cursor-pointer shrink-0 focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
            >
              ?
            </button>
            <div class="text-right">
              <div class="text-[16px] font-normal text-black leading-tight whitespace-nowrap">
                {{ nombreCompleto }}
              </div>
              <div v-if="tituloCargo" class="text-[12px] font-normal text-[#000B58] mt-0.5">
                {{ tituloCargo }}
              </div>
            </div>
            <button
              type="button"
              @click="modalFotoAbierto = true"
              class="w-14 h-14 rounded-full bg-[#000B58] text-white border border-gray-300 flex items-center justify-center font-medium text-base shrink-0 shadow-xs overflow-hidden cursor-pointer relative group focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              title="Subir o cambiar foto de perfil"
              aria-label="Subir o cambiar foto de perfil"
            >
              <img
                v-if="fotoPerfilBlobUrl && !errorFotoPerfil"
                :src="fotoPerfilBlobUrl"
                :alt="nombreCompleto"
                class="w-full h-full object-cover"
                @error="errorFotoPerfil = true"
              />
              <span v-else>{{ inicialesAvatar }}</span>
              <span
                aria-hidden="true"
                class="absolute inset-0 bg-black/40 text-white text-[10px] font-semibold flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity"
              >
                Foto
              </span>
            </button>
          </div>
        </div>
      </header>

      <!-- CONTENIDO PRINCIPAL -->
      <main class="flex-1 p-5 lg:p-8 overflow-y-auto">
        <div class="w-full max-w-[1200px] mx-auto space-y-6">
        <!-- ALERTAS DE FEEDBACK -->
        <div
          v-if="errorGeneral"
          class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-sm flex items-center justify-between gap-3"
        >
          <span>{{ errorGeneral }}</span>
          <button type="button" @click="errorGeneral = ''" class="text-xs font-semibold underline cursor-pointer">
            Ocultar
          </button>
        </div>

        <div
          v-if="mensajeExito"
          class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-xl text-sm flex items-center justify-between gap-3"
        >
          <span>{{ mensajeExito }}</span>
          <button type="button" @click="mensajeExito = ''" class="text-xs font-semibold underline cursor-pointer">
            Ocultar
          </button>
        </div>

        <!-- VISTA 1: PANEL PRINCIPAL (MAQUETA) -->
        <template v-if="itemActivo === 'inicio'">
          <!-- RESUMEN GENERAL DE SUPERVISIÓN -->
          <section class="bg-white rounded-[16px] p-6 shadow-xs border border-gray-200/80">
            <div class="flex items-center justify-between gap-3 mb-5">
              <h2
                class="text-[20px] font-normal text-gray-500"
                style="font-family: 'Lora', Georgia, serif;"
              >
                Resumen general de supervisión
              </h2>
              <span v-if="cargandoResumen" class="text-xs text-gray-400">Cargando métricas...</span>
              <button
                v-else-if="errorResumen"
                type="button"
                @click="cargarResumen"
                class="text-xs font-semibold text-[#000B58] border border-[#000B58]/30 px-3 py-1 rounded-lg hover:bg-blue-50 cursor-pointer"
              >
                Reintentar
              </button>
            </div>

            <div
              v-if="cargandoResumen && !resumenCargado"
              class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-center py-4 animate-pulse"
            >
              <div class="lg:col-span-8 xl:col-span-9 grid grid-cols-1 lg:grid-cols-3 gap-4">
                <div class="h-36 rounded-[12px] bg-gray-100 border border-gray-200" />
                <div class="h-36 rounded-[12px] bg-gray-100 border border-gray-200" />
                <div class="h-36 rounded-[12px] bg-gray-100 border border-gray-200" />
              </div>
              <div class="lg:col-span-4 xl:col-span-3 flex items-center justify-center">
                <div class="w-52 h-52 rounded-full bg-gray-100 border-8 border-gray-200" />
              </div>
            </div>

            <div v-else class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-center">
              <!-- 3 TARJETAS DE MÉTRICAS -->
              <div class="lg:col-span-8 xl:col-span-9 grid grid-cols-1 lg:grid-cols-3 gap-4">
                <!-- Tarjeta 1: Estudiantes asignados -->
                <div class="rounded-[12px] border border-[#000B58] bg-white p-5 shadow-[0_4px_12px_rgba(0,11,88,0.16)] flex flex-col justify-between">
                  <div>
                    <div class="text-[18px] font-normal text-[#000B58] leading-snug">Estudiantes asignados</div>
                    <div
                      class="text-[32px] font-normal text-[#000B58] mt-1.5 leading-tight"
                      style="font-family: 'Lora', Georgia, serif;"
                    >
                      {{ metricas.total_asignados }}
                    </div>
                    <p class="text-[12px] text-gray-500 mt-1">Estudiantes activos en el ciclo</p>
                  </div>
                  <div class="mt-4">
                    <div class="w-full h-2 bg-white rounded-full overflow-hidden border border-gray-300">
                      <div
                        class="h-full bg-[#000B58] rounded-full transition-all duration-500"
                        :style="{ width: metricas.porcentaje_asignados + '%' }"
                      />
                    </div>
                    <div class="text-right text-[14px] font-semibold text-[#000B58] mt-1.5">
                      {{ metricas.porcentaje_asignados }}%
                    </div>
                  </div>
                </div>

                <!-- Tarjeta 2: Estudiantes en proceso -->
                <div class="rounded-[12px] border border-[#FFB86C] bg-white p-5 flex flex-col justify-between">
                  <div>
                    <div class="text-[18px] font-normal text-black leading-snug">Estudiantes en proceso</div>
                    <div
                      class="text-[32px] font-normal text-[#F28C28] mt-1.5 leading-tight"
                      style="font-family: 'Lora', Georgia, serif;"
                    >
                      {{ metricas.en_proceso }}
                    </div>
                    <p class="text-[12px] text-gray-500 mt-1">Estudiantes aún en proceso</p>
                  </div>
                  <div class="mt-4">
                    <div class="w-full h-2 bg-white rounded-full overflow-hidden border border-gray-300">
                      <div
                        class="h-full bg-[#FFB86C] rounded-full transition-all duration-500"
                        :style="{ width: metricas.porcentaje_en_proceso + '%' }"
                      />
                    </div>
                    <div class="text-right text-[14px] font-semibold text-[#F28C28] mt-1.5">
                      {{ metricas.porcentaje_en_proceso }}%
                    </div>
                  </div>
                </div>

                <!-- Tarjeta 3: Estudiantes que finalizaron -->
                <div class="rounded-[12px] border border-[#00BA34] bg-white p-5 flex flex-col justify-between">
                  <div>
                    <div class="text-[18px] font-normal text-black leading-snug">Estudiantes que finalizaron</div>
                    <div
                      class="text-[32px] font-normal text-[#00BA34] mt-1.5 leading-tight"
                      style="font-family: 'Lora', Georgia, serif;"
                    >
                      {{ metricas.finalizados }}
                    </div>
                    <p class="text-[12px] text-gray-500 mt-1">Estudiantes que finalizaron</p>
                  </div>
                  <div class="mt-4">
                    <div class="w-full h-2 bg-white rounded-full overflow-hidden border border-gray-300">
                      <div
                        class="h-full bg-[#00BA34] rounded-full transition-all duration-500"
                        :style="{ width: metricas.porcentaje_finalizados + '%' }"
                      />
                    </div>
                    <div class="text-right text-[14px] font-semibold text-[#00BA34] mt-1.5">
                      {{ metricas.porcentaje_finalizados }}%
                    </div>
                  </div>
                </div>
              </div>

              <!-- GRÁFICO DE DONA -->
              <div class="lg:col-span-4 xl:col-span-3 flex flex-col items-center justify-center">
                <div class="relative w-52 h-52 flex items-center justify-center">
                  <svg viewBox="0 0 120 120" class="w-full h-full -rotate-90">
                    <circle
                      cx="60"
                      cy="60"
                      r="46"
                      fill="none"
                      stroke="#E5E7EB"
                      stroke-width="18"
                    />
                    <circle
                      v-if="metricas.porcentaje_en_proceso > 0"
                      cx="60"
                      cy="60"
                      r="46"
                      fill="none"
                      stroke="#FFB86C"
                      stroke-width="18"
                      :stroke-dasharray="segmentosDona.enProceso.dashArray"
                      stroke-dashoffset="0"
                    />
                    <circle
                      v-if="metricas.porcentaje_finalizados > 0"
                      cx="60"
                      cy="60"
                      r="46"
                      fill="none"
                      stroke="#00BA34"
                      stroke-width="18"
                      :stroke-dasharray="segmentosDona.finalizado.dashArray"
                      :stroke-dashoffset="-Number.parseFloat(segmentosDona.enProceso.dashArray)"
                    />
                  </svg>
                  <div class="absolute inset-0 flex flex-col items-center justify-center text-[11px] leading-snug">
                    <div class="flex items-center gap-1.5 font-semibold text-gray-800">
                      <span>{{ metricas.porcentaje_finalizados }}%</span>
                      <span class="w-2.5 h-2.5 bg-[#00BA34] inline-block rounded-[2px]" />
                      <span class="font-normal">Finalizado</span>
                    </div>
                    <div class="flex items-center gap-1.5 font-semibold text-gray-800 mt-1">
                      <span>{{ metricas.porcentaje_en_proceso }}%</span>
                      <span class="w-2.5 h-2.5 bg-[#FFB86C] inline-block rounded-[2px]" />
                      <span class="font-normal">En proceso</span>
                    </div>
                  </div>
                </div>
                <p
                  v-if="resumenCargado && metricas.total_asignados === 0 && !errorResumen"
                  class="text-[11px] text-gray-500 mt-2 text-center"
                >
                  Aún no hay estudiantes asignados.
                </p>
              </div>
            </div>
          </section>

          <!-- ACCESO RÁPIDO -->
          <section class="bg-white rounded-[16px] p-6 shadow-xs border border-gray-200/80">
            <h2
              class="text-[20px] font-normal text-gray-500 mb-5"
              style="font-family: 'Lora', Georgia, serif;"
            >
              Acceso rápido
            </h2>

            <div class="flex flex-col lg:flex-row lg:flex-wrap items-stretch lg:items-start gap-5 lg:gap-16">
              <!-- Card 1: Estudiantes asignados -->
              <button
                type="button"
                @click="navegarA('estudiantes')"
                class="bg-[#005596] hover:bg-[#00447A] text-white rounded-[12px] px-4 py-5 transition-all cursor-pointer text-left shadow-xs flex flex-col w-full lg:w-[260px] h-[160px] shrink-0"
              >
                <div class="flex justify-center mb-3.5 shrink-0">
                  <span
                    aria-hidden="true"
                    class="inline-block w-10 h-10 text-white"
                    :style="estiloIconoMascara(iconoEstudiantes)"
                  />
                </div>
                <div class="flex-1 flex flex-col justify-start">
                  <div class="inline-flex items-center gap-1.5 text-[18px] font-normal leading-tight whitespace-nowrap" style="font-family: 'Lora', Georgia, serif;">
                    <span>Estudiantes asignados</span>
                    <span>→</span>
                  </div>
                  <p class="text-[12px] font-normal text-white/90 mt-1.5 leading-snug text-left">
                    Consultar expediente y estados de pasantes de forma individual
                  </p>
                </div>
              </button>

              <!-- Card 2: Progreso académico -->
              <button
                type="button"
                @click="navegarA('progreso')"
                class="bg-[#005596] hover:bg-[#00447A] text-white rounded-[12px] px-4 py-5 transition-all cursor-pointer text-left shadow-xs flex flex-col w-full lg:w-[260px] h-[160px] shrink-0"
              >
                <div class="flex justify-center mb-3.5 shrink-0">
                  <span
                    aria-hidden="true"
                    class="inline-block w-10 h-10 text-white"
                    :style="estiloIconoMascara(iconoProgreso)"
                  />
                </div>
                <div class="flex-1 flex flex-col justify-start">
                  <div class="inline-flex items-center gap-1.5 text-[18px] font-normal leading-tight whitespace-nowrap" style="font-family: 'Lora', Georgia, serif;">
                    <span>Progreso académico</span>
                    <span>→</span>
                  </div>
                  <p class="text-[12px] font-normal text-white/90 mt-1.5 leading-snug text-left">
                    Monitorear el progreso académico de cada estudiante
                  </p>
                </div>
              </button>

              <!-- Card 3: Reportes -->
              <button
                type="button"
                @click="navegarA('reportes')"
                class="bg-[#005596] hover:bg-[#00447A] text-white rounded-[12px] px-4 py-5 transition-all cursor-pointer text-left shadow-xs flex flex-col w-full lg:w-[260px] h-[160px] shrink-0"
              >
                <div class="flex justify-center mb-3.5 shrink-0">
                  <span
                    aria-hidden="true"
                    class="inline-block w-10 h-10 text-white"
                    :style="estiloIconoMascara(iconoReportes)"
                  />
                </div>
                <div class="flex-1 flex flex-col justify-start">
                  <div class="inline-flex items-center gap-1.5 text-[18px] font-normal leading-tight whitespace-nowrap" style="font-family: 'Lora', Georgia, serif;">
                    <span>Reportes</span>
                    <span>→</span>
                  </div>
                  <p class="text-[12px] font-normal text-white/90 mt-1.5 leading-snug text-left">
                    Revisar y consultar reportes de los estudiantes
                  </p>
                </div>
              </button>
            </div>
          </section>

          <!-- ACCESO DE VICEDECANATO PARA ASIGNACIÓN DE PASANTES -->
          <section
            v-if="esVicedecano"
            class="bg-white rounded-[16px] p-6 shadow-xs border border-[#000B58]/20 flex flex-col md:flex-row items-start md:items-center justify-between gap-4"
          >
            <div>
              <div class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-[#000B58]/10 text-[#000B58] mb-2">
                Gestión de Vicedecanato
              </div>
              <h3 class="text-base font-bold text-gray-900">
                Asignación de pasantes a supervisores
              </h3>
              <p class="text-xs text-gray-600 mt-1">
                Supervisores activos: <strong>{{ gestionVicedecano.total_supervisores_activos }}</strong> ·
                Pasantes totales: <strong>{{ gestionVicedecano.total_pasantes_sistema }}</strong> ·
                Sin supervisor asignado: <strong class="text-amber-700">{{ gestionVicedecano.sin_asignar }}</strong>
              </p>
            </div>
            <button
              type="button"
              @click="navegarA('asignaciones')"
              class="px-5 py-2.5 rounded-lg bg-[#000B58] hover:bg-[#001489] text-white text-sm font-semibold transition cursor-pointer shrink-0"
            >
              Asignar pasantes →
            </button>
          </section>
        </template>

        <!-- VISTA 2: ESTUDIANTES ASIGNADOS (FASE 4) Y EXPEDIENTE (FASE 5) -->
        <template v-else-if="itemActivo === 'estudiantes'">
          <SupervisorEstudiantesLista
            v-show="!pasanteExpedienteId"
            :es-vicedecano="esVicedecano"
            :activo="itemActivo === 'estudiantes' && !pasanteExpedienteId"
            @ver-detalle="abrirExpediente"
            @feedback="mostrarFeedback"
          />
          <SupervisorExpediente
            v-if="pasanteExpedienteId"
            :pasante-id="pasanteExpedienteId"
            @volver="volverAListaEstudiantes"
            @sin-acceso="manejarSinAccesoExpediente"
            @feedback="mostrarFeedback"
          />
        </template>

        <!-- VISTA 3: PROGRESO ACADÉMICO (PRÓXIMAMENTE) -->
        <div v-else-if="itemActivo === 'progreso'">
          <div class="mb-6 flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Progreso académico</h1>
          </div>
          <ProximamenteModulo
            titulo-modulo="Progreso académico"
            mensaje="Módulo disponible próximamente"
            descripcion="Estamos trabajando para habilitar muy pronto el seguimiento del progreso académico de los pasantes."
            @volver="navegarA('inicio')"
          />
        </div>

        <!-- VISTA 4: REPORTES (PRÓXIMAMENTE) -->
        <div v-else-if="itemActivo === 'reportes'">
          <div class="mb-6 flex items-center justify-between">
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Reportes</h1>
          </div>
          <ProximamenteModulo
            titulo-modulo="Reportes"
            mensaje="Módulo disponible próximamente"
            descripcion="Estamos trabajando para habilitar muy pronto la revisión de reportes mensuales e informes finales."
            @volver="navegarA('inicio')"
          />
        </div>

        <!-- VISTA 5: ASIGNAR PASANTES (VICEDECANO — COMPONENTE FASE 5B) -->
        <VicedecanoAsignacion
          v-else-if="itemActivo === 'asignaciones' && esVicedecano"
          @actualizado="cargarResumen"
          @feedback="mostrarFeedback"
        />

        <!-- VISTA 5B: GESTIÓN DE USUARIOS (VICEDECANO — ÉPICA 2) -->
        <VicedecanoUsuarios
          v-else-if="itemActivo === 'usuarios' && esVicedecano"
          @actualizado="cargarResumen"
          @feedback="mostrarFeedback"
        />

        <!-- VISTA 6: AYUDA DEL PRODUCTO (CARGA DINÁMICA) -->
        <AyudaModulo
          v-else-if="itemActivo === 'ayuda'"
          :seccion-inicial="ayudaSeccionInicial"
          @volver="navegarA('inicio')"
        />
        </div>
      </main>
    </div>

    <FotoPerfilModal
      v-if="modalFotoAbierto"
      :foto-actual-url="fotoPerfilBlobUrl"
      :iniciales="inicialesAvatar"
      :nombre-usuario="nombreCompleto"
      @cerrar="modalFotoAbierto = false"
      @actualizada="manejarFotoPerfilActualizada"
    />
  </div>
</template>
