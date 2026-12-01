<template>
  <q-page class="q-pa-md compras-compactas">

    <div v-if="proxy.$store.isLogged && !habilitado"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="toggle_off" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Módulo no habilitado</div>
      <div class="text-body2 text-grey-6">Las compras de laboratorio todavía no están activas</div>
    </div>

    <div v-else-if="proxy.$store.isLogged && !canVer"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="lock" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Sin acceso</div>
      <div class="text-body2 text-grey-6">No tiene permiso para ver las compras de laboratorio</div>
    </div>

    <template v-else-if="proxy.$store.isLogged">
      <div class="row items-center q-mb-md">
        <div>
          <div class="text-h5 text-weight-bold">Compras de laboratorio</div>
          <div class="text-body2 text-grey-6">Reactivos e insumos: compras, lotes e inventario inicial</div>
        </div>
        <q-space />
        <q-btn v-if="canCrear" rounded outline color="primary" icon="inventory" label="Inventario inicial" no-caps
               class="q-mr-sm" to="/laboratorio-compras/apertura">
          <q-tooltip>Compra de apertura: el conteo físico de los reactivos sin lotes</q-tooltip>
        </q-btn>
        <q-btn v-if="canCrear" rounded unelevated color="primary" icon="add_shopping_cart"
               label="Nueva compra" no-caps to="/laboratorio-compras/crear" />
      </div>

      <div class="row q-col-gutter-md q-mb-md">
        <div class="col-12 col-sm-4">
          <q-card flat class="bg-primary text-white q-pa-md rounded-borders full-height">
            <div class="text-caption text-teal-2 text-uppercase text-weight-bold">Compras activas</div>
            <div class="text-h5 text-weight-bold">{{ money(resumen.total_compras) }} <span class="text-caption text-teal-2">Bs</span></div>
          </q-card>
        </div>
        <div class="col-12 col-sm-4">
          <q-card flat bordered class="q-pa-md rounded-borders full-height">
            <div class="text-caption text-grey-6 text-uppercase text-weight-bold">Anuladas</div>
            <div class="text-h5 text-weight-bold text-negative">{{ money(resumen.total_anuladas) }} <span class="text-caption text-grey-6">Bs</span></div>
          </q-card>
        </div>
        <div class="col-12 col-sm-4">
          <q-card flat bordered class="q-pa-md rounded-borders full-height">
            <div class="text-caption text-grey-6 text-uppercase text-weight-bold">Total registros</div>
            <div class="text-h5 text-weight-bold">{{ resumen.cantidad }}</div>
          </q-card>
        </div>
      </div>

      <div class="row items-center q-col-gutter-xs q-mb-xs">
        <div class="col-auto">
          <q-input v-model="filtro.fecha_inicio" label="Fecha inicio" dense outlined type="date" style="width:150px"
                   @update:model-value="onFiltroChange" />
        </div>
        <div class="col-auto">
          <q-input v-model="filtro.fecha_fin" label="Fecha fin" dense outlined type="date" style="width:150px"
                   @update:model-value="onFiltroChange" />
        </div>
        <div class="col-auto">
          <q-select v-model="filtro.proveedor_id" label="Proveedor" dense outlined clearable :options="proveedores"
                    option-value="id" option-label="nombre" emit-value map-options style="width:170px"
                    @update:model-value="onFiltroChange" />
        </div>
        <div class="col-auto">
          <q-select v-model="filtro.estado" label="Estado" dense outlined clearable :options="['ACTIVO', 'ANULADO']"
                    style="width:120px" @update:model-value="onFiltroChange" />
        </div>
        <div class="col-auto">
          <q-select v-model="filtro.es_apertura" label="Tipo" dense outlined clearable emit-value map-options
                    :options="[{ label: 'Compra', value: 'false' }, { label: 'Apertura', value: 'true' }]"
                    style="width:120px" @update:model-value="onFiltroChange" />
        </div>
        <q-space />
        <q-btn outline rounded no-caps color="grey-7" icon="table_view" label="Excel" :loading="exportando" @click="exportarExcel" />
      </div>

      <q-markup-table dense flat bordered separator="horizontal" class="full-width rounded-borders tabla-compacta">
        <thead>
          <tr class="bg-grey-1 text-grey-7 text-uppercase">
            <th style="width:64px"></th>
            <th class="text-left">ID</th>
            <th class="text-left">Fecha</th>
            <th class="text-left">Tipo</th>
            <th class="text-left">Proveedor</th>
            <th class="text-left">Factura</th>
            <th class="text-left">Usuario</th>
            <th class="text-center">Estado</th>
            <th class="text-left">Pago</th>
            <th class="text-right">Total</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="cargando"><td colspan="10" class="text-center q-pa-md"><q-spinner color="primary" size="24px" /></td></tr>
          <tr v-else-if="!compras.length"><td colspan="10" class="text-center text-grey-5 q-pa-md">Sin datos</td></tr>
          <tr v-else v-for="row in compras" :key="row.id">
            <td class="q-pa-xs">
              <q-btn-dropdown label="Opciones" no-caps size="10px" dense rounded unelevated color="primary">
                <q-list dense>
                  <q-item clickable v-close-popup @click="verDetalle(row)">
                    <q-item-section avatar><q-icon name="visibility" color="primary" /></q-item-section>
                    <q-item-section><q-item-label>Ver detalle ({{ row.detalles_count }})</q-item-label></q-item-section>
                  </q-item>
                  <q-item clickable v-close-popup @click="imprimir(row)">
                    <q-item-section avatar><q-icon name="print" color="primary" /></q-item-section>
                    <q-item-section><q-item-label>Imprimir</q-item-label></q-item-section>
                  </q-item>
                  <q-item clickable v-close-popup @click="exportarDetalle(row)">
                    <q-item-section avatar><q-icon name="table_view" color="green-8" /></q-item-section>
                    <q-item-section><q-item-label>Exportar Excel con fórmulas</q-item-label></q-item-section>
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
              <q-badge v-if="row.es_apertura" rounded color="indigo-1" text-color="indigo-8" class="text-weight-bold">APERTURA</q-badge>
              <span v-else>COMPRA</span>
            </td>
            <td>{{ row.proveedor ? row.proveedor.nombre : '—' }}</td>
            <td>{{ row.nro_factura || '—' }}</td>
            <td>{{ row.user ? row.user.name : '—' }}</td>
            <td class="text-center">
              <q-badge rounded :color="row.estado === 'ANULADO' ? 'red-1' : 'green-1'"
                       :text-color="row.estado === 'ANULADO' ? 'negative' : 'positive'" class="text-weight-bold">{{ row.estado }}</q-badge>
              <q-tooltip v-if="row.estado === 'ANULADO'">
                {{ row.motivo_anulacion }} — {{ row.anulado_por?.name || '' }} {{ formatFecha(row.anulado_en) }}
              </q-tooltip>
            </td>
            <td>{{ row.es_apertura ? '—' : row.tipo_pago }}</td>
            <td class="text-right">{{ money(row.total) }}</td>
          </tr>
        </tbody>
      </q-markup-table>

      <div class="row items-center justify-between q-mt-xs q-px-xs">
        <div class="text-caption text-grey-6">Total: {{ total }} | Página {{ pagina }} de {{ paginas }}</div>
        <q-pagination v-model="pagina" :max="paginas" :max-pages="6" boundary-links direction-links size="sm" @update:model-value="cargar" />
      </div>
    </template>

    <!-- Detalle -->
    <q-dialog v-model="detalleAbierto">
      <q-card style="width:min(98vw,1000px);max-width:98vw">
        <q-card-section class="row items-center bg-primary text-white q-py-sm">
          <q-icon name="receipt_long" size="20px" class="q-mr-sm" />
          <span class="text-subtitle1 text-weight-bold">
            {{ detalle?.es_apertura ? 'Compra de apertura' : 'Compra de laboratorio' }} #{{ detalle?.id }}
          </span>
          <q-space />
          <q-btn icon="close" flat round dense color="white" v-close-popup />
        </q-card-section>
        <q-card-section v-if="detalle" class="q-pb-none text-body2">
          <div class="row q-col-gutter-sm">
            <div class="col-6 col-sm-3"><span class="text-grey-6">Fecha</span><br>{{ formatFecha(detalle.fecha_hora) }}</div>
            <div class="col-6 col-sm-3"><span class="text-grey-6">Proveedor</span><br>{{ detalle.proveedor?.nombre || '—' }}</div>
            <div class="col-6 col-sm-2"><span class="text-grey-6">Factura</span><br>{{ detalle.nro_factura || '—' }}</div>
            <div class="col-6 col-sm-2"><span class="text-grey-6">Registró</span><br>{{ detalle.user?.name || '—' }}</div>
            <div class="col-6 col-sm-2"><span class="text-grey-6">Registrado</span><br>{{ formatFecha(detalle.created_at) }}</div>
            <div v-if="detalle.comentario" class="col-12"><span class="text-grey-6">Comentario:</span> {{ detalle.comentario }}</div>
            <div v-if="detalle.estado === 'ANULADO'" class="col-12 text-negative">
              Anulada por {{ detalle.anulado_por?.name || '—' }} el {{ formatFecha(detalle.anulado_en) }}: {{ detalle.motivo_anulacion }}
            </div>
          </div>
        </q-card-section>
        <q-card-section style="max-height:60vh;overflow:auto">
          <q-markup-table dense flat bordered separator="horizontal" class="tabla-compacta">
            <thead>
              <tr class="bg-grey-1 text-grey-7 text-uppercase">
                <th class="text-left">Reactivo / insumo</th>
                <th class="text-left">Presentación</th>
                <th class="text-right">Pres.</th>
                <th class="text-right">Contenido</th>
                <th class="text-right">Cantidad</th>
                <th class="text-right">Precio</th>
                <th class="text-right">Subtotal</th>
                <th class="text-right">Costo unit.</th>
                <th class="text-left">Lote</th>
                <th class="text-left">Vence</th>
                <th class="text-right">Consumido</th>
                <th class="text-right">Salidas</th>
                <th class="text-right">Saldo</th>
              </tr>
            </thead>
            <tbody>
              <template v-for="d in detalle?.detalles || []" :key="d.id">
              <tr>
                <td>{{ d.reactivo?.nombre }} <span class="text-grey-6">({{ d.reactivo?.unidad }})</span></td>
                <td>{{ d.presentacion }}</td>
                <td class="text-right">{{ num(d.cantidad_presentaciones) }}</td>
                <td class="text-right">{{ num(d.contenido_por_presentacion) }}</td>
                <td class="text-right text-weight-bold">{{ num(d.cantidad) }}</td>
                <td class="text-right">{{ money(d.precio) }}</td>
                <td class="text-right">{{ money(d.total) }}</td>
                <td class="text-right">{{ Number(d.costo_unitario).toFixed(4) }}</td>
                <td>{{ d.lote || '—' }}</td>
                <td>{{ d.fecha_vencimiento ? fechaDMY(d.fecha_vencimiento) : '—' }}</td>
                <td class="text-right">{{ num(d.consumido) }}</td>
                <td class="text-right">{{ num(d.salido) }}</td>
                <td class="text-right text-weight-bold">{{ num(d.saldo) }}</td>
              </tr>
              <!-- Bajas y salidas por uso del lote (activas y anuladas) -->
              <tr v-if="d.salida_detalles?.length" class="bg-grey-1">
                <td colspan="13" class="q-py-xs">
                  <span class="text-grey-7 q-mr-sm">Salidas del lote:</span>
                  <q-chip v-for="s in d.salida_detalles" :key="s.id" dense square
                          :color="s.salida.estado === 'ANULADO' ? 'grey-3' : (s.salida.tipo === 'BAJA' ? 'red-1' : 'blue-1')"
                          :text-color="s.salida.estado === 'ANULADO' ? 'grey-6' : (s.salida.tipo === 'BAJA' ? 'negative' : 'primary')"
                          :class="s.salida.estado === 'ANULADO' ? 'text-strike' : ''">
                    #{{ s.salida.id }} {{ s.salida.tipo === 'USO' ? 'USO' : 'BAJA' }} · {{ s.salida.motivo }} · {{ num(s.cantidad) }}
                    · {{ formatFecha(s.salida.fecha_hora) }}{{ s.salida.estado === 'ANULADO' ? ' · ANULADA' : '' }}
                  </q-chip>
                </td>
              </tr>
              </template>
            </tbody>
          </q-markup-table>
          <div class="text-right text-subtitle1 q-mt-sm">Total: <b>{{ money(detalle?.total) }} Bs</b></div>
        </q-card-section>
      </q-card>
    </q-dialog>

    <!-- Anular -->
    <q-dialog v-model="anulacion.abierto" persistent>
      <q-card style="width:min(94vw,440px)">
        <q-card-section class="row items-center bg-negative text-white q-py-sm">
          <q-icon name="block" class="q-mr-sm" />
          <span class="text-subtitle2 text-weight-bold">Anular compra #{{ anulacion.row?.id }}</span>
          <q-space /><q-btn flat round dense icon="close" v-close-popup />
        </q-card-section>
        <q-form @submit.prevent="confirmarAnulacion">
          <q-card-section>
            <div class="text-body2 q-mb-sm">
              Sus lotes dejarán de contar en el stock. Si algún lote ya tuvo consumos, salidas o bajas, no se puede anular.
            </div>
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
import { imprimirCompraLaboratorio } from '../../../addons/labCompraPrint'
import { formatBoliviaDateTime } from '../../../addons/dateTime'

