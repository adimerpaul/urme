<template>
  <q-page class="q-pa-md compras-compactas">

    <div v-if="proxy.$store.isLogged && !habilitado"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="toggle_off" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Módulo no habilitado</div>
      <div class="text-body2 text-grey-6">El inventario de laboratorio todavía no está activo</div>
    </div>

    <div v-else-if="proxy.$store.isLogged && !canVer"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="lock" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Sin acceso</div>
      <div class="text-body2 text-grey-6">No tiene permiso para ver las salidas de laboratorio</div>
    </div>

    <template v-else-if="proxy.$store.isLogged">
      <div class="row items-center q-mb-md">
        <div>
          <div class="text-h5 text-weight-bold">Bajas y salidas por uso</div>
          <div class="text-body2 text-grey-6">Salidas manuales de reactivos e insumos de laboratorio, por lote</div>
        </div>
        <q-space />
        <q-btn v-if="canRegistrar" rounded unelevated color="primary" icon="output" label="Nueva salida" no-caps to="/laboratorio-salidas/crear" />
      </div>

      <div class="row q-col-gutter-md q-mb-md">
        <div class="col-6 col-sm-3">
          <q-card flat class="bg-negative text-white q-pa-md rounded-borders full-height">
            <div class="text-caption text-uppercase text-weight-bold">Costo de bajas</div>
            <div class="text-h5 text-weight-bold">{{ money(resumen.costo_bajas) }} <span class="text-caption">Bs</span></div>
          </q-card>
        </div>
        <div class="col-6 col-sm-3">
          <q-card flat class="bg-primary text-white q-pa-md rounded-borders full-height">
            <div class="text-caption text-uppercase text-weight-bold">Costo de salidas por uso</div>
            <div class="text-h5 text-weight-bold">{{ money(resumen.costo_uso) }} <span class="text-caption">Bs</span></div>
          </q-card>
        </div>
        <div class="col-6 col-sm-3">
          <q-card flat bordered class="q-pa-md rounded-borders full-height">
            <div class="text-caption text-grey-6 text-uppercase text-weight-bold">Registros</div>
            <div class="text-h5 text-weight-bold">{{ resumen.cantidad }}</div>
          </q-card>
        </div>
        <div class="col-6 col-sm-3">
          <q-card flat bordered class="q-pa-md rounded-borders full-height">
            <div class="text-caption text-grey-6 text-uppercase text-weight-bold">Anuladas</div>
            <div class="text-h5 text-weight-bold text-negative">{{ resumen.anuladas }}</div>
          </q-card>
        </div>
      </div>

      <div class="row items-center q-col-gutter-xs q-mb-xs">
        <div class="col-auto"><q-input v-model="filtro.fecha_inicio" label="Fecha inicio" dense outlined type="date" style="width:145px" @update:model-value="onFiltro" /></div>
        <div class="col-auto"><q-input v-model="filtro.fecha_fin" label="Fecha fin" dense outlined type="date" style="width:145px" @update:model-value="onFiltro" /></div>
        <div class="col-auto">
          <q-select v-model="filtro.tipo" label="Tipo" dense outlined clearable emit-value map-options :options="tipos" style="width:150px"
                    @update:model-value="filtro.motivo = null; onFiltro()" />
        </div>
        <div class="col-auto">
          <q-select v-model="filtro.motivo" label="Motivo" dense outlined clearable :options="motivosFiltro" style="width:170px" @update:model-value="onFiltro" />
        </div>
        <div class="col-auto">
          <q-select v-model="filtro.reactivo_id" label="Reactivo / insumo" dense outlined clearable use-input input-debounce="0"
                    :options="opcionesReactivo" option-value="id" option-label="nombre" emit-value map-options style="width:210px"
                    @filter="filtrarReactivos" @update:model-value="onFiltro" />
        </div>
        <div class="col-auto">
          <q-select v-model="filtro.estado" label="Estado" dense outlined clearable :options="['ACTIVO', 'ANULADO']" style="width:115px" @update:model-value="onFiltro" />
        </div>
        <q-space />
        <q-btn outline rounded no-caps color="grey-7" icon="table_view" label="Excel" :loading="exportando" @click="exportarExcel" />
      </div>

      <q-markup-table dense flat bordered separator="horizontal" class="full-width rounded-borders tabla-compacta">
        <thead>
          <tr class="bg-grey-1 text-grey-7 text-uppercase">
            <th style="width:64px"></th>
            <th class="text-left">N.º</th>
            <th class="text-left">Fecha</th>
            <th class="text-left">Tipo</th>
            <th class="text-left">Motivo</th>
            <th class="text-left">Reactivos / insumos</th>
            <th class="text-left">Usuario</th>
            <th class="text-center">Estado</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="cargando"><td colspan="8" class="text-center q-pa-md"><q-spinner color="primary" size="24px" /></td></tr>
          <tr v-else-if="!salidas.length"><td colspan="8" class="text-center text-grey-5 q-pa-md">Sin datos</td></tr>
          <tr v-else v-for="row in salidas" :key="row.id">
            <td class="q-pa-xs">
              <q-btn-dropdown label="Opciones" no-caps size="10px" dense rounded unelevated color="primary">
                <q-list dense>
                  <q-item clickable v-close-popup @click="verDetalle(row)">
                    <q-item-section avatar><q-icon name="visibility" color="primary" /></q-item-section>
                    <q-item-section><q-item-label>Ver detalle</q-item-label></q-item-section>
                  </q-item>
                  <q-item clickable v-close-popup @click="imprimir(row)">
                    <q-item-section avatar><q-icon name="print" color="primary" /></q-item-section>
                    <q-item-section><q-item-label>Imprimir</q-item-label></q-item-section>
                  </q-item>
                  <q-item v-if="canAnular" :disable="row.estado === 'ANULADO'" clickable v-close-popup @click="anular(row)">
                    <q-item-section avatar><q-icon name="block" color="negative" /></q-item-section>
                    <q-item-section><q-item-label class="text-negative">Anular</q-item-label></q-item-section>
                  </q-item>
                </q-list>
              </q-btn-dropdown>
            </td>
            <td>{{ row.id }}</td>
            <td>{{ formatFecha(row.fecha_hora) }}</td>
            <td>
              <q-badge rounded :color="row.tipo === 'BAJA' ? 'red-1' : 'blue-1'" :text-color="row.tipo === 'BAJA' ? 'negative' : 'primary'"
                       class="text-weight-bold">{{ etiquetaTipo(row.tipo) }}</q-badge>
            </td>
            <td>{{ row.motivo }}</td>
            <td>
              <div v-for="d in row.detalles" :key="d.id">{{ d.reactivo?.nombre }}: <b>{{ num(d.cantidad) }}</b> {{ d.reactivo?.unidad }}</div>
            </td>
            <td>{{ row.user?.name || '—' }}</td>
            <td class="text-center">
              <q-badge rounded :color="row.estado === 'ANULADO' ? 'red-1' : 'green-1'" :text-color="row.estado === 'ANULADO' ? 'negative' : 'positive'"
                       class="text-weight-bold">{{ row.estado }}</q-badge>
              <q-tooltip v-if="row.estado === 'ANULADO'">{{ row.motivo_anulacion }} — {{ row.anulado_por?.name || '' }} {{ formatFecha(row.anulado_en) }}</q-tooltip>
            </td>
          </tr>
        </tbody>
      </q-markup-table>

      <div class="row items-center justify-between q-mt-xs q-px-xs">
        <div class="text-caption text-grey-6">Total: {{ total }} | Página {{ pagina }} de {{ paginas }}</div>
        <q-pagination v-model="pagina" :max="paginas" :max-pages="6" boundary-links direction-links size="sm" @update:model-value="cargar" />
      </div>
    </template>

    <q-dialog v-model="detalleAbierto">
      <q-card style="width:min(96vw,820px)">
        <q-card-section class="row items-center bg-primary text-white q-py-sm">
          <q-icon name="output" size="20px" class="q-mr-sm" />
          <span class="text-subtitle1 text-weight-bold">{{ etiquetaTipo(detalle?.tipo) }} #{{ detalle?.id }}</span>
          <q-space /><q-btn icon="close" flat round dense color="white" v-close-popup />
        </q-card-section>
        <q-card-section v-if="detalle" class="q-pb-none text-body2">
          <div class="row q-col-gutter-sm">
            <div class="col-6 col-sm-3"><span class="text-grey-6">Fecha</span><br>{{ formatFecha(detalle.fecha_hora) }}</div>
            <div class="col-6 col-sm-3"><span class="text-grey-6">Motivo</span><br>{{ detalle.motivo }}</div>
            <div class="col-6 col-sm-3"><span class="text-grey-6">Registró</span><br>{{ detalle.user?.name || '—' }}</div>
            <div class="col-6 col-sm-3"><span class="text-grey-6">Registrado</span><br>{{ formatFecha(detalle.created_at) }}</div>
            <div v-if="detalle.observacion" class="col-12"><span class="text-grey-6">Observación:</span> {{ detalle.observacion }}</div>
            <div v-if="detalle.estado === 'ANULADO'" class="col-12 text-negative">
              Anulada por {{ detalle.anulado_por?.name || '—' }} el {{ formatFecha(detalle.anulado_en) }}: {{ detalle.motivo_anulacion }}
            </div>
          </div>
        </q-card-section>
        <q-card-section>
          <q-markup-table dense flat bordered separator="horizontal" class="tabla-compacta">
            <thead>
              <tr class="bg-grey-1 text-grey-7 text-uppercase">
                <th class="text-left">Reactivo / insumo</th>
                <th class="text-left">Lote</th>
                <th class="text-left">Vence</th>
                <th class="text-left">Compra</th>
                <th class="text-right">Cantidad</th>
                <th class="text-right">Costo unit.</th>
                <th class="text-right">Costo</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in detalle?.detalles || []" :key="d.id">
                <td>{{ d.reactivo?.nombre }}</td>
                <td>{{ d.lote?.lote || '—' }}</td>
                <td>{{ d.lote?.fecha_vencimiento ? fechaDMY(d.lote.fecha_vencimiento) : '—' }}</td>
                <td>#{{ d.lote?.lab_compra_id }}</td>
                <td class="text-right text-weight-bold">{{ num(d.cantidad) }} {{ d.reactivo?.unidad }}</td>
                <td class="text-right">{{ Number(d.costo_unitario).toFixed(4) }}</td>
                <td class="text-right">{{ money(d.cantidad * d.costo_unitario) }}</td>
              </tr>
            </tbody>
          </q-markup-table>
        </q-card-section>
      </q-card>
    </q-dialog>

    <q-dialog v-model="anulacion.abierto" persistent>
      <q-card style="width:min(94vw,440px)">
        <q-card-section class="row items-center bg-negative text-white q-py-sm">
          <q-icon name="block" class="q-mr-sm" />
          <span class="text-subtitle2 text-weight-bold">Anular salida #{{ anulacion.row?.id }}</span>
          <q-space /><q-btn flat round dense icon="close" v-close-popup />
        </q-card-section>
        <q-form @submit.prevent="confirmarAnulacion">
          <q-card-section>
            <div class="text-body2 q-mb-sm">Las cantidades vuelven al saldo de sus lotes.</div>
            <q-input v-model="anulacion.motivo" v-uppercase label="Motivo *" dense outlined autofocus
                     :rules="[v => !!(v && v.trim()) || 'Indique el motivo']" />
          </q-card-section>
          <q-card-actions align="right" class="q-px-md q-pb-md">
            <q-btn flat no-caps label="Cancelar" v-close-popup />
            <q-btn type="submit" no-caps color="negative" icon="block" label="Anular" :loading="anulacion.guardando" />
          </q-card-actions>
        </q-form>
      </q-card>
    </q-dialog>
  </q-page>
