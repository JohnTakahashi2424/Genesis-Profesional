<script setup>
import { ref, reactive, watch, onMounted, onUnmounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import {
  obtenerEtiquetaRolUsuario,
  validarCambioEstadoUsuario,
  validarFormularioPersonal
} from '../utils/gestionUsuarios'

const emit = defineEmits(['actualizado', 'feedback'])

const pestanaActiva = ref('usuarios')
const usuarioActual = ref(authStorage.getUser())

const obtenerConfigAuth = (params = undefined) => ({
  headers: {
    Authorization: `Bearer ${authStorage.getToken()}`
  },
  ...(params ? { params } : {})
})

// ---- PESTAÑA 1: USUARIOS ----
const usuarios = ref([])
const metaUsuarios = ref({ current_page: 1, last_page: 1, per_page: 20, total: 0 })
const cargandoUsuarios = ref(false)
const filtrosUsuarios = reactive({
  search: '',
  rol: 'todos',
  estado: 'todos',
  page: 1
})

// Modal confirmación cambio de estado
const modalEstadoAbierto = ref(false)
const usuarioEstadoObjetivo = ref(null)
const estadoDestino = ref('inactivo')
const motivoEstado = ref('')
const erroresEstado = ref({})
const guardandoEstado = ref(false)

// ---- PESTAÑA 2: PERSONAL ADMINISTRATIVO ----
const personal = ref([])
const metaPersonal = ref({ current_page: 1, last_page: 1, per_page: 20, total: 0 })
const cargandoPersonal = ref(false)
const filtrosPersonal = reactive({
  search: '',
  rol: 'todos',
  estado: 'todos',
  page: 1
})

// Modal alta/edición de personal
const modalPersonalAbierto = ref(false)
const personalEditandoId = ref(null)
const formPersonal = reactive({
  nombres: '',
  apellidos: '',
  correo: '',
  rol: 'supervisor',
  estado: 'activo',
  titulo: '',
  facultad: ''
})
const erroresPersonal = ref({})
const errorModalPersonal = ref('')
const guardandoPersonal = ref(false)

let timerBusquedaUsuarios = null
let timerBusquedaPersonal = null

const cargarUsuarios = async () => {
  cargandoUsuarios.value = true
  try {
    const params = {
      page: filtrosUsuarios.page,
      per_page: 20
    }
    if (filtrosUsuarios.search.trim()) {
      params.search = filtrosUsuarios.search.trim()
    }
    if (filtrosUsuarios.rol !== 'todos') {
      params.rol = filtrosUsuarios.rol
    }
    if (filtrosUsuarios.estado !== 'todos') {
      params.estado = filtrosUsuarios.estado
    }

    const res = await axios.get('/api/gestion/usuarios', obtenerConfigAuth(params))
    usuarios.value = Array.isArray(res.data?.data) ? res.data.data : []
    metaUsuarios.value = res.data?.meta || { current_page: 1, last_page: 1, per_page: 20, total: usuarios.value.length }
  } catch (err) {
    logger.warn('Error al cargar usuarios:', err?.message)
    emit('feedback', 'error', err.response?.data?.mensaje || 'No se pudo cargar el listado de usuarios.')
  } finally {
    cargandoUsuarios.value = false
  }
}

const cargarPersonal = async () => {
  cargandoPersonal.value = true
  try {
    const params = {
      page: filtrosPersonal.page,
      per_page: 20
    }
    if (filtrosPersonal.search.trim()) {
      params.search = filtrosPersonal.search.trim()
    }
    if (filtrosPersonal.rol !== 'todos') {
      params.rol = filtrosPersonal.rol
    }
    if (filtrosPersonal.estado !== 'todos') {
      params.estado = filtrosPersonal.estado
    }

    const res = await axios.get('/api/gestion/personal', obtenerConfigAuth(params))
    personal.value = Array.isArray(res.data?.data) ? res.data.data : []
    metaPersonal.value = res.data?.meta || { current_page: 1, last_page: 1, per_page: 20, total: personal.value.length }
  } catch (err) {
    logger.warn('Error al cargar personal administrativo:', err?.message)
    emit('feedback', 'error', err.response?.data?.mensaje || 'No se pudo cargar el personal administrativo.')
  } finally {
    cargandoPersonal.value = false
  }
}

const esCuentaPropia = (userId) => {
  const actualId = Number(usuarioActual.value?.id || usuarioActual.value?.user_id || 0)
  return actualId > 0 && actualId === Number(userId)
}

const abrirModalEstado = (usuario) => {
  usuarioEstadoObjetivo.value = usuario
  estadoDestino.value = usuario.estado === 'activo' ? 'inactivo' : 'activo'
  motivoEstado.value = ''
  erroresEstado.value = {}
  modalEstadoAbierto.value = true
}

const cerrarModalEstado = () => {
  if (guardandoEstado.value) return
  modalEstadoAbierto.value = false
  usuarioEstadoObjetivo.value = null
  motivoEstado.value = ''
  erroresEstado.value = {}
}

const confirmarCambioEstado = async () => {
  if (!usuarioEstadoObjetivo.value) return

  const validacion = validarCambioEstadoUsuario({
    estado: estadoDestino.value,
    motivo: motivoEstado.value
  })
  if (!validacion.valido) {
    erroresEstado.value = validacion.errores
    return
  }

  guardandoEstado.value = true
  erroresEstado.value = {}

  try {
    const res = await axios.patch(
      `/api/gestion/usuarios/${usuarioEstadoObjetivo.value.id}/estado`,
      validacion.payload,
      obtenerConfigAuth()
    )
    modalEstadoAbierto.value = false
    usuarioEstadoObjetivo.value = null
    emit('feedback', 'exito', res.data?.mensaje || 'Estado actualizado correctamente.')
    emit('actualizado')
    await Promise.all([cargarUsuarios(), cargarPersonal()])
  } catch (err) {
    const errsApi = err.response?.data?.errores || {}
    erroresEstado.value = {
      motivo: errsApi.motivo?.[0] || errsApi.estado?.[0] || err.response?.data?.mensaje || 'No se pudo actualizar el estado.'
    }
  } finally {
    guardandoEstado.value = false
  }
}

const abrirModalNuevoPersonal = () => {
  personalEditandoId.value = null
  formPersonal.nombres = ''
  formPersonal.apellidos = ''
  formPersonal.correo = ''
  formPersonal.rol = 'supervisor'
  formPersonal.estado = 'activo'
  formPersonal.titulo = ''
  formPersonal.facultad = ''
  erroresPersonal.value = {}
  errorModalPersonal.value = ''
  modalPersonalAbierto.value = true
}

const abrirModalEditarPersonal = (item) => {
  personalEditandoId.value = item.id
  formPersonal.nombres = item.nombres || ''
  formPersonal.apellidos = item.apellidos || ''
  formPersonal.correo = item.correo || ''
  formPersonal.rol = item.rol || 'supervisor'
  formPersonal.estado = item.estado || 'activo'
  formPersonal.titulo = item.titulo || ''
  formPersonal.facultad = item.facultad || ''
  erroresPersonal.value = {}
  errorModalPersonal.value = ''
  modalPersonalAbierto.value = true
}

const cerrarModalPersonal = () => {
  if (guardandoPersonal.value) return
  modalPersonalAbierto.value = false
  erroresPersonal.value = {}
  errorModalPersonal.value = ''
}

const guardarPersonal = async () => {
  const validacion = validarFormularioPersonal(formPersonal)
  if (!validacion.valido) {
    erroresPersonal.value = validacion.errores
    return
  }

  guardandoPersonal.value = true
  erroresPersonal.value = {}
  errorModalPersonal.value = ''

  try {
    const res = personalEditandoId.value
      ? await axios.patch(`/api/gestion/personal/${personalEditandoId.value}`, validacion.payload, obtenerConfigAuth())
      : await axios.post('/api/gestion/personal', validacion.payload, obtenerConfigAuth())

    modalPersonalAbierto.value = false
    emit('feedback', 'exito', res.data?.mensaje || 'Registro guardado correctamente.')
    emit('actualizado')
    await Promise.all([cargarPersonal(), cargarUsuarios()])
  } catch (err) {
    const errsApi = err.response?.data?.errores || {}
    erroresPersonal.value = {
      nombres: errsApi.nombres?.[0] || '',
      apellidos: errsApi.apellidos?.[0] || '',
      correo: errsApi.correo?.[0] || '',
      rol: errsApi.rol?.[0] || '',
      estado: errsApi.estado?.[0] || '',
      titulo: errsApi.titulo?.[0] || '',
      facultad: errsApi.facultad?.[0] || ''
    }
    errorModalPersonal.value = err.response?.data?.mensaje || 'No se pudo guardar el registro.'
  } finally {
    guardandoPersonal.value = false
  }
}

const manejarTeclaTab = (event) => {
  if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
    event.preventDefault()
    pestanaActiva.value = pestanaActiva.value === 'usuarios' ? 'personal' : 'usuarios'
  }
}

