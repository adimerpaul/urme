import { Printd } from 'printd'
import { formatBoliviaDateTimeSeconds } from './dateTime'

// Impresión de una baja o salida por uso de laboratorio.
const CSS = `
  @page { size: letter; margin: 12mm; }
  body { margin: 0; }
  .doc { font-family: Arial, Helvetica, sans-serif; font-size: 10.5px; color: #000; line-height: 1.35; }
  .titulo { display: inline-block; border: 1.5px solid #000; padding: 2px 10px; font-weight: bold; font-size: 12px; }
  table { width: 100%; border-collapse: collapse; }
  td, th { vertical-align: top; }
  .bold { font-weight: bold; }
  .right { text-align: right; }
  .center { text-align: center; }
  .linea { border: none; border-top: 1.5px dashed #000; margin: 6px 0; }
  .items { margin-top: 8px; }
  .items th { border-bottom: 1.5px solid #000; padding: 3px 4px; text-align: left; font-size: 10px; }
  .items td { padding: 3px 4px; border-bottom: 1px solid #ddd; }
  .anulada { color: #b00020; font-weight: bold; margin-top: 6px; }
  .firmas { margin-top: 40px; }
  .firmas td { width: 50%; text-align: center; }
  .firmas span { display: inline-block; border-top: 1px solid #000; width: 70%; padding-top: 2px; }
`

function esc (v) { return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;') }
function money (v) { return Number(v || 0).toFixed(2).replace('.', ',') }
function num (v) { return String(Number(Number(v || 0).toFixed(4))).replace('.', ',') }
function fechaDMY (v) {
  if (!v) return '—'
  const [a, m, d] = String(v).slice(0, 10).split('-')
  return `${d}/${m}/${a}`
}

function buildHtml (salida) {
  const titulo = salida.tipo === 'BAJA' ? 'BAJA DE LABORATORIO' : 'SALIDA POR USO DE LABORATORIO'
  const detalles = salida.detalles || []
  const costo = detalles.reduce((s, d) => s + Number(d.cantidad) * Number(d.costo_unitario), 0)
  const filas = detalles.map(d => `
      <tr>
        <td>${esc(d.reactivo?.nombre || '—')}</td>
        <td>${esc(d.lote?.lote || '—')}</td>
        <td>${fechaDMY(d.lote?.fecha_vencimiento)}</td>
        <td class="right bold">${num(d.cantidad)} ${esc(d.reactivo?.unidad || '')}</td>
        <td class="right">${money(Number(d.cantidad) * Number(d.costo_unitario))}</td>
      </tr>`).join('') || '<tr><td colspan="5" class="center">Sin detalles</td></tr>'

  return `
    <div class="doc">
      <div class="titulo">${titulo} N° ${String(salida.id).padStart(6, '0')}</div>
      <hr class="linea">
      <table>
        <tr>
          <td style="width:55%">
            <span class="bold">Fecha:</span> ${esc(formatBoliviaDateTimeSeconds(salida.fecha_hora))}<br>
            <span class="bold">Motivo:</span> ${esc(salida.motivo)}<br>
            <span class="bold">Registró:</span> ${esc(salida.user?.name || '—')}
          </td>
          <td style="width:45%">
            <span class="bold">Estado:</span> ${esc(salida.estado)}<br>
            ${salida.observacion ? `<span class="bold">Observación:</span> ${esc(salida.observacion)}` : ''}
          </td>
        </tr>
      </table>
      ${salida.estado === 'ANULADO' ? `<div class="anulada">ANULADA: ${esc(salida.motivo_anulacion || '')} (${esc(salida.anulado_por?.name || '')})</div>` : ''}
      <table class="items">
        <thead>
          <tr>
            <th style="width:40%">Reactivo / insumo</th>
            <th style="width:16%">Lote</th>
            <th style="width:14%">Vence</th>
            <th style="width:16%" class="right">Cantidad</th>
            <th style="width:14%" class="right">Costo (Bs)</th>
          </tr>
        </thead>
        <tbody>${filas}</tbody>
      </table>
      <div class="right bold" style="margin-top:6px">COSTO TOTAL Bs. ${money(costo)}</div>
      <table class="firmas"><tr><td><span>Responsable de laboratorio</span></td><td><span>Autorizado por</span></td></tr></table>
    </div>`
}

export function imprimirSalidaLaboratorio (salida) {
  const el = document.createElement('div')
  el.innerHTML = buildHtml(salida)
  new Printd().print(el, [CSS], [], ({ launchPrint }) => launchPrint())
}
