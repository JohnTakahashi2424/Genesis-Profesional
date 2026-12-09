<script setup>
import { ref, watch, onMounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'
import { obtenerClaseBadgeEstado } from '../utils/supervision'

const emit = defineEmits(['feedback', 'actualizado'])

const reportesMensuales = ref([])
const informesFinales = ref([])
const cargandoReportes = ref(false)
const subTabReportes = ref('mensuales')
const busquedaReporte = ref('')
const filtroEstadoReporte = ref('Todos')
const procesandoReporteId = ref(null)
const modalObservacion = ref({
  abierto: false,
  tipo: 'reporte',
  id: null,
  titulo: '',
  observaciones: ''
})

const obtenerConfigAuth = (params = {}) => {
  const token = authStorage.getToken()
  return {
    headers: token ? { Authorization: `Bearer ${token}` } : {},
    params
  }
}

const cargarReportes = async () => {
  cargandoReportes.value = true
  try {
    const res = await axios.get('/api/supervision/reportes', obtenerConfigAuth({
      search: busquedaReporte.value || undefined,
      estado: filtroEstadoReporte.value !== 'Todos' ? filtroEstadoReporte.value : undefined
    }))
    reportesMensuales.value = Array.isArray(res.data?.reportes) ? res.data.reportes : []
    informesFinales.value = Array.isArray(res.data?.informes_finales) ? res.data.informes_finales : []
  } catch (err) {
    logger.warn('Error al cargar reportes:', err?.message)
    emit('feedback', {
      tipo: 'error',
      texto: err.response?.data?.mensaje || 'No se pudieron cargar los reportes.'
    })
  } finally {
    cargandoReportes.value = false
  }
}

const actualizarEstadoDocumento = async (tipo, id, estado, observaciones = null) => {
  procesandoReporteId.value = `${tipo}-${id}`
  try {
    const endpoint = tipo === 'informe'
      ? `/api/supervision/informes-finales/${id}/estado`
      : `/api/supervision/reportes/${id}/estado`

    const payload = observaciones ? { estado, observaciones } : { estado }
    const res = await axios.patch(endpoint, payload, obtenerConfigAuth())
    emit('feedback', {
      tipo: 'ok',
      texto: res.data?.mensaje || 'Estado actualizado correctamente.'
    })
    modalObservacion.value.abierto = false
    await cargarReportes()
    emit('actualizado')
  } catch (err) {
    emit('feedback', {
      tipo: 'error',
      texto: err.response?.data?.mensaje || 'No se pudo actualizar el estado del documento.'
    })
  } finally {
    procesandoReporteId.value = null
  }
}

const abrirModalObservacion = (tipo, id, titulo) => {
  modalObservacion.value = {
    abierto: true,
    tipo,
    id,
    titulo,
    observaciones: ''
  }
}

watch(filtroEstadoReporte, () => {
  cargarReportes()
})

onMounted(cargarReportes)
</script>

<template>
  <section class="bg-white rounded-[16px] p-6 shadow-xs border border-gray-200/80 space-y-5">
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
      <div>
        <h2 class="text-lg font-bold text-[#000B58]" style="font-family: 'Lora', Georgia, serif;">
          Revisión de reportes e informes finales
        </h2>
        <p class="text-xs text-gray-500 mt-0.5">
          Revisa, aprueba u observa las entregas de tus estudiantes asignados.
        </p>
      </div>
      <div class="flex flex-wrap items-center gap-3">
        <input
          v-model="busquedaReporte"
          @keyup.enter="cargarReportes"
          type="text"
          placeholder="Buscar por estudiante, mes o institución..."
          class="px-3.5 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:border-[#000B58] w-60"
        />
        <select
          v-model="filtroEstadoReporte"
          class="px-3 py-2 text-sm border border-gray-300 rounded-lg bg-white focus:outline-none focus:border-[#000B58]"
        >
          <option value="Todos">Todos los estados</option>
          <option value="Enviado">Enviado</option>
          <option value="En revisión">En revisión</option>
          <option value="Aprobado">Aprobado</option>
          <option value="Observado">Observado</option>
        </select>
        <button
          type="button"
          @click="cargarReportes"
          class="px-4 py-2 text-sm font-semibold rounded-lg bg-[#000B58] text-white cursor-pointer"
        >
          Filtrar
        </button>
      </div>
    </div>

    <div class="flex border-b border-gray-200 gap-4">
      <button
        type="button"
        @click="subTabReportes = 'mensuales'"
        class="pb-2.5 text-sm font-semibold border-b-2 transition cursor-pointer"
        :class="subTabReportes === 'mensuales' ? 'border-[#000B58] text-[#000B58]' : 'border-transparent text-gray-500'"
      >
        Reportes mensuales ({{ reportesMensuales.length }})
      </button>
      <button
        type="button"
        @click="subTabReportes = 'informes'"
        class="pb-2.5 text-sm font-semibold border-b-2 transition cursor-pointer"
        :class="subTabReportes === 'informes' ? 'border-[#000B58] text-[#000B58]' : 'border-transparent text-gray-500'"
      >
        Informes finales ({{ informesFinales.length }})
      </button>
    </div>

    <div v-if="cargandoReportes" class="py-10 text-center text-sm text-gray-500">
      Cargando documentos...
    </div>

    <template v-else-if="subTabReportes === 'mensuales'">
      <div v-if="reportesMensuales.length === 0" class="py-10 text-center text-sm text-gray-500 border border-dashed border-gray-200 rounded-xl">
        No hay reportes mensuales disponibles para revisión.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-sm">
          <thead>
            <tr class="border-b border-gray-200 text-xs uppercase text-gray-500">
              <th class="py-3 px-3">Pasante</th>
              <th class="py-3 px-3">Mes / Periodo</th>
              <th class="py-3 px-3">Área y actividades</th>
              <th class="py-3 px-3">Estado</th>
              <th class="py-3 px-3 text-right">Revisión</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="rep in reportesMensuales" :key="rep.id" class="hover:bg-gray-50/70">
              <td class="py-3 px-3">
                <div class="font-semibold text-gray-900">{{ rep.nombre_pasante }}</div>
                <div class="text-xs text-gray-500">{{ rep.codigo_estudiante || '—' }}</div>
              </td>
              <td class="py-3 px-3">
                <div class="font-medium text-gray-800">{{ rep.mes }}</div>
                <div class="text-xs text-gray-500">{{ rep.periodo || 'Sin fechas' }}</div>
              </td>
              <td class="py-3 px-3">
                <div class="text-gray-800">{{ rep.area_pasantia }}</div>
                <div class="text-xs text-gray-500">{{ rep.actividades_desarrolladas }} actividades</div>
              </td>
              <td class="py-3 px-3">
                <span
                  class="inline-flex px-2.5 py-1 rounded-full text-xs font-semibold border"
                  :class="obtenerClaseBadgeEstado(rep.estado)"
                >
                  {{ rep.estado }}
                </span>
              </td>
              <td class="py-3 px-3 text-right whitespace-nowrap space-x-1.5">
                <button
                  type="button"
                  :disabled="procesandoReporteId === `reporte-${rep.id}`"
                  @click="actualizarEstadoDocumento('reporte', rep.id, 'En revisión')"
                  class="px-2.5 py-1 text-xs rounded border border-amber-300 text-amber-800 hover:bg-amber-50 cursor-pointer disabled:opacity-50"
                >
                  En revisión
                </button>
                <button
                  type="button"
                  :disabled="procesandoReporteId === `reporte-${rep.id}`"
                  @click="actualizarEstadoDocumento('reporte', rep.id, 'Observado')"
                  class="px-2.5 py-1 text-xs rounded border border-rose-300 text-rose-800 hover:bg-rose-50 cursor-pointer disabled:opacity-50"
                >
                  Observar
                </button>
                <button
                  type="button"
                  :disabled="procesandoReporteId === `reporte-${rep.id}`"
                  @click="actualizarEstadoDocumento('reporte', rep.id, 'Aprobado')"
                  class="px-2.5 py-1 text-xs rounded bg-emerald-600 text-white hover:bg-emerald-700 cursor-pointer disabled:opacity-50"
                >
                  Aprobar
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <template v-else>
      <div v-if="informesFinales.length === 0" class="py-10 text-center text-sm text-gray-500 border border-dashed border-gray-200 rounded-xl">
        No hay informes finales registrados todavía.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-sm">
          <thead>
            <tr class="border-b border-gray-200 text-xs uppercase text-gray-500">
              <th class="py-3 px-3">Pasante</th>
              <th class="py-3 px-3">Institución</th>
              <th class="py-3 px-3">Reportes adjuntos</th>
              <th class="py-3 px-3">Estado</th>
              <th class="py-3 px-3 text-right">Revisión</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="inf in informesFinales" :key="inf.id" class="hover:bg-gray-50/70">
              <td class="py-3 px-3">
                <div class="font-semibold text-gray-900">{{ inf.nombre_pasante }}</div>
                <div class="text-xs text-gray-500">{{ inf.codigo_estudiante || '—' }}</div>
              </td>
              <td class="py-3 px-3 text-gray-800">{{ inf.institucion }}</td>
              <td class="py-3 px-3 text-xs text-gray-600">{{ inf.total_reportes_adjuntos }} adjuntos</td>
              <td class="py-3 px-3">
                <span
                  class="inline-flex px-2.5 py-1 rounded-full text-xs font-semibold border"
                  :class="obtenerClaseBadgeEstado(inf.estado)"
                >
                  {{ inf.estado }}
                </span>
              </td>
              <td class="py-3 px-3 text-right whitespace-nowrap space-x-1.5">
                <button
                  type="button"
                  :disabled="procesandoReporteId === `informe-${inf.id}`"
                  @click="abrirModalObservacion('informe', inf.id, inf.nombre_pasante)"
                  class="px-2.5 py-1 text-xs rounded border border-rose-300 text-rose-800 hover:bg-rose-50 cursor-pointer disabled:opacity-50"
                >
                  Observar
                </button>
                <button
                  type="button"
                  :disabled="procesandoReporteId === `informe-${inf.id}`"
                  @click="actualizarEstadoDocumento('informe', inf.id, 'Aprobado')"
                  class="px-2.5 py-1 text-xs rounded bg-emerald-600 text-white hover:bg-emerald-700 cursor-pointer disabled:opacity-50"
                >
                  Aprobar Informe Final
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>

    <!-- MODAL DE OBSERVACIÓN DE INFORME FINAL -->
    <div
      v-if="modalObservacion.abierto"
      class="fixed inset-0 z-50 bg-black/45 flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl space-y-4">
        <h3 class="text-base font-bold text-[#000B58]">
          Registrar observaciones — {{ modalObservacion.titulo }}
        </h3>
        <textarea
          v-model="modalObservacion.observaciones"
          rows="4"
          placeholder="Describe los puntos que el estudiante debe corregir..."
          class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:outline-none focus:border-[#000B58]"
        />
        <div class="flex justify-end gap-2">
          <button
            type="button"
            @click="modalObservacion.abierto = false"
            class="px-4 py-2 text-xs font-semibold rounded-lg border border-gray-300 cursor-pointer"
          >
            Cancelar
          </button>
          <button
            type="button"
            @click="actualizarEstadoDocumento('informe', modalObservacion.id, 'Observado', modalObservacion.observaciones)"
            class="px-4 py-2 text-xs font-semibold rounded-lg bg-rose-600 text-white hover:bg-rose-700 cursor-pointer"
          >
            Enviar observación
          </button>
        </div>
      </div>
    </div>
  </section>
</template>