const { proxy } = getCurrentInstance()

const habilitado = computed(() => proxy.$store.comprasLaboratorio)
const canVer = computed(() => proxy.$store.hasPermission('Ver Compras Laboratorio'))
const canCrear = computed(() => proxy.$store.hasPermission('Crear Compras Laboratorio'))
const canAnular = computed(() => proxy.$store.hasPermission('Anular Compras Laboratorio'))

function money (v) { return Number(v || 0).toFixed(2) }
function num (v) { return Number(Number(v || 0).toFixed(4)).toString() }
function formatFecha (v) { return formatBoliviaDateTime(v) }
function fechaDMY (v) { const [a, m, d] = String(v).slice(0, 10).split('-'); return `${d}/${m}/${a}` }

const resumen = ref({ total_compras: 0, total_anuladas: 0, cantidad: 0 })
const proveedores = ref([])
const compras = ref([])
const cargando = ref(false)
const pagina = ref(1)
const total = ref(0)
const porPagina = 15
const paginas = computed(() => Math.max(1, Math.ceil(total.value / porPagina)))
const filtro = ref({ fecha_inicio: '', fecha_fin: '', proveedor_id: null, estado: null, es_apertura: null })
const exportando = ref(false)

let temporizador = null
function onFiltroChange () {
  clearTimeout(temporizador)
  temporizador = setTimeout(() => { pagina.value = 1; cargar() }, 350)
}

