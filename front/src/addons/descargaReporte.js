// Descarga un reporte de laboratorio (PDF o Excel) desde /laboratorio/reportes/{reporte}.
export async function descargarReporteLaboratorio (axios, reporte, params, formato) {
  const res = await axios.get(`laboratorio/reportes/${reporte}`, { params: { ...params, formato }, responseType: 'blob' })
  const tipo = formato === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
  const url = window.URL.createObjectURL(new Blob([res.data], { type: tipo }))
  const a = document.createElement('a')
  a.href = url
  a.download = `laboratorio_${reporte}_${params.fecha || `${params.desde}_${params.hasta}`}.${formato === 'pdf' ? 'pdf' : 'xlsx'}`
  a.click()
  setTimeout(() => window.URL.revokeObjectURL(url), 60000)
}
