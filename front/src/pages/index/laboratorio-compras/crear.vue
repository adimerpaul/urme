<template>
  <q-page class="q-pa-sm compras-compactas">

    <div v-if="proxy.$store.isLogged && !habilitado"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="toggle_off" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Módulo no habilitado</div>
      <div class="text-body2 text-grey-6">Las compras de laboratorio todavía no están activas</div>
    </div>

    <div v-else-if="proxy.$store.isLogged && !canCrear"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="lock" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Sin acceso</div>
      <div class="text-body2 text-grey-6">No tiene permiso para registrar compras de laboratorio</div>
    </div>

    <template v-else-if="proxy.$store.isLogged">
      <div class="row items-center q-mb-sm">
        <q-btn flat dense round icon="arrow_back" color="grey-7" class="q-mr-sm" to="/laboratorio-compras" />
        <div>
          <div class="text-h6 text-weight-bold">Nueva compra de laboratorio</div>
          <div class="text-caption text-grey-6">Cada línea es un lote. La cantidad ingresa en la unidad del reactivo: presentaciones × contenido.</div>
        </div>
      </div>
      <q-separator class="q-mb-md" />

      <q-form ref="formRef" @submit.prevent="registrar">
        <div class="row q-col-gutter-sm q-mb-sm">
          <div class="col-12 col-sm-4">
            <q-select v-model="compra.proveedor_id" label="Proveedor" dense outlined clearable :options="proveedores"
                      option-value="id" option-label="nombre" emit-value map-options>
              <template #after>
                <q-btn flat round dense icon="add" color="primary" @click="proveedorRapido.abierto = true">
                  <q-tooltip>Nuevo proveedor</q-tooltip>
                </q-btn>
              </template>
            </q-select>
          </div>
          <div class="col-12 col-sm-3">
            <q-input v-model="compra.fecha_hora" label="Fecha y hora *" dense outlined type="datetime-local"
                     :max="ahora" :rules="[v => !!v || 'Requerido']" />
          </div>
          <div class="col-12 col-sm-2">
            <q-input v-model="compra.nro_factura" v-uppercase label="N.º de factura" dense outlined maxlength="50" />
          </div>
          <div class="col-12 col-sm-3">
            <q-select v-model="compra.tipo_pago" label="Tipo de pago" dense outlined :options="tiposPago"
                      hint="Informativo: no genera egreso de caja" />
          </div>
          <div class="col-12">
            <q-input v-model="compra.comentario" v-uppercase label="Comentario" dense outlined type="textarea" rows="1" maxlength="500" />
          </div>
        </div>

        <div class="row items-center q-mb-xs">
          <span class="text-subtitle2 text-weight-bold text-grey-8">Lotes</span>
          <q-space />
          <q-btn rounded unelevated dense no-caps color="teal-1" text-color="primary" class="text-weight-bold"
                 label="Agregar línea" icon="add" @click="agregarLinea" />
        </div>

        <q-markup-table dense flat bordered separator="horizontal" class="full-width q-mb-sm rounded-borders tabla-compra">
          <thead>
            <tr class="bg-grey-1 text-grey-7 text-uppercase">
              <th style="width:40px"></th>
              <th class="text-left" style="min-width:200px">Reactivo / insumo</th>
              <th class="text-left" style="min-width:140px">Presentación</th>
              <th class="text-right" style="width:80px">Present.</th>
              <th class="text-right" style="width:95px">Contenido<br><span class="text-lowercase">(en su unidad)</span></th>
              <th class="text-right" style="width:110px">Cantidad</th>
              <th class="text-right" style="width:95px">Precio</th>
              <th class="text-right" style="width:90px">Subtotal</th>
              <th class="text-right" style="width:90px">Costo unit.</th>
              <th class="text-left" style="width:110px">Lote</th>
              <th class="text-left" style="width:135px">Vencimiento</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!compra.detalles.length">
              <td colspan="11" class="text-center text-grey-5 q-pa-md">Sin líneas: agregue una para comenzar</td>
            </tr>
            <tr v-for="(linea, idx) in compra.detalles" :key="linea.uid">
              <td class="text-center"><q-btn flat dense round icon="delete" color="negative" size="sm" @click="compra.detalles.splice(idx, 1)" /></td>
              <td>
                <q-select v-model="linea.reactivo_id" dense outlined use-input input-debounce="0" :options="opciones"
                          option-value="id" :option-label="etiquetaReactivo" emit-value map-options
                          :rules="[v => !!v || 'Seleccione', v => !requiereApertura(v) || 'Primero cargue su inventario inicial']"
                          @filter="filtrar">
                  <template #option="scope">
                    <q-item v-bind="scope.itemProps">
                      <q-item-section>
                        <q-item-label>{{ scope.opt.nombre }} <span class="text-grey-6">({{ scope.opt.unidad }})</span></q-item-label>
                        <q-item-label caption>
                          {{ scope.opt.tipo }} · stock {{ num(scope.opt.stock) }}
                          <span v-if="requiereApertura(scope.opt.id)" class="text-negative">· requiere inventario inicial</span>
                        </q-item-label>
                      </q-item-section>
                    </q-item>
                  </template>
                </q-select>
              </td>
              <td><q-input v-model="linea.presentacion" v-uppercase dense outlined placeholder="CAJA X 100 TIRAS"
                           :rules="[v => !!(v && v.trim()) || 'Requerido']" /></td>
              <td><q-input v-model.number="linea.cantidad_presentaciones" dense outlined type="number" step="any" min="0" input-class="text-right"
                           :rules="[v => Number(v) > 0 || '> 0']" /></td>
              <td><q-input v-model.number="linea.contenido_por_presentacion" dense outlined type="number" step="any" min="0" input-class="text-right"
                           :rules="[v => Number(v) > 0 || '> 0']" /></td>
              <td class="text-right text-weight-bold">{{ num(cantidadDe(linea)) }} {{ unidadDe(linea.reactivo_id) }}</td>
              <td><q-input v-model.number="linea.precio" dense outlined type="number" step="0.01" min="0" input-class="text-right"
                           :rules="[v => Number(v) >= 0 || '≥ 0']" /></td>
              <td class="text-right">{{ money(subtotalDe(linea)) }}</td>
              <td class="text-right">{{ costoDe(linea) }}</td>
              <td><q-input v-model="linea.lote" v-uppercase dense outlined maxlength="100" /></td>
              <td><q-input v-model="linea.fecha_vencimiento" dense outlined type="date" :min="compra.fecha_hora?.slice(0, 10)" /></td>
            </tr>
          </tbody>
        </q-markup-table>

        <div class="row items-center justify-end q-gutter-md">
          <div class="text-h6">Total: <span class="text-primary text-weight-bold">{{ money(total) }} Bs</span></div>
          <q-btn flat color="grey-7" label="Cancelar" no-caps to="/laboratorio-compras" />
          <q-btn rounded unelevated color="primary" label="Registrar compra" icon-right="save" no-caps type="submit"
                 :loading="guardando" :disable="!compra.detalles.length" />
        </div>
      </q-form>
    </template>

    <q-dialog v-model="proveedorRapido.abierto" persistent>
      <q-card style="width:min(96vw,380px)">
        <q-card-section class="bg-primary text-white q-py-sm"><span class="text-subtitle2 text-weight-bold">Nuevo proveedor</span></q-card-section>
        <q-card-section>
          <q-form @submit.prevent="guardarProveedor">
            <q-input v-model="proveedorRapido.nombre" v-uppercase label="Nombre *" dense outlined class="q-mb-sm" autofocus
                     :rules="[v => !!(v && v.trim()) || 'Requerido']" />
            <q-input v-model="proveedorRapido.nit" label="NIT" dense outlined class="q-mb-md" />
            <div class="row justify-end q-gutter-sm">
              <q-btn flat color="grey-7" label="Cancelar" no-caps v-close-popup />
              <q-btn color="primary" label="Crear" type="submit" no-caps :loading="proveedorRapido.guardando" />
            </div>
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>
  </q-page>
