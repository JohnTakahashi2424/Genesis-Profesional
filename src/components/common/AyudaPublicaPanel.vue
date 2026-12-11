<script setup>
import { ref, watch, onMounted, nextTick } from 'vue'
import axios from 'axios'
import { calcularIndiceAcordeon } from '../../utils/ayuda'
import { logger } from '../../utils/logger'

const emit = defineEmits(['volver'])

const articulos = ref([])
const cargando = ref(false)
const error = ref('')
const abiertos = ref({})
const botonesRef = ref([])

const cargarAyudaPublica = async () => {
  cargando.value = true
  error.value = ''

  try {
    const res = await axios.get('/api/ayuda/publica')
    const lista = Array.isArray(res.data?.data) ? res.data.data : []
    articulos.value = lista
    abiertos.value = lista.length > 0 ? { [lista[0].id]: true } : {}
  } catch (err) {
    logger.warn('Error al cargar ayuda pública:', err?.message)
    error.value = err.response?.data?.mensaje || 'No se pudo cargar la ayuda en este momento.'
    articulos.value = []
  } finally {
    cargando.value = false
  }
}

const alternar = (id) => {
  abiertos.value = {
    ...abiertos.value,
    [id]: !abiertos.value[id]
  }
}

const asignarRef = (el, idx) => {
  if (el) {
    botonesRef.value[idx] = el
  }
}

const manejarTeclado = async (event, idx) => {
  const teclas = ['ArrowDown', 'ArrowUp', 'Home', 'End']
  if (!teclas.includes(event.key)) {
    return
  }
  event.preventDefault()
  const siguiente = calcularIndiceAcordeon(idx, articulos.value.length, event.key)
  if (siguiente >= 0) {
    await nextTick()
    botonesRef.value[siguiente]?.focus()
  }
}

watch(articulos, () => {
  botonesRef.value = []
})

onMounted(() => {
  cargarAyudaPublica()
})
</script>

<template>
  <div class="text-left space-y-4">
    <div class="text-center">
      <h3
        class="text-[20px] font-bold text-gray-950 font-serif tracking-tight"
        style="font-family: 'Lora', Georgia, serif;"
      >
        ¿Necesitas ayuda?
      </h3>
      <p class="text-xs text-gray-600 mt-1">
        Consulta estas guías rápidas para acceder a tu cuenta.
      </p>
    </div>

    <div v-if="cargando" class="py-6 text-center text-xs text-gray-500">
      Cargando guías de ayuda...
    </div>

    <div
      v-else-if="error"
      class="p-3 bg-rose-50 border border-rose-200 text-rose-700 text-xs rounded-xl flex items-center justify-between gap-2"
    >
      <span>{{ error }}</span>
      <button type="button" @click="cargarAyudaPublica" class="underline font-semibold cursor-pointer">
        Reintentar
      </button>
    </div>

    <div
      v-else-if="articulos.length === 0"
      class="p-4 bg-gray-50 border border-gray-200 rounded-xl text-center text-xs text-gray-600"
    >
      No hay guías disponibles en este momento.
    </div>

    <div v-else class="divide-y divide-gray-200 rounded-xl border border-gray-200 bg-white overflow-hidden">
      <div v-for="(articulo, idx) in articulos" :key="articulo.id">
        <h4>
          <button
            :id="'ayuda-pub-btn-' + articulo.id"
            :ref="(el) => asignarRef(el, idx)"
            type="button"
            :aria-expanded="abiertos[articulo.id] ? 'true' : 'false'"
            :aria-controls="'ayuda-pub-panel-' + articulo.id"
            @click="alternar(articulo.id)"
            @keydown="manejarTeclado($event, idx)"
            class="w-full flex items-center justify-between gap-3 px-4 py-3 text-left text-xs sm:text-sm font-medium text-gray-900 hover:bg-gray-50 transition-colors cursor-pointer focus:outline-none focus:ring-2 focus:ring-inset focus:ring-[#010C67]"
          >
            <span>{{ articulo.titulo }}</span>
            <svg
              aria-hidden="true"
              xmlns="http://www.w3.org/2000/svg"
              viewBox="0 0 20 20"
              fill="currentColor"
              class="w-4 h-4 text-[#010C67] shrink-0 transition-transform duration-200"
              :class="abiertos[articulo.id] ? 'rotate-180' : ''"
            >
              <path
                fill-rule="evenodd"
                d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.168l3.71-3.938a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z"
                clip-rule="evenodd"
              />
            </svg>
          </button>
        </h4>

        <div
          v-show="abiertos[articulo.id]"
          :id="'ayuda-pub-panel-' + articulo.id"
          role="region"
          :aria-labelledby="'ayuda-pub-btn-' + articulo.id"
          class="px-4 pb-3.5 pt-1 bg-gray-50/70 border-t border-gray-100"
        >
          <p class="text-xs text-gray-700 leading-relaxed whitespace-pre-line">
            {{ articulo.contenido }}
          </p>
        </div>
      </div>
    </div>

    <div class="text-center pt-1">
      <button
        type="button"
        @click="emit('volver')"
        class="inline-flex items-center justify-center gap-1.5 px-5 py-2.5 rounded-[14px] border border-[#010C67] text-[#010C67] hover:bg-[#010C67] hover:text-white text-xs font-semibold transition-colors cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#010C67]/40"
      >
        <span aria-hidden="true">←</span>
        <span>Volver al formulario</span>
      </button>
    </div>
  </div>
</template>
