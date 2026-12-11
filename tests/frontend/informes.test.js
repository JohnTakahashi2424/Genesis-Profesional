import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
  obtenerScoreMesInforme,
  ordenarReportesPorMesDesc,
  esAnexoImagen,
  validarCamposInformeFinal,
  construirCamposTextoInforme
} from '../../src/utils/informes.js'
import { normalizarUrlFoto } from '../../src/utils/url.js'

describe('informes helpers (InformeFinalDetalle.vue e InformeFinalFormulario.vue)', () => {
  it('calcula score de mes y ordena reportes de mes mayor a menor', () => {
    assert.equal(obtenerScoreMesInforme({ fecha_inicio: '2026-04-01' }), 202604)
    assert.equal(obtenerScoreMesInforme({ mes: 'Febrero', periodo: '01 Feb - 28 Feb 2026' }), 202602)

    const ordenados = ordenarReportesPorMesDesc([
      { id: 1, mes: 'Enero', periodo: '01 Ene - 31 Ene 2026' },
      { id: 2, mes: 'Abril', periodo: '01 Abr - 30 Abr 2026' },
      { id: 3, mes: 'Febrero', periodo: '01 Feb - 28 Feb 2026' }
    ])
    assert.deepEqual(ordenados.map(r => r.mes), ['Abril', 'Febrero', 'Enero'])
  })

  it('identifica imagenes seguras de anexos bloqueando SVG o esquemas inseguros y conservando bmp/avif', () => {
    assert.equal(esAnexoImagen({ url: 'javascript:alert(1)', es_imagen: true }, normalizarUrlFoto), false)
    assert.equal(esAnexoImagen({ url: '', es_imagen: true }, normalizarUrlFoto), false)
    assert.equal(esAnexoImagen({ url: 'data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=', nombre: 'logo.svg', tipo: 'image/svg+xml' }, normalizarUrlFoto), false)
    assert.equal(esAnexoImagen({ url: '/api/storage/informes_finales/anexos/foto.png', nombre: 'foto.png' }, normalizarUrlFoto), true)
    assert.equal(esAnexoImagen({ url: '/api/storage/informes_finales/anexos/captura.bmp', nombre: 'captura.bmp' }, normalizarUrlFoto), true)
    assert.equal(esAnexoImagen({ url: '/api/storage/informes_finales/anexos/captura.avif', nombre: 'captura.avif' }, normalizarUrlFoto), true)
    assert.equal(esAnexoImagen({ url: '/api/storage/informes_finales/anexos/doc.pdf', nombre: 'doc.pdf', tipo: 'pdf' }, normalizarUrlFoto), false)
  })

  it('valida formulario obligatorio y construye campos multipart del informe final', () => {
    const form = {
      nombre_pasante: 'Laura',
      institucion: 'UGB',
      presentacion: 'P',
      generalidades: 'G',
      procedimiento_pasantia: 'PP',
      descripcion_empresa: 'DE',
      descripcion_pasantia: 'DP'
    }
    assert.equal(validarCamposInformeFinal(form, 0), false)
    assert.equal(validarCamposInformeFinal(form, 1), true)

    const fields = construirCamposTextoInforme({
      form,
      userId: 5,
      columnasMeses: ['Ene.'],
      filasPresupuesto: [{ gasto: 'Comida', montos: { 'Ene.': '12' } }],
      reportesDisponibles: [{ id: 10, seleccionado: true }, { id: 11, seleccionado: false }],
      anexos: [{ nombre: 'doc.pdf', tipo: 'pdf', es_imagen: false, url: '' }],
      calcularTotalFila: () => '12'
    })

    assert.equal(fields.reportes_ids, '[10]')
    assert.equal(fields.presupuesto_columnas, '["Ene."]')
    assert.equal(JSON.parse(fields.presupuesto_items)[0].total, '12')
    assert.equal(JSON.parse(fields.anexos_meta)[0].nombre, 'doc.pdf')
  })
})
