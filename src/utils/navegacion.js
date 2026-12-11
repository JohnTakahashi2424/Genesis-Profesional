/**
 * Wrapper centralizado para navegar y actualizar la entrada del historial del navegador.
 */
export const navegarHistorial = (ruta, estado = {}, { reemplazar = false } = {}, historial = window.history) => {
  if (reemplazar) {
    historial.replaceState(estado, '', ruta)
    return
  }
  historial.pushState(estado, '', ruta)
}
