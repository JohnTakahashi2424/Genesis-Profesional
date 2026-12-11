const resolverFotoInicial = (usuario, normalizarUrl) => {
  const rawFoto = usuario?.foto || usuario?.foto_url || usuario?.avatar || ''
  return normalizarUrl(rawFoto)
}

const resolverNombreInicial = (usuario) => {
  if (usuario?.nombre_completo) return usuario.nombre_completo
  const combinado = [usuario?.nombres || '', usuario?.apellidos || ''].filter(Boolean).join(' ').trim()
  return combinado || usuario?.nombre || 'Estudiante Pasante'
}

export const construirPerfilInicial = (usuario, normalizarUrl) => {
  const carrera = usuario?.carrera || ''
  return {
    fotoUrl: resolverFotoInicial(usuario, normalizarUrl),
    nombre: resolverNombreInicial(usuario),
    profesion: carrera,
    direccion: usuario?.direccion || '',
    email: usuario?.correo || usuario?.email || '',
    telefono: usuario?.telefono || '',
    educacion: carrera ? 'Estudiante de ' + carrera : '',
    idiomas: '',
    sobreMi: '',
    conocimientos: '',
    valores: '',
    objetivo: '',
    habilidades: '',
    certificados: '',
    logros: '',
    proyectos: ''
  }
}
