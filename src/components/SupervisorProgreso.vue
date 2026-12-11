<script setup>
import { ref, onMounted } from 'vue'
import axios from 'axios'
import { authStorage } from '../utils/storage'
import { logger } from '../utils/logger'

const emit = defineEmits(['error'])

const progresoListado = ref([])
const progresoEstadisticas = ref({
  total_estudiantes: 0,
  promedio_progreso: 0,
  completados: 0,
  en_curso: 0
})
const cargandoProgreso = ref(false)

const obtenerConfigAuth = () => {
  const token = authStorage.getToken()
  return {
    headers: token ? { Authorization: `Bearer ${token}` } : {}
  }
}

const cargarProgreso = async () => {
  cargandoProgreso.value = true
  try {
    const res = await axios.get('/api/supervision/progreso', obtenerConfigAuth())
    progresoListado.value = Array.isArray(res.data?.data) ? res.data.data : []
    if (res.data?.estadisticas) {
      progresoEstadisticas.value = res.data.estadisticas
    }
  } catch (err) {
    logger.warn('Error al cargar progreso académico:', err?.message)
    emit('error', err.response?.data?.mensaje || 'No se pudo cargar el progreso académico.')
  } finally {
    cargandoProgreso.value = false
  }
}

const etiquetaFase = (estado) => {
  if (estado === 'completado') return 'Completado'
  if (estado === 'en_revision') return 'En revisión'
  return 'Pendiente'
}

const claseFasePill = (estado) => {
  if (estado === 'completado') return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  if (estado === 'en_revision') return 'bg-amber-50 text-amber-700 border-amber-200'
  return 'bg-gray-100 text-gray-600 border-gray-200'
}

onMounted(cargarProgreso)
</script>

<template>
  <section class="space-y-6">
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <div class="bg-white rounded-xl p-4 border border-gray-200">
        <div class="text-xs text-gray-500">Estudiantes monitoreados</div>
        <div class="text-2xl font-bold text-[#000B58] mt-1">{{ progresoEstadisticas.total_estudiantes }}</div>
      </div>
      <div class="bg-white rounded-xl p-4 border border-gray-200">
        <div class="text-xs text-gray-500">Promedio de avance</div>
        <div class="text-2xl font-bold text-[#005596] mt-1">{{ progresoEstadisticas.promedio_progreso }}%</div>
      </div>
      <div class="bg-white rounded-xl p-4 border border-gray-200">
        <div class="text-xs text-gray-500">En curso</div>
        <div class="text-2xl font-bold text-[#F28C28] mt-1">{{ progresoEstadisticas.en_curso }}</div>
      </div>
      <div class="bg-white rounded-xl p-4 border border-gray-200">
        <div class="text-xs text-gray-500">Finalizados</div>
        <div class="text-2xl font-bold text-[#00BA34] mt-1">{{ progresoEstadisticas.completados }}</div>
      </div>
    </div>

    <div class="bg-white rounded-[16px] p-6 shadow-xs border border-gray-200/80">
      <h2 class="text-lg font-bold text-[#000B58] mb-4" style="font-family: 'Lora', Georgia, serif;">
        Seguimiento por fases de pasantía
      </h2>

      <div v-if="cargandoProgreso" class="py-10 text-center text-sm text-gray-500">
        Cargando progreso académico...
      </div>

      <div v-else-if="progresoListado.length === 0" class="py-10 text-center text-sm text-gray-500 border border-dashed border-gray-200 rounded-xl">
        No hay estudiantes asignados para mostrar progreso académico.
      </div>

      <div v-else class="space-y-4">
        <div
          v-for="item in progresoListado"
          :key="item.pasante_id"
          class="border border-gray-200 rounded-xl p-4 hover:border-[#005596]/50 transition"
        >
          <div class="flex flex-col md:flex-row md:items-center justify-between gap-2 mb-3">
            <div>
              <div class="font-bold text-gray-900">{{ item.nombre_completo }}</div>
              <div class="text-xs text-gray-500">
                {{ item.codigo_estudiante || 'Sin carnet' }} · {{ item.carrera || item.area }} · Horas aprobadas: {{ item.horas_aprobadas }}
              </div>
            </div>
            <div class="text-sm font-bold text-[#000B58]">
              {{ item.progreso_porcentaje }}% completado
            </div>
          </div>

          <div class="grid grid-cols-2 lg:grid-cols-4 gap-2 text-xs">
            <div class="p-2.5 rounded-lg border" :class="claseFasePill(item.fases?.fase_1)">
              <div class="font-semibold">1. Currículum</div>
              <div class="mt-0.5">{{ etiquetaFase(item.fases?.fase_1) }}</div>
            </div>
            <div class="p-2.5 rounded-lg border" :class="claseFasePill(item.fases?.fase_2)">
              <div class="font-semibold">2. Aceptado</div>
              <div class="mt-0.5">{{ etiquetaFase(item.fases?.fase_2) }}</div>
            </div>
            <div class="p-2.5 rounded-lg border" :class="claseFasePill(item.fases?.fase_3)">
              <div class="font-semibold">3. Prácticas ({{ item.reportes_aprobados }}/{{ item.total_reportes }} rep.)</div>
              <div class="mt-0.5">{{ etiquetaFase(item.fases?.fase_3) }}</div>
            </div>
            <div class="p-2.5 rounded-lg border" :class="claseFasePill(item.fases?.fase_4)">
              <div class="font-semibold">4. Informe Final</div>
              <div class="mt-0.5">{{ etiquetaFase(item.fases?.fase_4) }}</div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </section>
</template>
