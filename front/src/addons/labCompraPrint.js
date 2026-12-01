import { Printd } from 'printd'
import { formatBoliviaDateTimeSeconds } from './dateTime'

// Impresión de una compra de laboratorio (independiente de compraPrint.js de farmacia).
const CLINICA = {
  nombre: 'CLÍNICA URME',
  direccion: 'Calle Cochabamba entre Soria Galvarro y 6 de Octubre',
  celular: '70431083',
}

const CSS = `
  @page { size: letter; margin: 12mm; }
  body { margin: 0; }
  .doc { font-family: Arial, Helvetica, sans-serif; font-size: 10.5px; color: #000; line-height: 1.35; }
  .titulo { display: inline-block; border: 1.5px solid #000; padding: 2px 10px; font-weight: bold; font-size: 12px; }
  table { width: 100%; border-collapse: collapse; }
  td, th { vertical-align: top; }
  .head { margin-top: 8px; }
  .logo { width: 80px; }
  .bold { font-weight: bold; }
  .right { text-align: right; }
  .center { text-align: center; }
  .linea { border: none; border-top: 1.5px dashed #000; margin: 6px 0; }
  .items { margin-top: 8px; }
  .items th { border-bottom: 1.5px solid #000; padding: 3px 4px; text-align: left; font-size: 10px; }
  .items td { padding: 3px 4px; border-bottom: 1px solid #ddd; }
  .total td { font-weight: bold; padding: 4px; }
  .total .monto { border-top: 1.5px solid #000; }
  .anulada { color: #b00020; font-weight: bold; margin-top: 6px; }
  .firmas { margin-top: 40px; }
  .firmas td { width: 50%; text-align: center; padding-top: 4px; }
  .firmas span { display: inline-block; border-top: 1px solid #000; width: 70%; padding-top: 2px; }
`

function esc (v) {
  return String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
}
function money (v) { return Number(v || 0).toFixed(2).replace('.', ',') }
function num (v) { return String(Number(Number(v || 0).toFixed(4))).replace('.', ',') }
function fechaDMY (v) {
  if (!v) return '—'
  const [a, m, d] = String(v).slice(0, 10).split('-')
  return `${d}/${m}/${a}`
}

function buildHtml (compra) {
  const logoUrl = window.location.origin + '/logo.png'
  const titulo = compra.es_apertura ? 'INVENTARIO INICIAL DE LABORATORIO' : 'COMPRA DE LABORATORIO'
  const filas = (compra.detalles || []).map(d => `
      <tr>
        <td>${esc(d.reactivo?.nombre || '—')}<br><span style="color:#555">${esc(d.presentacion)}</span></td>
        <td class="right">${num(d.cantidad_presentaciones)} × ${num(d.contenido_por_presentacion)}</td>
        <td class="right bold">${num(d.cantidad)} ${esc(d.reactivo?.unidad || '')}</td>
        <td>${esc(d.lote || '—')}</td>
        <td>${fechaDMY(d.fecha_vencimiento)}</td>
        <td class="right">${money(d.precio)}</td>
        <td class="right">${money(d.total)}</td>
      </tr>`).join('') || '<tr><td colspan="7" class="center">Sin detalles</td></tr>'

  return `
    <div class="doc">
      <div class="titulo">${titulo}</div>
      <table class="head">
        <tr>
          <td style="width:20%" class="center"><img class="logo" src="${logoUrl}" alt="Logo" onerror="this.style.display='none'"></td>
          <td style="width:80%">
            <span class="bold">${esc(CLINICA.nombre)}</span> · Laboratorio<br>
            <span class="bold">Dirección:</span> ${esc(CLINICA.direccion)} · <span class="bold">Celular:</span> ${esc(CLINICA.celular)}<br>
            <span class="bold">${compra.es_apertura ? 'APERTURA' : 'COMPRA'} N° ${String(compra.id).padStart(6, '0')}</span>
          </td>
        </tr>
      </table>
      <hr class="linea">
      <table>
        <tr>
          <td style="width:55%">
            <span class="bold">Fecha:</span> ${esc(formatBoliviaDateTimeSeconds(compra.fecha_hora))}<br>
            <span class="bold">Proveedor:</span> ${esc(compra.proveedor?.nombre || (compra.es_apertura ? 'CONTEO FÍSICO' : 'SIN PROVEEDOR'))}<br>
            <span class="bold">Registró:</span> ${esc(compra.user?.name || '—')}
          </td>
          <td style="width:45%">
            <span class="bold">Factura N°:</span> ${esc(compra.nro_factura || '—')}<br>
            <span class="bold">Pago:</span> ${esc(compra.es_apertura ? '—' : (compra.tipo_pago || '—'))}<br>
            <span class="bold">Estado:</span> ${esc(compra.estado)}
          </td>
        </tr>
      </table>
      ${compra.estado === 'ANULADO' ? `<div class="anulada">ANULADA: ${esc(compra.motivo_anulacion || '')} (${esc(compra.anulado_por?.name || '')})</div>` : ''}
      <table class="items">
        <thead>
          <tr>
            <th style="width:30%">Reactivo / insumo · presentación</th>
            <th style="width:12%" class="right">Pres. × cont.</th>
            <th style="width:14%" class="right">Cantidad</th>
            <th style="width:12%">Lote</th>
            <th style="width:10%">Vence</th>
            <th style="width:10%" class="right">Precio</th>
            <th style="width:12%" class="right">Subtotal</th>
          </tr>
        </thead>
        <tbody>${filas}</tbody>
      </table>
      <table class="total">
        <tr><td style="width:80%" class="right">TOTAL Bs. :</td><td style="width:20%" class="right monto">${money(compra.total)}</td></tr>
      </table>
      ${compra.comentario ? `<div><span class="bold">Obs.:</span> ${esc(compra.comentario)}</div>` : ''}
      <table class="firmas"><tr><td><span>Entregado por</span></td><td><span>Recibido por (laboratorio)</span></td></tr></table>
    </div>`
}

export function imprimirCompraLaboratorio (compra) {
  const el = document.createElement('div')
  el.innerHTML = buildHtml(compra)
  new Printd().print(el, [CSS], [], ({ launchPrint }) => launchPrint())
}