</template>

<script setup>
import { ref, computed, watch, getCurrentInstance } from 'vue'
import { imprimirSalidaLaboratorio } from '../../../addons/labSalidaPrint'
import { formatBoliviaDateTime } from '../../../addons/dateTime'

const { proxy } = getCurrentInstance()

const habilitado = computed(() => proxy.$store.comprasLaboratorio)
const canVer = computed(() => proxy.$store.hasPermission(['Ver Inventario Laboratorio', 'Registrar Salidas Laboratorio', 'Anular Salidas Laboratorio']))
const canRegistrar = computed(() => proxy.$store.hasPermission('Registrar Salidas Laboratorio'))
const canAnular = computed(() => proxy.$store.hasPermission('Anular Salidas Laboratorio'))

function money (v) { return Number(v || 0).toFixed(2) }
function num (v) { return Number(Number(v || 0).toFixed(4)).toString() }
function formatFecha (v) { return formatBoliviaDateTime(v) }
function fechaDMY (v) { const [a, m, d] = String(v).slice(0, 10).split('-'); return `${d}/${m}/${a}` }

const tipos = ref([])
const motivos = ref({})
const reactivos = ref([])
const opcionesReactivo = ref([])
function etiquetaTipo (tipo) { return tipo === 'USO' ? 'SALIDA POR USO' : (tipo || '') }
const motivosFiltro = computed(() => filtro.value.tipo ? (motivos.value[filtro.value.tipo] || []) : Object.values(motivos.value).flat())
function filtrarReactivos (val, update) {
  const texto = (val || '').toUpperCase()
  update(() => { opcionesReactivo.value = reactivos.value.filter(r => !texto || r.nombre.includes(texto)) })
}

