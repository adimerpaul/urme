import { Printd } from 'printd'

export async function imprimirSolicitudLaboratorio (axios, id) {
  let data
  try {
    ({ data } = await axios.get(`solicitudes-laboratorio/${id}/impresion`, { responseType: 'text' }))
  } catch (error) {
    // Con responseType 'text' el error llega como texto: se convierte a JSON para leer su message
    // (p. ej. 422 «No hay pruebas visibles para imprimir»).
    if (typeof error.response?.data === 'string') {
      try { error.response.data = JSON.parse(error.response.data) } catch { /* no era JSON */ }
    }
    throw error
  }
  const informe = new DOMParser().parseFromString(data, 'text/html')
  const estilos = Array.from(informe.querySelectorAll('style'), style => style.textContent)
  const elemento = document.createElement('div')
  elemento.innerHTML = informe.body.innerHTML

  return new Promise((resolve, reject) => {
    const printer = new Printd()
    printer.onAfterPrint(() => printer.getIFrame().remove())
    printer.print(elemento, estilos, [], ({ iframe, launchPrint }) => {
      try {
        iframe.contentWindow.focus()
        launchPrint()
        resolve()
      } catch (error) {
        iframe.remove()
        reject(error)
      }
    })
  })
}