const manejarEscapeGlobal = (event) => {
  if (event.key !== 'Escape') return
  if (modalEstadoAbierto.value) {
    cerrarModalEstado()
  } else if (modalPersonalAbierto.value) {
    cerrarModalPersonal()
  }
}

watch(() => filtrosUsuarios.search, () => {
  if (timerBusquedaUsuarios) clearTimeout(timerBusquedaUsuarios)
  timerBusquedaUsuarios = setTimeout(() => {
    filtrosUsuarios.page = 1
    cargarUsuarios()
  }, 300)
})

watch([() => filtrosUsuarios.rol, () => filtrosUsuarios.estado], () => {
  filtrosUsuarios.page = 1
  cargarUsuarios()
})

watch(() => filtrosPersonal.search, () => {
  if (timerBusquedaPersonal) clearTimeout(timerBusquedaPersonal)
  timerBusquedaPersonal = setTimeout(() => {
    filtrosPersonal.page = 1
    cargarPersonal()
  }, 300)
})

watch([() => filtrosPersonal.rol, () => filtrosPersonal.estado], () => {
  filtrosPersonal.page = 1
  cargarPersonal()
})

onMounted(() => {
  window.addEventListener('keydown', manejarEscapeGlobal)
  cargarUsuarios()
  cargarPersonal()
})