const resumen = ref({ costo_bajas: 0, costo_uso: 0, cantidad: 0, anuladas: 0 })
const salidas = ref([])
const cargando = ref(false)
const pagina = ref(1)
const total = ref(0)
const porPagina = 15
const paginas = computed(() => Math.max(1, Math.ceil(total.value / porPagina)))
const filtro = ref({ fecha_inicio: '', fecha_fin: '', tipo: null, motivo: null, reactivo_id: null, estado: null })
const exportando = ref(false)

let temporizador = null
function onFiltro () {
  clearTimeout(temporizador)
  temporizador = setTimeout(() => { pagina.value = 1; cargar() }, 350)
}

async function cargar () {
  cargando.value = true
  try {
    const { data } = await proxy.$axios.get('laboratorio/salidas', { params: { page: pagina.value, per_page: porPagina, ...filtro.value } })
    resumen.value = data.resumen
    salidas.value = data.salidas?.data || []
    total.value = data.salidas?.total || 0
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'Error al cargar las salidas')
  } finally {
    cargando.value = false
  }
}

async function cargarCatalogos () {
  try {
    const { data } = await proxy.$axios.get('laboratorio/salidas/form-data')
    tipos.value = data.tipos || []
    motivos.value = data.motivos || {}
    reactivos.value = data.reactivos || []
    opcionesReactivo.value = reactivos.value
  } catch (e) { /* filtros vacíos */ }
}