async function cargar () {
  cargando.value = true
  try {
    const { data } = await proxy.$axios.get('laboratorio/compras', { params: { page: pagina.value, per_page: porPagina, ...filtro.value } })
    resumen.value = data.resumen
    compras.value = data.compras?.data || []
    total.value = data.compras?.total || 0
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'Error al cargar las compras de laboratorio')
  } finally {
    cargando.value = false
  }
}

async function cargarProveedores () {
  try {
    const { data } = await proxy.$axios.get('laboratorio/proveedores')
    proveedores.value = data || []
  } catch (e) { /* el filtro queda vacío */ }
}

const detalleAbierto = ref(false)
const detalle = ref(null)
async function obtener (row) {
  const { data } = await proxy.$axios.get('laboratorio/compras/' + row.id)
  return data
}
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
    imprimirCompraLaboratorio(await obtener(row))
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'Error al imprimir la compra')
  }
}

async function descargar (url, params, nombre) {
  const res = await proxy.$axios.get(url, { params, responseType: 'blob' })
  const enlace = window.URL.createObjectURL(new Blob([res.data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }))
  const a = document.createElement('a')
  a.href = enlace
  a.download = nombre
  a.click()
  window.URL.revokeObjectURL(enlace)
}
async function exportarExcel () {
  exportando.value = true
  try {
    await descargar('laboratorio/compras/export-excel', filtro.value, 'compras_laboratorio_' + new Date().toISOString().slice(0, 10) + '.xlsx')
  } catch (e) {
    proxy.$alert.error('Error al generar el Excel')
  } finally {
    exportando.value = false
  }
}
async function exportarDetalle (row) {
  try {
    await descargar(`laboratorio/compras/${row.id}/export-excel`, {}, `compra_laboratorio_${row.id}.xlsx`)
  } catch (e) {
    proxy.$alert.error('Error al generar el Excel de la compra')
  }
}

const anulacion = ref({ abierto: false, row: null, motivo: '', guardando: false })
function anular (row) {
  anulacion.value = { abierto: true, row, motivo: '', guardando: false }
}
async function confirmarAnulacion () {
  anulacion.value.guardando = true
  try {
    await proxy.$axios.delete('laboratorio/compras/' + anulacion.value.row.id, { data: { motivo: anulacion.value.motivo } })
    anulacion.value.abierto = false
    proxy.$alert.success('Compra anulada')
    cargar()
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudo anular la compra')
  } finally {
    anulacion.value.guardando = false
  }
}

function init () {
  if (!habilitado.value || !canVer.value) return
  cargar()
  cargarProveedores()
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
