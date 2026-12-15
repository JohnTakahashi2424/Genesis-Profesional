<script setup>
// Estado de carga mientras llega el código de un panel o modal cargado con
// defineAsyncComponent. Reutiliza el spinner que ya usan los módulos
// (HistorialModulo, NotificacionesModulo, PortafolioModulo).
defineProps({
  // 'panel': pantalla completa con el fondo de los paneles.
  // 'modal': capa con el mismo fondo que los modales de acceso.
  variante: {
    type: String,
    default: 'panel'
  }
})
</script>

<template>
  <div
    v-if="variante === 'modal'"
    class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-cover bg-center"
    style="background-image: url('/images/Fondo_login.png');"
    role="status"
    aria-live="polite"
  >
    <svg class="animate-spin h-8 w-8 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
      <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
      <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
    </svg>
    <span class="sr-only">Cargando...</span>
  </div>

  <div
    v-else
    class="min-h-screen flex flex-col items-center justify-center bg-[#f4f5f7] text-gray-500"
    role="status"
    aria-live="polite"
  >
    <svg class="animate-spin h-8 w-8 text-[#000B58] mb-3" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
      <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
      <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
    </svg>
    <span class="text-sm font-medium">Cargando...</span>
  </div>
</template>