</template>

<script setup>
import { ref, computed, watch, getCurrentInstance } from 'vue'
import { useRouter } from 'vue-router'
import { nowBoliviaDateTimeInput } from '../../../addons/dateTime'

const { proxy } = getCurrentInstance()
const router = useRouter()

const habilitado = computed(() => proxy.$store.comprasLaboratorio)
const canCrear = computed(() => proxy.$store.hasPermission('Crear Compras Laboratorio'))

function money (v) { return Number(v || 0).toFixed(2) }
function num (v) { return Number(Number(v || 0).toFixed(4)).toString() }

const ahora = nowBoliviaDateTimeInput()
const reactivos = ref([])
const opciones = ref([])
const proveedores = ref([])
const tiposPago = ref(['EFECTIVO', 'TRANSFERENCIA', 'TARJETA', 'CREDITO'])
const guardando = ref(false)
const formRef = ref(null)
let uid = 0

function compraVacia () {
  return { proveedor_id: null, fecha_hora: nowBoliviaDateTimeInput(), nro_factura: '', tipo_pago: 'EFECTIVO', comentario: '', detalles: [] }
}
const compra = ref(compraVacia())

function agregarLinea () {
  compra.value.detalles.push({
    uid: ++uid, reactivo_id: null, presentacion: '', cantidad_presentaciones: 1, contenido_por_presentacion: null,
    precio: 0, lote: '', fecha_vencimiento: '',
  })
}

