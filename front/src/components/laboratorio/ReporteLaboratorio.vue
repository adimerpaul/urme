<template>
  <!-- Reporte de inventario de laboratorio en el formato común (back: App\Services\ReportesLaboratorio). -->
  <div v-if="reporte">
    <div class="text-subtitle1 text-weight-bold text-primary">{{ reporte.titulo }}</div>
    <div class="text-caption text-grey-7 q-mb-sm">{{ reporte.subtitulo }}</div>

    <div v-if="reporte.resumen?.length" class="row q-col-gutter-sm q-mb-md">
      <div v-for="[etiqueta, valor, tipo] in reporte.resumen" :key="etiqueta" class="col-6 col-sm-4 col-md-2">
        <q-card flat bordered class="q-pa-sm full-height">
          <div class="text-caption text-grey-6 text-uppercase">{{ etiqueta }}</div>
          <div class="text-subtitle1 text-weight-bold" :class="negativo(valor, tipo) ? 'text-negative' : ''">{{ formato(valor, tipo) }}</div>
        </q-card>
      </div>
    </div>

    <div v-for="seccion in reporte.secciones" :key="seccion.titulo" class="q-mb-md">
      <div class="text-subtitle2 text-weight-bold text-grey-8 q-mb-xs">{{ seccion.titulo }}</div>
      <q-markup-table dense flat bordered separator="horizontal" class="tabla-reporte">
        <thead>
          <tr class="bg-grey-1 text-grey-7 text-uppercase">
            <th v-for="[campo, etiqueta, tipo] in seccion.columnas" :key="campo" :class="esNumero(tipo) ? 'text-right' : 'text-left'">{{ etiqueta }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="!seccion.filas.length"><td :colspan="seccion.columnas.length" class="text-center text-grey-5 q-pa-md">Sin datos</td></tr>
          <tr v-for="(fila, i) in seccion.filas" :key="i">
            <td v-for="[campo, , tipo] in seccion.columnas" :key="campo"
                :class="[esNumero(tipo) ? 'text-right' : '', negativo(fila[campo], tipo) ? 'text-negative text-weight-bold' : '']">
              {{ formato(fila[campo], tipo) }}
            </td>
          </tr>
          <tr v-if="seccion.totales && Object.keys(seccion.totales).length && seccion.filas.length" class="bg-grey-2 text-weight-bold">
            <td v-for="([campo, , tipo], i) in seccion.columnas" :key="campo" :class="esNumero(tipo) ? 'text-right' : ''">
              {{ i === 0 ? 'TOTAL' : (campo in seccion.totales ? formato(seccion.totales[campo], tipo) : '') }}
            </td>
          </tr>
        </tbody>
      </q-markup-table>
    </div>

    <div v-for="nota in reporte.notas || []" :key="nota" class="text-caption text-grey-7">{{ nota }}</div>
  </div>
</template>

<script setup>
defineProps({ reporte: { type: Object, default: null } })

function esNumero (tipo) { return tipo === 'numero' || tipo === 'moneda' }
function negativo (valor, tipo) { return esNumero(tipo) && Number(valor) < 0 }
function formato (valor, tipo) {
  if (valor === null || valor === undefined || valor === '') return '—'
  if (tipo === 'numero') return Number(valor).toLocaleString('es-BO', { maximumFractionDigits: 4 })
  if (tipo === 'moneda') return Number(valor).toLocaleString('es-BO', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  if (tipo === 'fecha') { const [a, m, d] = String(valor).slice(0, 10).split('-'); return `${d}/${m}/${a}` }
  if (tipo === 'fechahora') { const [f, h] = String(valor).split(' '); const [a, m, d] = f.split('-'); return `${d}/${m}/${a} ${(h || '').slice(0, 5)}` }
  return valor
}
</script>

<style scoped>
.tabla-reporte :deep(th), .tabla-reporte :deep(td) { font-size: 11px; padding: 3px 8px; }
</style>