const detalleAbierto = ref(false)
const detalle = ref(null)
async function obtener (row) { return (await proxy.$axios.get('laboratorio/salidas/' + row.id)).data }
async function verDetalle (row) {
  try {
    detalle.value = await obtener(row)
    detalleAbierto.value = true
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'Error al cargar el detalle')
  }
}
async function imprimir (row) {
  try {
    imprimirSalidaLaboratorio(await obtener(row))
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'Error al imprimir')
  }
}

async function exportarExcel () {
  exportando.value = true
  try {
    const res = await proxy.$axios.get('laboratorio/salidas/export-excel', { params: filtro.value, responseType: 'blob' })
    const url = window.URL.createObjectURL(new Blob([res.data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }))
    const a = document.createElement('a')
    a.href = url
    a.download = 'salidas_laboratorio_' + new Date().toISOString().slice(0, 10) + '.xlsx'
    a.click()
    window.URL.revokeObjectURL(url)
  } catch (e) {
    proxy.$alert.error('Error al generar el Excel')
  } finally {
    exportando.value = false
  }
}

const anulacion = ref({ abierto: false, row: null, motivo: '', guardando: false })
function anular (row) { anulacion.value = { abierto: true, row, motivo: '', guardando: false } }
async function confirmarAnulacion () {
  anulacion.value.guardando = true
  try {
    await proxy.$axios.delete('laboratorio/salidas/' + anulacion.value.row.id, { data: { motivo: anulacion.value.motivo } })
    anulacion.value.abierto = false
    proxy.$alert.success('Salida anulada')
    cargar()
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudo anular la salida')
  } finally {
    anulacion.value.guardando = false
  }
}

function init () {
  if (!habilitado.value || !canVer.value) return
  cargar()
  cargarCatalogos()
}
watch(() => [proxy.$store.isLogged, habilitado.value], ([logueado]) => { if (logueado) init() }, { immediate: true })
</script>

<style scoped>
.compras-compactas :deep(.q-field--dense:not(.q-textarea) .q-field__control),
.compras-compactas :deep(.q-field--dense:not(.q-textarea) .q-field__marginal) { height: 30px; min-height: 30px; }
.compras-compactas :deep(.q-field--dense .q-field__native),
.compras-compactas :deep(.q-field--dense .q-field__input),
.compras-compactas :deep(.q-field--dense .q-field__label) { font-size: 11px; }
.compras-compactas :deep(.q-field--dense .q-field__append),
.compras-compactas :deep(.q-field--dense .q-field__prepend) { height: 30px; }
.compras-compactas :deep(.q-field__bottom) { min-height: 14px; padding-top: 2px; font-size: 10px; }
.tabla-compacta :deep(th), .tabla-compacta :deep(td) { font-size: 11px; padding: 3px 8px; }
</style>
