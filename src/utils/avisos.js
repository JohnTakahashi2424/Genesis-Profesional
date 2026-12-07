// Único punto de aviso para la aplicación; se podrá sustituir por un toast en otro lote.
export const mostrarAviso = (mensaje, notificador = (texto) => window.alert(texto)) => {
  notificador(String(mensaje ?? ''))
}