const porId = computed(() => Object.fromEntries(reactivos.value.map(r => [r.id, r])))
function unidadDe (id) { return porId.value[id]?.unidad || '' }
function etiquetaReactivo (r) { return r ? `${r.nombre} (${r.unidad})` : '' }
// Con stock registrado antes del inventario y sin lotes, primero va la apertura (el backend también lo exige).
function requiereApertura (id) {
  const r = porId.value[id]
  return !!r && !r.tiene_lotes && Number(r.stock_actual) > 0
}

// Mismo cálculo que el backend (StockLaboratorio::lineaDeCompra); allí se recalcula.
function cantidadDe (l) { return (Number(l.cantidad_presentaciones) || 0) * (Number(l.contenido_por_presentacion) || 0) }
function subtotalDe (l) { return Math.round((Number(l.cantidad_presentaciones) || 0) * (Number(l.precio) || 0) * 100) / 100 }
function costoDe (l) {
  const contenido = Number(l.contenido_por_presentacion) || 0
  return contenido > 0 ? ((Number(l.precio) || 0) / contenido).toFixed(4) : '—'
}
const total = computed(() => compra.value.detalles.reduce((s, l) => s + subtotalDe(l), 0))

function filtrar (val, update) {
  const texto = (val || '').toUpperCase()
  update(() => { opciones.value = reactivos.value.filter(r => !texto || r.nombre.includes(texto) || (r.codigo || '').includes(texto)) })
}

async function cargarDatos () {
  try {
    const [{ data: form }, { data: provs }] = await Promise.all([
      proxy.$axios.get('laboratorio/compras/form-data'),
      proxy.$axios.get('laboratorio/proveedores'),
    ])
    reactivos.value = form.reactivos || []
    opciones.value = reactivos.value
    tiposPago.value = form.tipos_pago || tiposPago.value
    proveedores.value = provs || []
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudieron cargar los reactivos')
  }
}

const proveedorRapido = ref({ abierto: false, nombre: '', nit: '', guardando: false })
async function guardarProveedor () {
  proveedorRapido.value.guardando = true
  try {
    const { data } = await proxy.$axios.post('laboratorio/proveedores', { nombre: proveedorRapido.value.nombre, nit: proveedorRapido.value.nit })
    proveedores.value = [...proveedores.value, data].sort((a, b) => a.nombre.localeCompare(b.nombre))
    compra.value.proveedor_id = data.id
    proveedorRapido.value = { abierto: false, nombre: '', nit: '', guardando: false }
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudo crear el proveedor')
    proveedorRapido.value.guardando = false
  }
}

function primerError (e) {
  const errores = e.response?.data?.errors
  return errores ? Object.values(errores)[0]?.[0] : e.response?.data?.message
}

async function registrar () {
  if (!(await formRef.value.validate(true))) {
    proxy.$alert.error('Revise los campos marcados en rojo')
    return
  }
  guardando.value = true
  try {
    const { data } = await proxy.$axios.post('laboratorio/compras', {
      proveedor_id: compra.value.proveedor_id,
      fecha_hora: compra.value.fecha_hora.replace('T', ' '),
      nro_factura: compra.value.nro_factura || null,
      tipo_pago: compra.value.tipo_pago,
      comentario: compra.value.comentario || null,
      detalles: compra.value.detalles.map(l => ({
        reactivo_id: l.reactivo_id,
        presentacion: l.presentacion,
        cantidad_presentaciones: l.cantidad_presentaciones,
        contenido_por_presentacion: l.contenido_por_presentacion,
        precio: l.precio || 0,
        lote: l.lote || null,
        fecha_vencimiento: l.fecha_vencimiento || null,
      })),
    })
    proxy.$alert.success(`Compra #${data.id} registrada`)
    router.push('/laboratorio-compras')
  } catch (e) {
    proxy.$alert.error(primerError(e) || 'Error al registrar la compra')
  } finally {
    guardando.value = false
  }
}

function init () {
  if (!habilitado.value || !canCrear.value || reactivos.value.length) return
  cargarDatos()
  if (!compra.value.detalles.length) agregarLinea()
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
.compras-compactas :deep(.q-textarea.q-field--dense .q-field__control) { min-height: 38px; }
.compras-compactas :deep(.q-field__bottom) { min-height: 14px; padding-top: 2px; font-size: 10px; }
.tabla-compra :deep(th), .tabla-compra :deep(td) { padding: 4px; font-size: 11px; }
.tabla-compra :deep(input[type='number']) { padding-left: 2px; padding-right: 2px; }
</style>
