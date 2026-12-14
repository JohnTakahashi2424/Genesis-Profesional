<script setup>
import { ref, reactive, computed, watch, onMounted, onUnmounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import { construirConfigPolling, crearControladorPolling, extraerEtagCabecera } from '../utils/pollingEnVivo'
import {
  FECHA_MINIMA_PASANTIA,
  MAX_AREA_OTRO_CHARS,
  MAX_EMPRESA_CHARS,
  MAX_ENCARGADO_CHARS,
  MAX_OBSERVACIONES_CHARS,
  VALOR_AREA_OTRO,
  buscarCoincidenciaCatalogo,
  calcularSiguienteIndiceLista,
  normalizarEncargadoNombre,
  obtenerAvisoEmpresaExistente,
  obtenerAvisoReasignacion,
  obtenerFechaMaximaPasantia,
  validarFormularioAsignacion
} from '../utils/asignacionVicedecano'

const emit = defineEmits(['actualizado', 'feedback'])

const obtenerConfigAuth = (params = undefined) => ({
  headers: {
    Authorization: `Bearer ${authStorage.getToken()}`
  },
  ...(params ? { params } : {})
})

const fechaMaxima = obtenerFechaMaximaPasantia()

// Catálogos y datos del panel
const supervisores = ref([])
const areasCatalogo = ref([])
const cargandoInicial = ref(false)
const enviando = ref(false)

// Formulario principal de asignación
const form = reactive({
  user_id: null,
  area_seleccion: '',
  area_otro: '',
  supervisor_id: '',
  empresa: '',
  encargado_nombre: '',
  fecha_inicio: '',
  observaciones: ''
})
const erroresForm = ref({})
const pasanteSeleccionado = ref(null)

// Combobox 1: buscador de pasantes en servidor (debounce 300 ms)
const busquedaPasanteInput = ref('')
const sugerenciasPasante = ref([])
const cargandoSugPasante = ref(false)
const dropdownPasanteAbierto = ref(false)
const indicePasanteActivo = ref(-1)
let timerPasanteCombobox = null

// Combobox 2: sugerencias de empresa (GET /api/supervision/empresas?search=)
const sugerenciasEmpresa = ref([])
const dropdownEmpresaAbierto = ref(false)
const indiceEmpresaActivo = ref(-1)
let timerEmpresa = null

// Lista derecha paginada desde el servidor (máx. 20 por página)
const pasantesLista = ref([])
const metaLista = ref({
  total: 0,
  pagina: 1,
  por_pagina: 10,
  ultima_pagina: 1,
  total_general: 0,
  total_sin_asignar: 0,
  total_asignados: 0
})
const cargandoLista = ref(false)
const busquedaLista = ref('')
const filtroLista = ref('todos')
const paginaLista = ref(1)
let timerBusquedaLista = null

// Modal de confirmación (reasignación o quitar asignación)
const dialogoConfirmacion = ref({
  abierto: false,
  tipo: '', // 'reasignar' | 'quitar'
  titulo: '',
  mensaje: '',
  pasanteObjetivo: null
})

// Modal de corrección (PATCH /api/supervision/asignaciones/{pasanteId})
const modalEditar = reactive({
  abierto: false,
  pasante_id: null,
  nombre_pasante: '',
  supervisor_nombre: '',
  area_seleccion: '',
  area_otro: '',
  empresa: '',
  encargado_nombre: '',
  encargado_original: '',
  fecha_inicio: ''
})
const erroresEditar = ref({})
const sugerenciasEmpresaEditar = ref([])
const dropdownEmpresaEditarAbierto = ref(false)
const indiceEmpresaEditarActivo = ref(-1)
let timerEmpresaEditar = null

const avisoReasignacion = computed(() => obtenerAvisoReasignacion(pasanteSeleccionado.value))
const avisoEmpresaExistente = computed(() => obtenerAvisoEmpresaExistente(form.empresa, sugerenciasEmpresa.value))
const avisoEmpresaEditarExistente = computed(() =>
  obtenerAvisoEmpresaExistente(modalEditar.empresa, sugerenciasEmpresaEditar.value)
)
const coincidenciaOtroCatalogo = computed(() => {
  if (form.area_seleccion !== VALOR_AREA_OTRO) return null
  return buscarCoincidenciaCatalogo(form.area_otro, areasCatalogo.value)
})
const coincidenciaOtroEditarCatalogo = computed(() => {
  if (modalEditar.area_seleccion !== VALOR_AREA_OTRO) return null
  return buscarCoincidenciaCatalogo(modalEditar.area_otro, areasCatalogo.value)
})

const notificar = (tipo, mensaje) => {
  emit('feedback', tipo, mensaje)
}

const cargarSupervisoresYCatalogos = async () => {
  const [resSup, resCat] = await Promise.all([
    axios.get('/api/supervision/supervisores', obtenerConfigAuth()),
    axios.get('/api/supervision/catalogos', obtenerConfigAuth())
  ])
  supervisores.value = Array.isArray(resSup.data?.data) ? resSup.data.data : []
  areasCatalogo.value = Array.isArray(resCat.data?.data?.areas) ? resCat.data.data.areas : []

  if (!form.supervisor_id) {
    const primero = supervisores.value.find(s => s.asignable && s.user_id)
    if (primero) {
      form.supervisor_id = String(primero.user_id)
    }
  }
}

const cargarListaPasantes = async ({ silencioso = false, etag = null, resetEtag = false } = {}) => {
  if (!silencioso) {
    cargandoLista.value = true
  }
  try {
    const params = {
      search: busquedaLista.value.trim() || undefined,
      filtro: filtroLista.value,
      page: paginaLista.value,
      per_page: 10
    }

    const res = await axios.get(
      '/api/supervision/pasantes-asignacion',
      construirConfigPolling(authStorage.getToken(), {
        params,
        etag: resetEtag ? null : etag
      })
    )

    if (res.status === 304) {
      return { status: 304, etag }
    }

    const nuevoEtag = extraerEtagCabecera(res.headers)
    pasantesLista.value = Array.isArray(res.data?.data) ? res.data.data : []
    if (res.data?.meta) {
      metaLista.value = res.data.meta
    }

    if (silencioso) {
      await cargarSupervisoresYCatalogos()
      emit('actualizado')
    } else {
      pollingAsignacion.registrarCargaManual(nuevoEtag)
    }

    return { status: 200, etag: nuevoEtag }
  } catch (err) {
    logger.warn('Error al cargar lista de pasantes para asignación:', err?.message)
    if (!silencioso) {
      notificar('error', err.response?.data?.mensaje || 'No se pudo cargar la lista de pasantes.')
      return null
    }
    throw err
  } finally {
    if (!silencioso) {
      cargandoLista.value = false
    }
  }
}

const pollingAsignacion = crearControladorPolling({
  estaActivo: () => true,
  tieneSesion: () => Boolean(authStorage.getToken()),
  alConsultar: async ({ etag, silencioso }) => cargarListaPasantes({ silencioso, etag })
})

const recargarTodo = async () => {
  await Promise.all([cargarSupervisoresYCatalogos(), cargarListaPasantes({ resetEtag: true })])
  emit('actualizado')
}

onMounted(async () => {
  cargandoInicial.value = true
  try {
    await Promise.all([cargarSupervisoresYCatalogos(), cargarListaPasantes({ resetEtag: true })])
  } catch (err) {
    notificar('error', err.response?.data?.mensaje || 'No se pudieron cargar los catálogos de asignación.')
  } finally {
    cargandoInicial.value = false
  }
  pollingAsignacion.iniciar({ consultarInmediato: false })
  window.addEventListener('keydown', manejarEscapeGlobal)
})

onUnmounted(() => {
  pollingAsignacion.detener()
  clearTimeout(timerPasanteCombobox)
  clearTimeout(timerEmpresa)
  clearTimeout(timerBusquedaLista)
  clearTimeout(timerEmpresaEditar)
  window.removeEventListener('keydown', manejarEscapeGlobal)
})

const manejarEscapeGlobal = (e) => {
  if (e.key !== 'Escape') return
  if (dialogoConfirmacion.value.abierto) {
    cerrarConfirmacion()
  } else if (modalEditar.abierto) {
    cerrarModalEditar()
  }
}

// ─── Combobox Pasante (300 ms debounce servidor) ───────────────────
const consultarPasantesCombobox = async (texto) => {
  cargandoSugPasante.value = true
  try {
    const res = await axios.get(
      '/api/supervision/pasantes-asignacion',
      obtenerConfigAuth({
        search: String(texto || '').trim() || undefined,
        filtro: 'todos',
        page: 1,
        per_page: 10
      })
    )
    sugerenciasPasante.value = Array.isArray(res.data?.data) ? res.data.data : []
    indicePasanteActivo.value = sugerenciasPasante.value.length > 0 ? 0 : -1
  } catch {
    sugerenciasPasante.value = []
  } finally {
    cargandoSugPasante.value = false
  }
}

const manejarInputPasante = () => {
  form.user_id = null
  pasanteSeleccionado.value = null
  dropdownPasanteAbierto.value = true
  clearTimeout(timerPasanteCombobox)
  timerPasanteCombobox = setTimeout(() => {
    consultarPasantesCombobox(busquedaPasanteInput.value)
  }, 300)
}

const abrirComboboxPasante = () => {
  dropdownPasanteAbierto.value = true
  if (sugerenciasPasante.value.length === 0) {
    consultarPasantesCombobox(busquedaPasanteInput.value)
  }
}

const seleccionarPasante = (pasante) => {
  pasanteSeleccionado.value = pasante
  form.user_id = Number(pasante.user_id)
  busquedaPasanteInput.value = `${pasante.nombre_completo}${pasante.codigo_estudiante ? ` (${pasante.codigo_estudiante})` : ''}`
  dropdownPasanteAbierto.value = false
  indicePasanteActivo.value = -1
  delete erroresForm.value.pasante

  // Si ya tiene datos guardados, facilitar visualización o actualización conservándolos si están vacíos
  if (!form.empresa && pasante.empresa) {
    form.empresa = pasante.empresa
  }
  if (!form.encargado_nombre && pasante.encargado_nombre) {
    form.encargado_nombre = pasante.encargado_nombre
  }
  if (!form.fecha_inicio && pasante.fecha_inicio) {
    form.fecha_inicio = pasante.fecha_inicio
  }
  if (!form.area_seleccion) {
    if (pasante.area_id) {
      form.area_seleccion = String(pasante.area_id)
      form.area_otro = ''
    } else if (pasante.area_otro) {
      form.area_seleccion = VALOR_AREA_OTRO
      form.area_otro = pasante.area_otro
    }
  }
}

const manejarTecladoPasante = (e) => {
  if (e.key === 'Escape') {
    dropdownPasanteAbierto.value = false
    indicePasanteActivo.value = -1
    return
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    if (!dropdownPasanteAbierto.value) {
      abrirComboboxPasante()
      return
    }
    const dir = e.key === 'ArrowDown' ? 'down' : 'up'
    indicePasanteActivo.value = calcularSiguienteIndiceLista(
      indicePasanteActivo.value,
      sugerenciasPasante.value.length,
      dir
    )
    return
  }
  if (e.key === 'Enter' && dropdownPasanteAbierto.value && indicePasanteActivo.value >= 0) {
    const elegida = sugerenciasPasante.value[indicePasanteActivo.value]
    if (elegida) {
      e.preventDefault()
      seleccionarPasante(elegida)
    }
  }
}

const cerrarDropdownPasanteConRetardo = () => {
  setTimeout(() => {
    dropdownPasanteAbierto.value = false
  }, 150)
}

// ─── Combobox Empresa ────────────────────────────────────────────────
const consultarEmpresas = async (texto, destino = 'crear') => {
  try {
    const res = await axios.get(
      '/api/supervision/empresas',
      obtenerConfigAuth({ search: String(texto || '').trim() || undefined })
    )
    const lista = Array.isArray(res.data?.data) ? res.data.data : []
    if (destino === 'editar') {
      sugerenciasEmpresaEditar.value = lista
      indiceEmpresaEditarActivo.value = lista.length > 0 ? 0 : -1
    } else {
      sugerenciasEmpresa.value = lista
      indiceEmpresaActivo.value = lista.length > 0 ? 0 : -1
    }
  } catch {
    if (destino === 'editar') {
      sugerenciasEmpresaEditar.value = []
    } else {
      sugerenciasEmpresa.value = []
    }
  }
}

const manejarInputEmpresa = () => {
  delete erroresForm.value.empresa
  dropdownEmpresaAbierto.value = true
  clearTimeout(timerEmpresa)
  timerEmpresa = setTimeout(() => {
    consultarEmpresas(form.empresa, 'crear')
  }, 250)
}

const seleccionarEmpresa = (empresa) => {
  form.empresa = empresa.nombre
  dropdownEmpresaAbierto.value = false
  indiceEmpresaActivo.value = -1
  delete erroresForm.value.empresa
}

const manejarTecladoEmpresa = (e) => {
  if (e.key === 'Escape') {
    dropdownEmpresaAbierto.value = false
    indiceEmpresaActivo.value = -1
    return
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    if (!dropdownEmpresaAbierto.value) {
      dropdownEmpresaAbierto.value = true
      consultarEmpresas(form.empresa, 'crear')
      return
    }
    indiceEmpresaActivo.value = calcularSiguienteIndiceLista(
      indiceEmpresaActivo.value,
      sugerenciasEmpresa.value.length,
      e.key === 'ArrowDown' ? 'down' : 'up'
    )
    return
  }
  if (e.key === 'Enter' && dropdownEmpresaAbierto.value && indiceEmpresaActivo.value >= 0) {
    const elegida = sugerenciasEmpresa.value[indiceEmpresaActivo.value]
    if (elegida) {
      e.preventDefault()
      seleccionarEmpresa(elegida)
    }
  }
}

const cerrarDropdownEmpresaConRetardo = () => {
  setTimeout(() => {
    dropdownEmpresaAbierto.value = false
  }, 150)
}

// ─── Área de pasantía (limpiar area_otro si vuelve al catálogo) ─────
watch(
  () => form.area_seleccion,
  (nuevo) => {
    delete erroresForm.value.area
    if (nuevo !== VALOR_AREA_OTRO) {
      form.area_otro = ''
      delete erroresForm.value.area_otro
    }
  }
)

watch(
  () => modalEditar.area_seleccion,
  (nuevo) => {
    delete erroresEditar.value.area
    if (nuevo !== VALOR_AREA_OTRO) {
      modalEditar.area_otro = ''
      delete erroresEditar.value.area_otro
    }
  }
)

// ─── Búsqueda y paginación de tabla derecha (300 ms debounce) ───────
watch(busquedaLista, () => {
  clearTimeout(timerBusquedaLista)
  timerBusquedaLista = setTimeout(() => {
    paginaLista.value = 1
    cargarListaPasantes({ resetEtag: true })
  }, 300)
})

watch(filtroLista, () => {
  paginaLista.value = 1
  cargarListaPasantes({ resetEtag: true })
})

const irAPagina = (nuevaPagina) => {
  if (nuevaPagina < 1 || nuevaPagina > metaLista.value.ultima_pagina || cargandoLista.value) {
    return
  }
  paginaLista.value = nuevaPagina
  cargarListaPasantes({ resetEtag: true })
}

// ─── Envío de asignación y reasignación ─────────────────────────────
const prepararEnvioAsignacion = () => {
  const validacion = validarFormularioAsignacion(form, { modo: 'crear', fechaMaxima })
  erroresForm.value = validacion.errores
  if (!validacion.valido) {
    notificar('error', Object.values(validacion.errores)[0])
    return
  }

  if (pasanteSeleccionado.value?.supervisor_id) {
    dialogoConfirmacion.value = {
      abierto: true,
      tipo: 'reasignar',
      titulo: 'Confirmar reasignación de pasante',
      mensaje: `${avisoReasignacion.value}. ¿Deseas continuar con la reasignación?`,
      pasanteObjetivo: pasanteSeleccionado.value
    }
    return
  }

  ejecutarAsignacion()
}

const ejecutarAsignacion = async () => {
  dialogoConfirmacion.value.abierto = false
  enviando.value = true
  try {
    const esOtro = form.area_seleccion === VALOR_AREA_OTRO
    const res = await axios.post(
      '/api/supervision/asignar',
      {
        user_id: Number(form.user_id),
        supervisor_id: Number(form.supervisor_id),
        area_id: esOtro ? null : Number(form.area_seleccion),
        area_otro: esOtro ? form.area_otro.trim() : null,
        empresa: form.empresa.trim(),
        encargado_nombre: normalizarEncargadoNombre(form.encargado_nombre),
        fecha_inicio: form.fecha_inicio,
        observaciones: form.observaciones.trim() || null
      },
      obtenerConfigAuth()
    )

    notificar('ok', res.data?.mensaje || 'Pasante asignado correctamente.')
    form.user_id = null
    form.area_seleccion = ''
    form.area_otro = ''
    form.empresa = ''
    form.encargado_nombre = ''
    form.fecha_inicio = ''
    form.observaciones = ''
    pasanteSeleccionado.value = null
    busquedaPasanteInput.value = ''
    erroresForm.value = {}
    sugerenciasPasante.value = []

    await recargarTodo()
  } catch (err) {
    if (err.response?.data?.errores?.encargado_nombre) {
      erroresForm.value = { ...erroresForm.value, encargado_nombre: err.response.data.errores.encargado_nombre[0] }
    }
    notificar('error', err.response?.data?.mensaje || 'No se pudo completar la asignación.')
  } finally {
    enviando.value = false
  }
}

// ─── Quitar asignación (DELETE con confirmación) ────────────────────
const solicitarQuitarAsignacion = (pasante) => {
  dialogoConfirmacion.value = {
    abierto: true,
    tipo: 'quitar',
    titulo: 'Quitar asignación de supervisión',
    mensaje: `Se retirará la asignación activa de ${pasante.nombre_completo} (supervisor actual: ${pasante.supervisor_nombre || 'Sin dato'}). Podrás reasignarlo después.`,
    pasanteObjetivo: pasante
  }
}

const ejecutarQuitarAsignacion = async () => {
  const objetivo = dialogoConfirmacion.value.pasanteObjetivo
  dialogoConfirmacion.value.abierto = false
  if (!objetivo?.pasante_id) return

  enviando.value = true
  try {
    const res = await axios.delete(`/api/supervision/asignaciones/${objetivo.pasante_id}`, obtenerConfigAuth())
    notificar('ok', res.data?.mensaje || 'Asignación retirada correctamente.')

    if (pasanteSeleccionado.value?.user_id === objetivo.user_id) {
      pasanteSeleccionado.value = null
      form.user_id = null
      busquedaPasanteInput.value = ''
    }
    await recargarTodo()
  } catch (err) {
    notificar('error', err.response?.data?.mensaje || 'No se pudo retirar la asignación.')
  } finally {
    enviando.value = false
  }
}

const cerrarConfirmacion = () => {
  dialogoConfirmacion.value.abierto = false
  dialogoConfirmacion.value.pasanteObjetivo = null
}

// ─── Modal Editar área / empresa / encargado / fecha (PATCH) ────────
const abrirModalEditar = (pasante) => {
  modalEditar.pasante_id = pasante.pasante_id
  modalEditar.nombre_pasante = pasante.nombre_completo
  modalEditar.supervisor_nombre = pasante.supervisor_nombre || 'Sin asignar'
  modalEditar.area_seleccion = pasante.area_id ? String(pasante.area_id) : (pasante.area_otro ? VALOR_AREA_OTRO : '')
  modalEditar.area_otro = pasante.area_otro || ''
  modalEditar.empresa = pasante.empresa || ''
  modalEditar.encargado_nombre = pasante.encargado_nombre || ''
  modalEditar.encargado_original = pasante.encargado_nombre || ''
  modalEditar.fecha_inicio = pasante.fecha_inicio || ''
  erroresEditar.value = {}
  sugerenciasEmpresaEditar.value = []
  dropdownEmpresaEditarAbierto.value = false
  modalEditar.abierto = true
}

const cerrarModalEditar = () => {
  modalEditar.abierto = false
  erroresEditar.value = {}
  dropdownEmpresaEditarAbierto.value = false
}

const manejarInputEmpresaEditar = () => {
  delete erroresEditar.value.empresa
  dropdownEmpresaEditarAbierto.value = true
  clearTimeout(timerEmpresaEditar)
  timerEmpresaEditar = setTimeout(() => {
    consultarEmpresas(modalEditar.empresa, 'editar')
  }, 250)
}

const seleccionarEmpresaEditar = (emp) => {
  modalEditar.empresa = emp.nombre
  dropdownEmpresaEditarAbierto.value = false
  indiceEmpresaEditarActivo.value = -1
  delete erroresEditar.value.empresa
}

const manejarTecladoEmpresaEditar = (e) => {
  if (e.key === 'Escape') {
    dropdownEmpresaEditarAbierto.value = false
    indiceEmpresaEditarActivo.value = -1
    return
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault()
    if (!dropdownEmpresaEditarAbierto.value) {
      dropdownEmpresaEditarAbierto.value = true
      consultarEmpresas(modalEditar.empresa, 'editar')
      return
    }
    indiceEmpresaEditarActivo.value = calcularSiguienteIndiceLista(
      indiceEmpresaEditarActivo.value,
      sugerenciasEmpresaEditar.value.length,
      e.key === 'ArrowDown' ? 'down' : 'up'
    )
    return
  }
  if (e.key === 'Enter' && dropdownEmpresaEditarAbierto.value && indiceEmpresaEditarActivo.value >= 0) {
    const elegida = sugerenciasEmpresaEditar.value[indiceEmpresaEditarActivo.value]
    if (elegida) {
      e.preventDefault()
      seleccionarEmpresaEditar(elegida)
    }
  }
}

const cerrarDropdownEmpresaEditarConRetardo = () => {
  setTimeout(() => {
    dropdownEmpresaEditarAbierto.value = false
  }, 150)
}

const guardarCorreccion = async () => {
  const validacion = validarFormularioAsignacion(modalEditar, {
    modo: 'editar',
    fechaMaxima,
    encargadoObligatorio: Boolean(modalEditar.encargado_original)
  })
  erroresEditar.value = validacion.errores
  if (!validacion.valido) {
    return
  }

  enviando.value = true
  try {
    const esOtro = modalEditar.area_seleccion === VALOR_AREA_OTRO
    const payload = {
      area_id: esOtro ? null : Number(modalEditar.area_seleccion),
      area_otro: esOtro ? modalEditar.area_otro.trim() : null,
      empresa: modalEditar.empresa.trim(),
      fecha_inicio: modalEditar.fecha_inicio
    }
    // Solo se envía si tiene valor: una asignación antigua sin encargado puede corregirse sin él
    const encargado = normalizarEncargadoNombre(modalEditar.encargado_nombre)
    if (encargado) {
      payload.encargado_nombre = encargado
    }
    const res = await axios.patch(
      `/api/supervision/asignaciones/${modalEditar.pasante_id}`,
      payload,
      obtenerConfigAuth()
    )

    cerrarModalEditar()
    notificar('ok', res.data?.mensaje || 'Datos de la pasantía actualizados correctamente.')
    await recargarTodo()
  } catch (err) {
    if (err.response?.data?.errores?.encargado_nombre) {
      erroresEditar.value = { ...erroresEditar.value, encargado_nombre: err.response.data.errores.encargado_nombre[0] }
    }
    notificar('error', err.response?.data?.mensaje || 'No se pudieron guardar los cambios.')
  } finally {
    enviando.value = false
  }
}
</script>

<template>
  <section class="bg-white rounded-[16px] p-5 lg:p-6 shadow-xs border border-gray-200/80 space-y-6">
    <!-- ENCABEZADO -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2
          class="text-[20px] font-normal text-[#000B58] leading-snug"
          style="font-family: 'Lora', Georgia, serif;"
        >
          Asignar pasantes
        </h2>
        <p class="text-xs text-gray-500 mt-0.5">
          Asigna un estudiante activo a un supervisor UGB o corrige área, empresa y fecha de inicio.
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-2 text-xs">
        <span class="px-2.5 py-1 rounded-full bg-amber-50 text-amber-800 border border-amber-200 font-medium">
          Sin asignar: {{ metaLista.total_sin_asignar }}
        </span>
        <span class="px-2.5 py-1 rounded-full bg-blue-50 text-[#000B58] border border-blue-200 font-medium">
          Asignados: {{ metaLista.total_asignados }}
        </span>
      </div>
    </div>

    <div v-if="cargandoInicial" class="py-10 text-center text-sm text-gray-500">
      Cargando catálogos de supervisores y pasantes...
    </div>

    <div v-else class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
      <!-- PANEL IZQUIERDO: FORMULARIO DE ASIGNACIÓN -->
      <form
        novalidate
        @submit.prevent="prepararEnvioAsignacion"
        class="lg:col-span-5 space-y-4 border border-gray-200 rounded-[12px] p-4 bg-gray-50/70"
      >
        <h3
          class="text-[17px] font-normal text-[#000B58]"
          style="font-family: 'Lora', Georgia, serif;"
        >
          Nueva asignación
        </h3>

        <!-- 1. Pasante (combobox con búsqueda servidor) -->
        <div class="relative">
          <label for="asig-pasante-busqueda" class="block text-xs font-semibold text-gray-700 mb-1">
            1. Pasante <span class="text-rose-600">*</span>
          </label>
          <input
            id="asig-pasante-busqueda"
            v-model="busquedaPasanteInput"
            type="text"
            role="combobox"
            autocomplete="off"
            placeholder="Buscar estudiante por nombre, correo o carnet..."
            :aria-expanded="dropdownPasanteAbierto ? 'true' : 'false'"
            aria-controls="lista-sugerencias-pasante"
            aria-autocomplete="list"
            :aria-activedescendant="indicePasanteActivo >= 0 ? `pasante-opcion-${indicePasanteActivo}` : undefined"
            :aria-invalid="erroresForm.pasante ? 'true' : 'false'"
            :aria-describedby="erroresForm.pasante ? 'asig-pasante-error' : undefined"
            @focus="abrirComboboxPasante"
            @input="manejarInputPasante"
            @keydown="manejarTecladoPasante"
            @blur="cerrarDropdownPasanteConRetardo"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          />

          <ul
            v-if="dropdownPasanteAbierto"
            id="lista-sugerencias-pasante"
            role="listbox"
            aria-label="Sugerencias de pasantes"
            class="absolute z-20 left-0 right-0 mt-1 max-h-56 overflow-y-auto bg-white border border-gray-200 rounded-lg shadow-lg divide-y divide-gray-100"
          >
            <li v-if="cargandoSugPasante" class="px-3 py-2 text-xs text-gray-500">
              Buscando pasantes...
            </li>
            <li v-else-if="sugerenciasPasante.length === 0" class="px-3 py-2 text-xs text-gray-500">
              No se encontraron estudiantes activos.
            </li>
            <li
              v-for="(item, idx) in sugerenciasPasante"
              v-else
              :id="`pasante-opcion-${idx}`"
              :key="item.user_id"
              role="option"
              :aria-selected="idx === indicePasanteActivo ? 'true' : 'false'"
              @mousedown.prevent="seleccionarPasante(item)"
              class="px-3 py-2 text-xs cursor-pointer transition-colors"
              :class="idx === indicePasanteActivo ? 'bg-[#000B58]/10 text-[#000B58]' : 'hover:bg-gray-50 text-gray-800'"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="font-semibold">{{ item.nombre_completo }}</span>
                <span
                  class="px-1.5 py-0.5 rounded text-[10px] font-medium shrink-0"
                  :class="item.supervisor_id ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-600'"
                >
                  {{ item.supervisor_id ? `Sup.: ${item.supervisor_nombre}` : (item.tiene_ficha_pasante ? 'Sin asignar' : 'Sin ficha previa') }}
                </span>
              </div>
              <div class="text-[11px] text-gray-500 mt-0.5">
                {{ item.codigo_estudiante || 'Sin carnet' }} · {{ item.correo }}
              </div>
            </li>
          </ul>

          <p
            v-if="erroresForm.pasante"
            id="asig-pasante-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.pasante }}
          </p>

          <!-- Aviso de reasignación exacto -->
          <div
            v-if="avisoReasignacion"
            role="status"
            class="mt-2 px-3 py-2 rounded-lg bg-amber-50 border border-amber-300 text-amber-900 text-xs"
          >
            {{ avisoReasignacion }}
          </div>
        </div>

        <!-- 2. Supervisor responsable -->
        <div>
          <label for="asig-supervisor" class="block text-xs font-semibold text-gray-700 mb-1">
            2. Supervisor responsable <span class="text-rose-600">*</span>
          </label>
          <select
            id="asig-supervisor"
            v-model="form.supervisor_id"
            :aria-invalid="erroresForm.supervisor ? 'true' : 'false'"
            :aria-describedby="erroresForm.supervisor ? 'asig-supervisor-error' : undefined"
            @change="delete erroresForm.supervisor"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          >
            <option value="">Selecciona un supervisor activo...</option>
            <option
              v-for="sup in supervisores"
              :key="sup.correo"
              :value="sup.user_id ? String(sup.user_id) : ''"
              :disabled="!sup.asignable"
            >
              {{ sup.nombre_completo }} ({{ sup.total_pasantes_asignados }} asignados){{ sup.asignable ? '' : ' — Sin cuenta' }}
            </option>
          </select>
          <p
            v-if="erroresForm.supervisor"
            id="asig-supervisor-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.supervisor }}
          </p>
        </div>

        <!-- 3. Área de pasantía + Otro -->
        <div>
          <label for="asig-area" class="block text-xs font-semibold text-gray-700 mb-1">
            3. Área de pasantía <span class="text-rose-600">*</span>
          </label>
          <select
            id="asig-area"
            v-model="form.area_seleccion"
            :aria-invalid="erroresForm.area ? 'true' : 'false'"
            :aria-describedby="erroresForm.area ? 'asig-area-error' : undefined"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          >
            <option value="">Selecciona un área...</option>
            <option v-for="area in areasCatalogo" :key="area.id" :value="String(area.id)">
              {{ area.nombre }}
            </option>
            <option :value="VALOR_AREA_OTRO">Otro</option>
          </select>
          <p
            v-if="erroresForm.area"
            id="asig-area-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.area }}
          </p>

          <div v-if="form.area_seleccion === VALOR_AREA_OTRO" class="mt-2.5">
            <label for="asig-area-otro" class="block text-xs font-semibold text-gray-700 mb-1">
              Especifica el área <span class="text-rose-600">*</span>
            </label>
            <input
              id="asig-area-otro"
              v-model="form.area_otro"
              type="text"
              :maxlength="MAX_AREA_OTRO_CHARS"
              placeholder="Ej. Ciencia de Datos"
              :aria-invalid="erroresForm.area_otro ? 'true' : 'false'"
              aria-describedby="asig-area-otro-error asig-area-otro-hint"
              @input="delete erroresForm.area_otro"
              class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
            />
            <p
              v-if="coincidenciaOtroCatalogo"
              id="asig-area-otro-hint"
              class="text-xs text-[#005596] mt-1"
            >
              Coincide con el catálogo: se guardará como {{ coincidenciaOtroCatalogo.nombre }}.
            </p>
            <p
              v-if="erroresForm.area_otro"
              id="asig-area-otro-error"
              role="alert"
              class="text-xs text-rose-700 mt-1"
            >
              {{ erroresForm.area_otro }}
            </p>
          </div>
        </div>

        <!-- 4. Empresa (combobox con autocompletado y detección de coincidencia) -->
        <div class="relative">
          <label for="asig-empresa" class="block text-xs font-semibold text-gray-700 mb-1">
            4. Empresa <span class="text-rose-600">*</span>
          </label>
          <input
            id="asig-empresa"
            v-model="form.empresa"
            type="text"
            role="combobox"
            autocomplete="off"
            :maxlength="MAX_EMPRESA_CHARS"
            placeholder="Escribe el nombre de la empresa..."
            :aria-expanded="dropdownEmpresaAbierto && sugerenciasEmpresa.length > 0 ? 'true' : 'false'"
            aria-controls="lista-sugerencias-empresa"
            aria-autocomplete="list"
            :aria-activedescendant="indiceEmpresaActivo >= 0 ? `empresa-opcion-${indiceEmpresaActivo}` : undefined"
            :aria-invalid="erroresForm.empresa ? 'true' : 'false'"
            aria-describedby="asig-empresa-error asig-empresa-existente"
            @focus="consultarEmpresas(form.empresa, 'crear'); dropdownEmpresaAbierto = true"
            @input="manejarInputEmpresa"
            @keydown="manejarTecladoEmpresa"
            @blur="cerrarDropdownEmpresaConRetardo"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          />

          <ul
            v-if="dropdownEmpresaAbierto && sugerenciasEmpresa.length > 0"
            id="lista-sugerencias-empresa"
            role="listbox"
            aria-label="Sugerencias de empresas"
            class="absolute z-20 left-0 right-0 mt-1 max-h-44 overflow-y-auto bg-white border border-gray-200 rounded-lg shadow-lg divide-y divide-gray-100"
          >
            <li
              v-for="(emp, idx) in sugerenciasEmpresa"
              :id="`empresa-opcion-${idx}`"
              :key="emp.id"
              role="option"
              :aria-selected="idx === indiceEmpresaActivo ? 'true' : 'false'"
              @mousedown.prevent="seleccionarEmpresa(emp)"
              class="px-3 py-2 text-xs cursor-pointer"
              :class="idx === indiceEmpresaActivo ? 'bg-[#000B58]/10 text-[#000B58] font-semibold' : 'hover:bg-gray-50 text-gray-800'"
            >
              {{ emp.nombre }}
            </li>
          </ul>

          <p
            v-if="avisoEmpresaExistente"
            id="asig-empresa-existente"
            class="text-xs text-[#005596] mt-1"
          >
            {{ avisoEmpresaExistente }}
          </p>
          <p
            v-if="erroresForm.empresa"
            id="asig-empresa-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.empresa }}
          </p>
        </div>

        <!-- 5. Encargado en la empresa (persona de la empresa que tiene al pasante a su cargo) -->
        <div>
          <label for="asig-encargado" class="block text-xs font-semibold text-gray-700 mb-1">
            5. Encargado en la empresa <span class="text-rose-600">*</span>
          </label>
          <input
            id="asig-encargado"
            v-model="form.encargado_nombre"
            type="text"
            autocomplete="off"
            :maxlength="MAX_ENCARGADO_CHARS"
            placeholder="Ej.: Ing. Ana Ramírez"
            :aria-invalid="erroresForm.encargado_nombre ? 'true' : 'false'"
            aria-describedby="asig-encargado-ayuda asig-encargado-error"
            @input="delete erroresForm.encargado_nombre"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          />
          <p id="asig-encargado-ayuda" class="text-xs text-gray-500 mt-1">
            Persona de la empresa que tiene al pasante a su cargo (no es el supervisor).
          </p>
          <p
            v-if="erroresForm.encargado_nombre"
            id="asig-encargado-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.encargado_nombre }}
          </p>
        </div>

        <!-- 6. Fecha de inicio -->
        <div>
          <label for="asig-fecha-inicio" class="block text-xs font-semibold text-gray-700 mb-1">
            6. Fecha de inicio de pasantía <span class="text-rose-600">*</span>
          </label>
          <input
            id="asig-fecha-inicio"
            v-model="form.fecha_inicio"
            type="date"
            :min="FECHA_MINIMA_PASANTIA"
            :max="fechaMaxima"
            :aria-invalid="erroresForm.fecha_inicio ? 'true' : 'false'"
            :aria-describedby="erroresForm.fecha_inicio ? 'asig-fecha-error' : undefined"
            @input="delete erroresForm.fecha_inicio"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          />
          <p
            v-if="erroresForm.fecha_inicio"
            id="asig-fecha-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.fecha_inicio }}
          </p>
        </div>

        <!-- 7. Observaciones -->
        <div>
          <div class="flex items-center justify-between mb-1">
            <label for="asig-observaciones" class="block text-xs font-semibold text-gray-700">
              7. Observaciones (opcional)
            </label>
            <span class="text-[11px] text-gray-400">
              {{ form.observaciones.length }}/{{ MAX_OBSERVACIONES_CHARS }}
            </span>
          </div>
          <textarea
            id="asig-observaciones"
            v-model="form.observaciones"
            rows="2"
            :maxlength="MAX_OBSERVACIONES_CHARS"
            placeholder="Ej. Seguimiento Ciclo I..."
            :aria-invalid="erroresForm.observaciones ? 'true' : 'false'"
            :aria-describedby="erroresForm.observaciones ? 'asig-obs-error' : undefined"
            @input="delete erroresForm.observaciones"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
          />
          <p
            v-if="erroresForm.observaciones"
            id="asig-obs-error"
            role="alert"
            class="text-xs text-rose-700 mt-1"
          >
            {{ erroresForm.observaciones }}
          </p>
        </div>

        <button
          type="submit"
          :disabled="enviando"
          class="w-full min-h-[44px] py-2.5 px-4 rounded-lg bg-[#000B58] hover:bg-[#001489] text-white text-sm font-semibold transition cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
        >
          {{ enviando ? 'Asignando...' : 'Asignar pasante' }}
        </button>

        <!-- Carga actual por supervisor -->
        <div class="pt-3 border-t border-gray-200 space-y-2">
          <div class="text-xs font-semibold text-gray-600">Carga actual por supervisor</div>
          <div
            v-for="sup in supervisores"
            :key="sup.correo + '-carga'"
            class="flex items-center justify-between text-xs bg-white px-3 py-2 rounded-lg border border-gray-200"
          >
            <div class="truncate pr-2">
              <div class="font-semibold text-gray-800 truncate">{{ sup.nombre_completo }}</div>
              <div class="text-[11px] text-gray-500 truncate">{{ sup.correo }}</div>
            </div>
            <span
              class="px-2 py-0.5 rounded-full font-semibold shrink-0"
              :class="sup.asignable ? 'bg-blue-50 text-[#000B58]' : 'bg-gray-100 text-gray-500'"
            >
              {{ sup.asignable ? `${sup.total_pasantes_asignados} pasantes` : 'Pendiente' }}
            </span>
          </div>
        </div>
      </form>

      <!-- PANEL DERECHO: LISTADO PAGINADO DEL SERVIDOR -->
      <div class="lg:col-span-7 space-y-4">
        <div class="flex flex-col sm:flex-row gap-3">
          <div class="flex-1">
            <label for="lista-pasantes-busqueda" class="sr-only">Buscar en lista de pasantes</label>
            <input
              id="lista-pasantes-busqueda"
              v-model="busquedaLista"
              type="search"
              placeholder="Buscar por nombre, correo, carnet, empresa o supervisor..."
              class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/20 focus:border-[#000B58]"
            />
          </div>
          <div>
            <label for="lista-pasantes-filtro" class="sr-only">Filtrar estado de asignación</label>
            <select
              id="lista-pasantes-filtro"
              v-model="filtroLista"
              class="w-full sm:w-auto px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
            >
              <option value="todos">Todos ({{ metaLista.total_general }})</option>
              <option value="sin_asignar">Sin asignar ({{ metaLista.total_sin_asignar }})</option>
              <option value="asignados">Ya asignados ({{ metaLista.total_asignados }})</option>
            </select>
          </div>
        </div>

        <div v-if="cargandoLista" class="py-10 text-center text-sm text-gray-500 border border-gray-200 rounded-xl">
          Cargando pasantes...
        </div>

        <div
          v-else-if="pasantesLista.length === 0"
          class="py-10 text-center text-sm text-gray-500 border border-dashed border-gray-200 rounded-xl"
        >
          No se encontraron estudiantes activos con ese criterio.
        </div>

        <template v-else>
          <!-- TABLA ESCRITORIO -->
          <div class="hidden md:block overflow-x-auto border border-gray-200 rounded-xl">
            <table class="w-full text-left border-collapse text-sm">
              <thead class="bg-gray-50">
                <tr class="border-b border-gray-200 text-xs uppercase text-gray-500">
                  <th class="py-2.5 px-3">Estudiante</th>
                  <th class="py-2.5 px-3">Supervisor y detalles</th>
                  <th class="py-2.5 px-3 text-right">Acciones</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-for="p in pasantesLista" :key="p.user_id" class="hover:bg-gray-50/70">
                  <td class="py-3 px-3 align-top">
                    <div class="font-semibold text-gray-900">{{ p.nombre_completo }}</div>
                    <div class="text-xs text-gray-500">
                      {{ p.codigo_estudiante || 'Sin carnet' }} · {{ p.correo }}
                    </div>
                    <span
                      v-if="!p.tiene_ficha_pasante"
                      class="inline-block mt-1 px-2 py-0.5 rounded bg-gray-100 text-gray-600 text-[11px] font-medium"
                    >
                      Sin ficha previa
                    </span>
                  </td>
                  <td class="py-3 px-3 align-top text-xs">
                    <div class="font-medium" :class="p.supervisor_id ? 'text-[#000B58]' : 'text-amber-700'">
                      {{ p.supervisor_nombre || 'Sin supervisor asignado' }}
                    </div>
                    <div v-if="p.supervisor_id || p.empresa" class="text-gray-600 mt-0.5">
                      {{ p.area }} · {{ p.empresa || 'Sin empresa' }}
                    </div>
                    <div v-if="p.fecha_inicio" class="text-gray-500 mt-0.5">
                      Inicio: {{ p.fecha_inicio }}
                    </div>
                  </td>
                  <td class="py-3 px-3 align-top text-right">
                    <div class="flex flex-col items-end gap-1.5">
                      <button
                        type="button"
                        @click="seleccionarPasante(p)"
                        class="text-xs font-semibold text-[#000B58] hover:underline cursor-pointer"
                      >
                        {{ p.supervisor_id ? 'Reasignar' : 'Seleccionar' }}
                      </button>
                      <button
                        v-if="p.pasante_id && p.supervisor_id"
                        type="button"
                        @click="abrirModalEditar(p)"
                        class="text-xs font-semibold text-[#005596] hover:underline cursor-pointer"
                      >
                        Editar datos
                      </button>
                      <button
                        v-if="p.pasante_id && p.supervisor_id"
                        type="button"
                        :disabled="enviando"
                        @click="solicitarQuitarAsignacion(p)"
                        class="text-xs font-semibold text-rose-700 hover:underline cursor-pointer disabled:opacity-50"
                      >
                        Quitar asignación
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- TARJETAS MÓVIL (< 768px) -->
          <div class="md:hidden space-y-3">
            <article
              v-for="p in pasantesLista"
              :key="'mob-' + p.user_id"
              class="border border-gray-200 rounded-xl p-4 space-y-2.5 bg-white"
            >
              <div class="flex items-start justify-between gap-2">
                <div>
                  <div class="font-semibold text-gray-900 text-sm">{{ p.nombre_completo }}</div>
                  <div class="text-xs text-gray-500">{{ p.codigo_estudiante || 'Sin carnet' }} · {{ p.correo }}</div>
                </div>
                <span
                  v-if="!p.tiene_ficha_pasante"
                  class="px-2 py-0.5 rounded bg-gray-100 text-gray-600 text-[11px] font-medium shrink-0"
                >
                  Sin ficha previa
                </span>
              </div>
              <div class="text-xs space-y-0.5">
                <div class="font-medium" :class="p.supervisor_id ? 'text-[#000B58]' : 'text-amber-700'">
                  {{ p.supervisor_nombre || 'Sin supervisor asignado' }}
                </div>
                <div v-if="p.supervisor_id || p.empresa" class="text-gray-600">
                  {{ p.area }} · {{ p.empresa || 'Sin empresa' }}
                </div>
                <div v-if="p.fecha_inicio" class="text-gray-500">
                  Inicio: {{ p.fecha_inicio }}
                </div>
              </div>
              <div class="flex flex-wrap gap-2 pt-1">
                <button
                  type="button"
                  @click="seleccionarPasante(p)"
                  class="min-h-[38px] px-3 py-1.5 rounded-lg border border-[#000B58] text-[#000B58] text-xs font-semibold cursor-pointer"
                >
                  {{ p.supervisor_id ? 'Reasignar' : 'Seleccionar' }}
                </button>
                <button
                  v-if="p.pasante_id && p.supervisor_id"
                  type="button"
                  @click="abrirModalEditar(p)"
                  class="min-h-[38px] px-3 py-1.5 rounded-lg border border-gray-300 text-gray-700 text-xs font-semibold cursor-pointer"
                >
                  Editar datos
                </button>
                <button
                  v-if="p.pasante_id && p.supervisor_id"
                  type="button"
                  :disabled="enviando"
                  @click="solicitarQuitarAsignacion(p)"
                  class="min-h-[38px] px-3 py-1.5 rounded-lg border border-rose-300 text-rose-700 text-xs font-semibold cursor-pointer disabled:opacity-50"
                >
                  Quitar asignación
                </button>
              </div>
            </article>
          </div>

          <!-- PAGINACIÓN -->
          <div class="flex items-center justify-between gap-3 pt-1 text-xs text-gray-600">
            <span>Mostrando {{ pasantesLista.length }} de {{ metaLista.total }} estudiantes</span>
            <div class="flex items-center gap-2">
              <button
                type="button"
                :disabled="metaLista.pagina <= 1 || cargandoLista"
                @click="irAPagina(metaLista.pagina - 1)"
                class="px-3 py-1.5 rounded-lg border border-gray-300 bg-white font-semibold disabled:opacity-40 cursor-pointer"
              >
                Anterior
              </button>
              <span>Página {{ metaLista.pagina }} de {{ metaLista.ultima_pagina }}</span>
              <button
                type="button"
                :disabled="metaLista.pagina >= metaLista.ultima_pagina || cargandoLista"
                @click="irAPagina(metaLista.pagina + 1)"
                class="px-3 py-1.5 rounded-lg border border-gray-300 bg-white font-semibold disabled:opacity-40 cursor-pointer"
              >
                Siguiente
              </button>
            </div>
          </div>
        </template>
      </div>
    </div>

    <!-- MODAL DE CONFIRMACIÓN (REASIGNAR / QUITAR) -->
    <div
      v-if="dialogoConfirmacion.abierto"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 px-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="titulo-dialogo-confirmacion"
    >
      <div class="bg-white rounded-[16px] max-w-md w-full p-6 shadow-xl space-y-4">
        <h3
          id="titulo-dialogo-confirmacion"
          class="text-lg font-normal text-[#000B58]"
          style="font-family: 'Lora', Georgia, serif;"
        >
          {{ dialogoConfirmacion.titulo }}
        </h3>
        <p class="text-sm text-gray-700">
          {{ dialogoConfirmacion.mensaje }}
        </p>
        <div class="flex justify-end gap-2.5 pt-2">
          <button
            type="button"
            @click="cerrarConfirmacion"
            class="min-h-[40px] px-4 py-2 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 cursor-pointer"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="enviando"
            @click="dialogoConfirmacion.tipo === 'reasignar' ? ejecutarAsignacion() : ejecutarQuitarAsignacion()"
            class="min-h-[40px] px-4 py-2 rounded-lg text-sm font-semibold text-white cursor-pointer disabled:opacity-50"
            :class="dialogoConfirmacion.tipo === 'quitar' ? 'bg-rose-700 hover:bg-rose-800' : 'bg-[#000B58] hover:bg-[#001489]'"
          >
            {{ dialogoConfirmacion.tipo === 'quitar' ? 'Sí, quitar asignación' : 'Confirmar reasignación' }}
          </button>
        </div>
      </div>
    </div>

    <!-- MODAL DE CORRECCIÓN DE ÁREA, EMPRESA Y FECHA -->
    <div
      v-if="modalEditar.abierto"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 px-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="titulo-modal-editar"
    >
      <form
        novalidate
        @submit.prevent="guardarCorreccion"
        class="bg-white rounded-[16px] max-w-lg w-full p-6 shadow-xl space-y-4"
      >
        <div>
          <h3
            id="titulo-modal-editar"
            class="text-lg font-normal text-[#000B58]"
            style="font-family: 'Lora', Georgia, serif;"
          >
            Corregir datos de pasantía
          </h3>
          <p class="text-xs text-gray-500 mt-1">
            {{ modalEditar.nombre_pasante }} · Supervisor actual: {{ modalEditar.supervisor_nombre }} (no cambia al guardar).
          </p>
        </div>

        <div>
          <label for="edit-area" class="block text-xs font-semibold text-gray-700 mb-1">
            Área de pasantía <span class="text-rose-600">*</span>
          </label>
          <select
            id="edit-area"
            v-model="modalEditar.area_seleccion"
            :aria-invalid="erroresEditar.area ? 'true' : 'false'"
            :aria-describedby="erroresEditar.area ? 'edit-area-error' : undefined"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
          >
            <option value="">Selecciona un área...</option>
            <option v-for="area in areasCatalogo" :key="'ed-' + area.id" :value="String(area.id)">
              {{ area.nombre }}
            </option>
            <option :value="VALOR_AREA_OTRO">Otro</option>
          </select>
          <p v-if="erroresEditar.area" id="edit-area-error" role="alert" class="text-xs text-rose-700 mt-1">
            {{ erroresEditar.area }}
          </p>

          <div v-if="modalEditar.area_seleccion === VALOR_AREA_OTRO" class="mt-2">
            <label for="edit-area-otro" class="block text-xs font-semibold text-gray-700 mb-1">
              Especifica el área <span class="text-rose-600">*</span>
            </label>
            <input
              id="edit-area-otro"
              v-model="modalEditar.area_otro"
              type="text"
              :maxlength="MAX_AREA_OTRO_CHARS"
              :aria-invalid="erroresEditar.area_otro ? 'true' : 'false'"
              aria-describedby="edit-area-otro-error edit-area-otro-hint"
              @input="delete erroresEditar.area_otro"
              class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
            />
            <p v-if="coincidenciaOtroEditarCatalogo" id="edit-area-otro-hint" class="text-xs text-[#005596] mt-1">
              Coincide con el catálogo: se guardará como {{ coincidenciaOtroEditarCatalogo.nombre }}.
            </p>
            <p v-if="erroresEditar.area_otro" id="edit-area-otro-error" role="alert" class="text-xs text-rose-700 mt-1">
              {{ erroresEditar.area_otro }}
            </p>
          </div>
        </div>

        <div class="relative">
          <label for="edit-empresa" class="block text-xs font-semibold text-gray-700 mb-1">
            Empresa <span class="text-rose-600">*</span>
          </label>
          <input
            id="edit-empresa"
            v-model="modalEditar.empresa"
            type="text"
            role="combobox"
            autocomplete="off"
            :maxlength="MAX_EMPRESA_CHARS"
            :aria-expanded="dropdownEmpresaEditarAbierto && sugerenciasEmpresaEditar.length > 0 ? 'true' : 'false'"
            aria-controls="lista-sugerencias-empresa-editar"
            aria-autocomplete="list"
            :aria-activedescendant="indiceEmpresaEditarActivo >= 0 ? `empresa-editar-opcion-${indiceEmpresaEditarActivo}` : undefined"
            :aria-invalid="erroresEditar.empresa ? 'true' : 'false'"
            aria-describedby="edit-empresa-error edit-empresa-existente"
            @focus="consultarEmpresas(modalEditar.empresa, 'editar'); dropdownEmpresaEditarAbierto = true"
            @input="manejarInputEmpresaEditar"
            @keydown="manejarTecladoEmpresaEditar"
            @blur="cerrarDropdownEmpresaEditarConRetardo"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
          />
          <ul
            v-if="dropdownEmpresaEditarAbierto && sugerenciasEmpresaEditar.length > 0"
            id="lista-sugerencias-empresa-editar"
            role="listbox"
            class="absolute z-20 left-0 right-0 mt-1 max-h-40 overflow-y-auto bg-white border border-gray-200 rounded-lg shadow-lg divide-y divide-gray-100"
          >
            <li
              v-for="(emp, idx) in sugerenciasEmpresaEditar"
              :id="`empresa-editar-opcion-${idx}`"
              :key="'ed-emp-' + emp.id"
              role="option"
              :aria-selected="idx === indiceEmpresaEditarActivo ? 'true' : 'false'"
              @mousedown.prevent="seleccionarEmpresaEditar(emp)"
              class="px-3 py-2 text-xs cursor-pointer"
              :class="idx === indiceEmpresaEditarActivo ? 'bg-[#000B58]/10 text-[#000B58] font-semibold' : 'hover:bg-gray-50 text-gray-800'"
            >
              {{ emp.nombre }}
            </li>
          </ul>
          <p v-if="avisoEmpresaEditarExistente" id="edit-empresa-existente" class="text-xs text-[#005596] mt-1">
            {{ avisoEmpresaEditarExistente }}
          </p>
          <p v-if="erroresEditar.empresa" id="edit-empresa-error" role="alert" class="text-xs text-rose-700 mt-1">
            {{ erroresEditar.empresa }}
          </p>
        </div>

        <div>
          <label for="edit-encargado" class="block text-xs font-semibold text-gray-700 mb-1">
            Encargado en la empresa <span v-if="modalEditar.encargado_original" class="text-rose-600">*</span>
          </label>
          <input
            id="edit-encargado"
            v-model="modalEditar.encargado_nombre"
            type="text"
            autocomplete="off"
            :maxlength="MAX_ENCARGADO_CHARS"
            placeholder="Ej.: Ing. Ana Ramírez"
            :aria-invalid="erroresEditar.encargado_nombre ? 'true' : 'false'"
            aria-describedby="edit-encargado-ayuda edit-encargado-error"
            @input="delete erroresEditar.encargado_nombre"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
          />
          <p id="edit-encargado-ayuda" class="text-xs text-gray-500 mt-1">
            {{ modalEditar.encargado_original
              ? 'Persona de la empresa que tiene al pasante a su cargo (no es el supervisor).'
              : 'Aún sin registrar. Puedes agregarlo ahora (no es el supervisor).' }}
          </p>
          <p v-if="erroresEditar.encargado_nombre" id="edit-encargado-error" role="alert" class="text-xs text-rose-700 mt-1">
            {{ erroresEditar.encargado_nombre }}
          </p>
        </div>

        <div>
          <label for="edit-fecha-inicio" class="block text-xs font-semibold text-gray-700 mb-1">
            Fecha de inicio de pasantía <span class="text-rose-600">*</span>
          </label>
          <input
            id="edit-fecha-inicio"
            v-model="modalEditar.fecha_inicio"
            type="date"
            :min="FECHA_MINIMA_PASANTIA"
            :max="fechaMaxima"
            :aria-invalid="erroresEditar.fecha_inicio ? 'true' : 'false'"
            :aria-describedby="erroresEditar.fecha_inicio ? 'edit-fecha-error' : undefined"
            @input="delete erroresEditar.fecha_inicio"
            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
          />
          <p v-if="erroresEditar.fecha_inicio" id="edit-fecha-error" role="alert" class="text-xs text-rose-700 mt-1">
            {{ erroresEditar.fecha_inicio }}
          </p>
        </div>

        <div class="flex justify-end gap-2.5 pt-2">
          <button
            type="button"
            @click="cerrarModalEditar"
            class="min-h-[40px] px-4 py-2 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 cursor-pointer"
          >
            Cancelar
          </button>
          <button
            type="submit"
            :disabled="enviando"
            class="min-h-[40px] px-4 py-2 rounded-lg bg-[#000B58] hover:bg-[#001489] text-white text-sm font-semibold cursor-pointer disabled:opacity-50"
          >
            {{ enviando ? 'Guardando...' : 'Guardar corrección' }}
          </button>
        </div>
      </form>
    </div>
  </section>
</template>