onUnmounted(() => {
  window.removeEventListener('keydown', manejarEscapeGlobal)
  if (timerBusquedaUsuarios) clearTimeout(timerBusquedaUsuarios)
  if (timerBusquedaPersonal) clearTimeout(timerBusquedaPersonal)
})
</script>

<template>
  <section class="bg-white rounded-[16px] p-5 lg:p-6 shadow-xs border border-gray-200/80 space-y-5">
    <!-- ENCABEZADO -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
      <div>
        <h2
          class="text-[22px] font-normal text-[#000B58] leading-snug"
          style="font-family: 'Lora', Georgia, serif;"
        >
          Gestión de usuarios
        </h2>
        <p class="text-xs text-gray-500 mt-0.5">
          Administra cuentas activas e inactivas y el padrón de personal supervisor y vicedecano.
        </p>
      </div>
    </div>

    <!-- PESTAÑAS -->
    <div
      role="tablist"
      aria-label="Secciones de gestión de usuarios"
      class="flex border-b border-gray-200 gap-2"
    >
      <button
        id="tab-gestion-usuarios"
        type="button"
        role="tab"
        :aria-selected="pestanaActiva === 'usuarios' ? 'true' : 'false'"
        aria-controls="panel-gestion-usuarios"
        @click="pestanaActiva = 'usuarios'"
        @keydown="manejarTeclaTab"
        class="px-4 py-2.5 text-sm font-medium border-b-2 transition-colors cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
        :class="pestanaActiva === 'usuarios'
          ? 'border-[#000B58] text-[#000B58]'
          : 'border-transparent text-gray-500 hover:text-gray-800'"
      >
        Usuarios ({{ metaUsuarios.total }})
      </button>
      <button
        id="tab-gestion-personal"
        type="button"
        role="tab"
        :aria-selected="pestanaActiva === 'personal' ? 'true' : 'false'"
        aria-controls="panel-gestion-personal"
        @click="pestanaActiva = 'personal'"
        @keydown="manejarTeclaTab"
        class="px-4 py-2.5 text-sm font-medium border-b-2 transition-colors cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
        :class="pestanaActiva === 'personal'
          ? 'border-[#000B58] text-[#000B58]'
          : 'border-transparent text-gray-500 hover:text-gray-800'"
      >
        Personal administrativo ({{ metaPersonal.total }})
      </button>
    </div>

    <!-- PANEL 1: USUARIOS -->
    <div
      v-if="pestanaActiva === 'usuarios'"
      id="panel-gestion-usuarios"
      role="tabpanel"
      aria-labelledby="tab-gestion-usuarios"
      class="space-y-4"
    >
      <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
        <div class="md:col-span-6">
          <label for="gestion-usuarios-search" class="block text-xs text-gray-500 mb-1">
            Buscar usuario
          </label>
          <input
            id="gestion-usuarios-search"
            v-model="filtrosUsuarios.search"
            type="search"
            maxlength="100"
            placeholder="Nombre o correo @ugb.edu.sv..."
            class="w-full rounded-full border border-[#005596]/50 px-4 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
          />
        </div>
        <div class="md:col-span-3">
          <label for="gestion-usuarios-rol" class="block text-xs text-gray-500 mb-1">
            Rol
          </label>
          <select
            id="gestion-usuarios-rol"
            v-model="filtrosUsuarios.rol"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
          >
            <option value="todos">Todos los roles</option>
            <option value="estudiante">Pasante</option>
            <option value="supervisor">Supervisor</option>
            <option value="vice_decano">Vicedecano</option>
          </select>
        </div>
        <div class="md:col-span-3">
          <label for="gestion-usuarios-estado" class="block text-xs text-gray-500 mb-1">
            Estado
          </label>
          <select
            id="gestion-usuarios-estado"
            v-model="filtrosUsuarios.estado"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
          >
            <option value="todos">Todos</option>
            <option value="activo">Activos</option>
            <option value="inactivo">Inactivos</option>
          </select>
        </div>
      </div>

      <div v-if="cargandoUsuarios" class="py-8 text-center text-sm text-gray-500">
        Cargando usuarios...
      </div>

      <div v-else-if="usuarios.length === 0" class="py-8 text-center text-sm text-gray-500 border border-dashed border-gray-300 rounded-xl">
        No se encontraron usuarios con los filtros seleccionados.
      </div>

      <template v-else>
        <!-- Tabla escritorio (>= 1024px) -->
        <div class="hidden lg:block overflow-x-auto border border-gray-200 rounded-xl">
          <table class="w-full text-sm text-left">
            <thead class="bg-gray-50 text-xs text-gray-600 uppercase border-b border-gray-200">
              <tr>
                <th class="px-4 py-3 font-semibold">Nombre</th>
                <th class="px-4 py-3 font-semibold">Correo</th>
                <th class="px-4 py-3 font-semibold">Rol</th>
                <th class="px-4 py-3 font-semibold">Padrón</th>
                <th class="px-4 py-3 font-semibold">Estado</th>
                <th class="px-4 py-3 font-semibold text-right">Acción</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
              <tr v-for="u in usuarios" :key="u.id" class="hover:bg-gray-50/70">
                <td class="px-4 py-3 font-medium text-gray-900">{{ u.nombre }}</td>
                <td class="px-4 py-3 text-gray-600">{{ u.correo }}</td>
                <td class="px-4 py-3 text-gray-700">{{ obtenerEtiquetaRolUsuario(u.rol) }}</td>
                <td class="px-4 py-3">
                  <span
                    class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-medium"
                    :class="u.en_padron ? 'bg-blue-50 text-[#000B58]' : 'bg-amber-50 text-amber-800'"
                  >
                    {{ u.en_padron ? 'En padrón' : 'Fuera de padrón' }}
                  </span>
                </td>
                <td class="px-4 py-3">
                  <span
                    class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold"
                    :class="u.estado === 'activo' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                  >
                    {{ u.estado === 'activo' ? 'Activo' : 'Inactivo' }}
                  </span>
                </td>
                <td class="px-4 py-3 text-right">
                  <span v-if="esCuentaPropia(u.id)" class="text-xs text-gray-400 italic">Tu cuenta</span>
                  <button
                    v-else
                    type="button"
                    @click="abrirModalEstado(u)"
                    class="px-3 py-1.5 rounded-lg text-xs font-semibold border transition cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
                    :class="u.estado === 'activo'
                      ? 'border-rose-300 text-rose-700 hover:bg-rose-50'
                      : 'border-emerald-300 text-emerald-700 hover:bg-emerald-50'"
                  >
                    {{ u.estado === 'activo' ? 'Desactivar' : 'Activar' }}
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Tarjetas móvil (< 1024px) -->
        <div class="lg:hidden space-y-3">
          <article
            v-for="u in usuarios"
            :key="u.id"
            class="border border-gray-200 rounded-xl p-4 space-y-2 bg-white"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <h3 class="text-sm font-semibold text-gray-900 truncate">{{ u.nombre }}</h3>
                <p class="text-xs text-gray-600 break-all">{{ u.correo }}</p>
              </div>
              <span
                class="inline-flex px-2.5 py-0.5 rounded-full text-[11px] font-semibold shrink-0"
                :class="u.estado === 'activo' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
              >
                {{ u.estado === 'activo' ? 'Activo' : 'Inactivo' }}
              </span>
            </div>
            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-gray-100 text-xs">
              <div class="flex items-center gap-2">
                <span class="font-medium text-gray-700">{{ obtenerEtiquetaRolUsuario(u.rol) }}</span>
                <span class="text-gray-400">·</span>
                <span :class="u.en_padron ? 'text-[#000B58]' : 'text-amber-700'">
                  {{ u.en_padron ? 'En padrón' : 'Fuera de padrón' }}
                </span>
              </div>
              <span v-if="esCuentaPropia(u.id)" class="text-gray-400 italic">Tu cuenta</span>
              <button
                v-else
                type="button"
                @click="abrirModalEstado(u)"
                class="px-3 py-1 rounded-lg font-semibold border cursor-pointer"
                :class="u.estado === 'activo'
                  ? 'border-rose-300 text-rose-700 hover:bg-rose-50'
                  : 'border-emerald-300 text-emerald-700 hover:bg-emerald-50'"
              >
                {{ u.estado === 'activo' ? 'Desactivar' : 'Activar' }}
              </button>
            </div>
          </article>
        </div>

        <!-- Paginación usuarios -->
        <div class="flex items-center justify-between text-xs text-gray-600 pt-2">
          <span>Página {{ metaUsuarios.current_page }} de {{ metaUsuarios.last_page }} ({{ metaUsuarios.total }} usuarios)</span>
          <div class="flex gap-2">
            <button
              type="button"
              :disabled="metaUsuarios.current_page <= 1"
              @click="filtrosUsuarios.page = metaUsuarios.current_page - 1; cargarUsuarios()"
              class="px-3 py-1.5 rounded-lg border border-gray-300 disabled:opacity-40 cursor-pointer disabled:cursor-not-allowed"
            >
              Anterior
            </button>
            <button
              type="button"
              :disabled="metaUsuarios.current_page >= metaUsuarios.last_page"
              @click="filtrosUsuarios.page = metaUsuarios.current_page + 1; cargarUsuarios()"
              class="px-3 py-1.5 rounded-lg border border-gray-300 disabled:opacity-40 cursor-pointer disabled:cursor-not-allowed"
            >
              Siguiente
            </button>
          </div>
        </div>
      </template>
    </div>

    <!-- PANEL 2: PERSONAL ADMINISTRATIVO -->
    <div
      v-else
      id="panel-gestion-personal"
      role="tabpanel"
      aria-labelledby="tab-gestion-personal"
      class="space-y-4"
    >
      <div class="flex flex-col md:flex-row md:items-end justify-between gap-3">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 flex-1">
          <div>
            <label for="gestion-personal-search" class="block text-xs text-gray-500 mb-1">
              Buscar personal
            </label>
            <input
              id="gestion-personal-search"
              v-model="filtrosPersonal.search"
              type="search"
              maxlength="100"
              placeholder="Nombre, correo o facultad..."
              class="w-full rounded-full border border-[#005596]/50 px-4 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
            />
          </div>
          <div>
            <label for="gestion-personal-rol" class="block text-xs text-gray-500 mb-1">
              Rol
            </label>
            <select
              id="gestion-personal-rol"
              v-model="filtrosPersonal.rol"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
            >
              <option value="todos">Todos</option>
              <option value="supervisor">Supervisor</option>
              <option value="vice_decano">Vicedecano</option>
            </select>
          </div>
          <div>
            <label for="gestion-personal-estado" class="block text-xs text-gray-500 mb-1">
              Estado
            </label>
            <select
              id="gestion-personal-estado"
              v-model="filtrosPersonal.estado"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/30"
            >
              <option value="todos">Todos</option>
              <option value="activo">Activo</option>
              <option value="inactivo">Inactivo</option>
            </select>
          </div>
        </div>

        <button
          type="button"
          @click="abrirModalNuevoPersonal"
          class="px-4 py-2.5 rounded-lg bg-[#000B58] hover:bg-[#001489] text-white text-xs sm:text-sm font-semibold transition cursor-pointer shrink-0 focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
        >
          + Agregar personal
        </button>
      </div>

      <div v-if="cargandoPersonal" class="py-8 text-center text-sm text-gray-500">
        Cargando personal administrativo...
      </div>

      <div v-else-if="personal.length === 0" class="py-8 text-center text-sm text-gray-500 border border-dashed border-gray-300 rounded-xl">
        No se encontraron registros en personal administrativo.
      </div>

      <template v-else>
        <!-- Tabla escritorio -->
        <div class="hidden lg:block overflow-x-auto border border-gray-200 rounded-xl">
          <table class="w-full text-sm text-left">
            <thead class="bg-gray-50 text-xs text-gray-600 uppercase border-b border-gray-200">
              <tr>
                <th class="px-4 py-3 font-semibold">Nombre</th>
                <th class="px-4 py-3 font-semibold">Correo</th>
                <th class="px-4 py-3 font-semibold">Rol</th>
                <th class="px-4 py-3 font-semibold">Facultad</th>
                <th class="px-4 py-3 font-semibold">Cuenta</th>
                <th class="px-4 py-3 font-semibold">Estado</th>
                <th class="px-4 py-3 font-semibold text-right">Acción</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
              <tr v-for="p in personal" :key="p.id" class="hover:bg-gray-50/70">
                <td class="px-4 py-3 font-medium text-gray-900">{{ p.nombre_completo }}</td>
                <td class="px-4 py-3 text-gray-600">{{ p.correo }}</td>
                <td class="px-4 py-3 text-gray-700">{{ obtenerEtiquetaRolUsuario(p.rol) }}</td>
                <td class="px-4 py-3 text-gray-600">{{ p.facultad || 'Sin dato' }}</td>
                <td class="px-4 py-3 text-xs">
                  <span :class="p.tiene_cuenta ? 'text-[#000B58] font-medium' : 'text-gray-500'">
                    {{ p.tiene_cuenta ? 'Registrado' : 'Pendiente de registro' }}
                  </span>
                </td>
                <td class="px-4 py-3">
                  <span
                    class="inline-flex px-2.5 py-0.5 rounded-full text-xs font-semibold"
                    :class="p.estado === 'activo' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
                  >
                    {{ p.estado === 'activo' ? 'Activo' : 'Inactivo' }}
                  </span>
                </td>
                <td class="px-4 py-3 text-right">
                  <button
                    type="button"
                    @click="abrirModalEditarPersonal(p)"
                    class="px-3 py-1.5 rounded-lg text-xs font-semibold border border-[#000B58] text-[#000B58] hover:bg-[#000B58]/5 cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
                  >
                    Editar
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <!-- Tarjetas móvil -->
        <div class="lg:hidden space-y-3">
          <article
            v-for="p in personal"
            :key="p.id"
            class="border border-gray-200 rounded-xl p-4 space-y-2 bg-white"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <h3 class="text-sm font-semibold text-gray-900 truncate">{{ p.nombre_completo }}</h3>
                <p class="text-xs text-gray-600 break-all">{{ p.correo }}</p>
              </div>
              <span
                class="inline-flex px-2.5 py-0.5 rounded-full text-[11px] font-semibold shrink-0"
                :class="p.estado === 'activo' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'"
              >
                {{ p.estado === 'activo' ? 'Activo' : 'Inactivo' }}
              </span>
            </div>
            <p class="text-xs text-gray-600">
              {{ obtenerEtiquetaRolUsuario(p.rol) }} · {{ p.facultad || 'Sin dato' }}
            </p>
            <div class="flex items-center justify-between pt-2 border-t border-gray-100 text-xs">
              <span :class="p.tiene_cuenta ? 'text-[#000B58] font-medium' : 'text-gray-500'">
                {{ p.tiene_cuenta ? 'Cuenta registrada' : 'Sin cuenta' }}
              </span>
              <button
                type="button"
                @click="abrirModalEditarPersonal(p)"
                class="px-3 py-1 rounded-lg font-semibold border border-[#000B58] text-[#000B58] cursor-pointer"
              >
                Editar
              </button>
            </div>
          </article>
        </div>

        <!-- Paginación personal -->
        <div class="flex items-center justify-between text-xs text-gray-600 pt-2">
          <span>Página {{ metaPersonal.current_page }} de {{ metaPersonal.last_page }} ({{ metaPersonal.total }} registros)</span>
          <div class="flex gap-2">
            <button
              type="button"
              :disabled="metaPersonal.current_page <= 1"
              @click="filtrosPersonal.page = metaPersonal.current_page - 1; cargarPersonal()"
              class="px-3 py-1.5 rounded-lg border border-gray-300 disabled:opacity-40 cursor-pointer disabled:cursor-not-allowed"
            >
              Anterior
            </button>
            <button
              type="button"
              :disabled="metaPersonal.current_page >= metaPersonal.last_page"
              @click="filtrosPersonal.page = metaPersonal.current_page + 1; cargarPersonal()"
              class="px-3 py-1.5 rounded-lg border border-gray-300 disabled:opacity-40 cursor-pointer disabled:cursor-not-allowed"
            >
              Siguiente
            </button>
          </div>
        </div>
      </template>
    </div>

    <!-- MODAL CONFIRMACIÓN CAMBIO DE ESTADO -->
    <div
      v-if="modalEstadoAbierto"
      role="dialog"
      aria-modal="true"
      aria-labelledby="modal-estado-titulo"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
    >
      <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl space-y-4">
        <h3 id="modal-estado-titulo" class="text-lg font-bold text-gray-900">
          {{ estadoDestino === 'inactivo' ? 'Desactivar cuenta' : 'Activar cuenta' }}
        </h3>
        <p class="text-sm text-gray-600">
          ¿Confirmas {{ estadoDestino === 'inactivo' ? 'desactivar' : 'activar' }} la cuenta de
          <strong>{{ usuarioEstadoObjetivo?.nombre }}</strong> ({{ usuarioEstadoObjetivo?.correo }})?
        </p>

        <div>
          <label for="gestion-motivo-estado" class="block text-xs font-medium text-gray-700 mb-1">
            Motivo {{ estadoDestino === 'inactivo' ? '(obligatorio)' : '(opcional)' }}
          </label>
          <textarea
            id="gestion-motivo-estado"
            v-model="motivoEstado"
            rows="3"
            maxlength="255"
            :aria-describedby="erroresEstado.motivo ? 'error-motivo-estado' : undefined"
            placeholder="Describe brevemente el motivo del cambio..."
            class="w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
          />
          <p v-if="erroresEstado.motivo" id="error-motivo-estado" class="text-xs text-rose-600 mt-1">
            {{ erroresEstado.motivo }}
          </p>
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <button
            type="button"
            :disabled="guardandoEstado"
            @click="cerrarModalEstado"
            class="px-4 py-2 rounded-lg border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-50 cursor-pointer"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="guardandoEstado"
            @click="confirmarCambioEstado"
            class="px-4 py-2 rounded-lg text-white text-xs font-semibold cursor-pointer disabled:opacity-60"
            :class="estadoDestino === 'inactivo' ? 'bg-rose-600 hover:bg-rose-700' : 'bg-[#000B58] hover:bg-[#001489]'"
          >
            {{ guardandoEstado ? 'Guardando...' : 'Confirmar' }}
          </button>
        </div>
      </div>
    </div>

    <!-- MODAL ALTA / EDICIÓN PERSONAL ADMINISTRATIVO -->
    <div
      v-if="modalPersonalAbierto"
      role="dialog"
      aria-modal="true"
      aria-labelledby="modal-personal-titulo"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4 overflow-y-auto"
    >
      <div class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-xl space-y-4 my-auto">
        <div class="flex items-center justify-between">
          <h3 id="modal-personal-titulo" class="text-lg font-bold text-[#000B58]">
            {{ personalEditandoId ? 'Editar personal administrativo' : 'Agregar personal administrativo' }}
          </h3>
          <button
            type="button"
            @click="cerrarModalPersonal"
            aria-label="Cerrar ventana"
            class="text-gray-400 hover:text-gray-700 text-lg font-bold px-2 cursor-pointer"
          >
            ✕
          </button>
        </div>

        <div v-if="errorModalPersonal" class="p-3 bg-rose-50 border border-rose-200 text-rose-700 text-xs rounded-xl">
          {{ errorModalPersonal }}
        </div>

        <form @submit.prevent="guardarPersonal" class="space-y-3" novalidate>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label for="personal-nombres" class="block text-xs font-medium text-gray-700 mb-1">Nombres *</label>
              <input
                id="personal-nombres"
                v-model="formPersonal.nombres"
                type="text"
                maxlength="100"
                :aria-describedby="erroresPersonal.nombres ? 'err-p-nombres' : undefined"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              />
              <p v-if="erroresPersonal.nombres" id="err-p-nombres" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.nombres }}</p>
            </div>
            <div>
              <label for="personal-apellidos" class="block text-xs font-medium text-gray-700 mb-1">Apellidos *</label>
              <input
                id="personal-apellidos"
                v-model="formPersonal.apellidos"
                type="text"
                maxlength="100"
                :aria-describedby="erroresPersonal.apellidos ? 'err-p-apellidos' : undefined"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              />
              <p v-if="erroresPersonal.apellidos" id="err-p-apellidos" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.apellidos }}</p>
            </div>
          </div>

          <div>
            <label for="personal-correo" class="block text-xs font-medium text-gray-700 mb-1">Correo institucional (@ugb.edu.sv) *</label>
            <input
              id="personal-correo"
              v-model="formPersonal.correo"
              type="email"
              maxlength="100"
              placeholder="docente@ugb.edu.sv"
              :aria-describedby="erroresPersonal.correo ? 'err-p-correo' : undefined"
              class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
            />
            <p v-if="erroresPersonal.correo" id="err-p-correo" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.correo }}</p>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label for="personal-rol" class="block text-xs font-medium text-gray-700 mb-1">Rol *</label>
              <select
                id="personal-rol"
                v-model="formPersonal.rol"
                :aria-describedby="erroresPersonal.rol ? 'err-p-rol' : undefined"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              >
                <option value="supervisor">Supervisor</option>
                <option value="vice_decano">Vicedecano</option>
              </select>
              <p v-if="erroresPersonal.rol" id="err-p-rol" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.rol }}</p>
            </div>
            <div>
              <label for="personal-estado" class="block text-xs font-medium text-gray-700 mb-1">Estado *</label>
              <select
                id="personal-estado"
                v-model="formPersonal.estado"
                :aria-describedby="erroresPersonal.estado ? 'err-p-estado' : undefined"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              >
                <option value="activo">Activo</option>
                <option value="inactivo">Inactivo</option>
              </select>
              <p v-if="erroresPersonal.estado" id="err-p-estado" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.estado }}</p>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
              <label for="personal-titulo" class="block text-xs font-medium text-gray-700 mb-1">Título (opcional)</label>
              <input
                id="personal-titulo"
                v-model="formPersonal.titulo"
                type="text"
                maxlength="20"
                placeholder="Ej. Ing., MSc."
                :aria-describedby="erroresPersonal.titulo ? 'err-p-titulo' : undefined"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              />
              <p v-if="erroresPersonal.titulo" id="err-p-titulo" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.titulo }}</p>
            </div>
            <div>
              <label for="personal-facultad" class="block text-xs font-medium text-gray-700 mb-1">Facultad (opcional)</label>
              <input
                id="personal-facultad"
                v-model="formPersonal.facultad"
                type="text"
                maxlength="150"
                :aria-describedby="erroresPersonal.facultad ? 'err-p-facultad' : undefined"
                class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-[#000B58]/40"
              />
              <p v-if="erroresPersonal.facultad" id="err-p-facultad" class="text-xs text-rose-600 mt-1">{{ erroresPersonal.facultad }}</p>
            </div>
          </div>

          <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
            <button
              type="button"
              :disabled="guardandoPersonal"
              @click="cerrarModalPersonal"
              class="px-4 py-2 rounded-lg border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-50 cursor-pointer"
            >
              Cancelar
            </button>
            <button
              type="submit"
              :disabled="guardandoPersonal"
              class="px-4 py-2 rounded-lg bg-[#000B58] hover:bg-[#001489] text-white text-xs font-semibold cursor-pointer disabled:opacity-60"
            >
              {{ guardandoPersonal ? 'Guardando...' : 'Guardar' }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </section>
</template>
