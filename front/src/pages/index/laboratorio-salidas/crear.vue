<template>
  <q-page class="q-pa-sm compras-compactas">

    <div v-if="proxy.$store.isLogged && !habilitado"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="toggle_off" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Módulo no habilitado</div>
      <div class="text-body2 text-grey-6">El inventario de laboratorio todavía no está activo</div>
    </div>

    <div v-else-if="proxy.$store.isLogged && !canRegistrar"
         class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="lock" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Sin acceso</div>
      <div class="text-body2 text-grey-6">No tiene permiso para registrar salidas de laboratorio</div>
    </div>

    <template v-else-if="proxy.$store.isLogged">
      <div class="row items-center q-mb-sm">
        <q-btn flat dense round icon="arrow_back" color="grey-7" class="q-mr-sm" to="/laboratorio-salidas" />
        <div>
          <div class="text-h6 text-weight-bold">Nueva baja o salida por uso</div>
          <div class="text-caption text-grey-6">Por lote y sin superar su saldo. Se sugiere el lote que vence antes; un lote vencido solo se puede dar de baja.</div>
        </div>
      </div>
      <q-separator class="q-mb-md" />

      <q-form ref="formRef" @submit.prevent="registrar">
        <div class="row q-col-gutter-sm q-mb-sm items-start">
          <div class="col-12 col-sm-3">
            <q-btn-toggle v-model="salida.tipo" spread no-caps unelevated toggle-color="primary" color="grey-2" text-color="grey-8"
                          :options="tipos" @update:model-value="cambiarTipo" />
          </div>
          <div class="col-12 col-sm-3">
            <q-select v-model="salida.motivo" label="Motivo *" dense outlined :options="motivos[salida.tipo] || []"
                      :rules="[v => !!v || 'Indique el motivo']" />
          </div>
          <div class="col-12 col-sm-3">
            <q-input v-model="salida.fecha_hora" label="Fecha y hora *" dense outlined type="datetime-local" :max="ahora"
                     :rules="[v => !!v || 'Requerido']" @update:model-value="recargarLotes" />
          </div>
          <div class="col-12 col-sm-3">
            <q-input v-model="salida.observacion" v-uppercase label="Observación" dense outlined maxlength="500" />
          </div>
        </div>

        <div class="row items-center q-mb-xs">
          <span class="text-subtitle2 text-weight-bold text-grey-8">Lotes</span>
          <q-space />
          <q-btn rounded unelevated dense no-caps color="teal-1" text-color="primary" class="text-weight-bold" label="Agregar línea" icon="add" @click="agregarLinea" />
        </div>

        <q-markup-table dense flat bordered separator="horizontal" class="full-width q-mb-sm rounded-borders tabla-compra">
          <thead>
            <tr class="bg-grey-1 text-grey-7 text-uppercase">
              <th style="width:40px"></th>
              <th class="text-left" style="min-width:220px">Reactivo / insumo</th>
              <th class="text-left" style="min-width:260px">Lote (vence · saldo)</th>
              <th class="text-right" style="width:120px">Saldo</th>
              <th class="text-right" style="width:130px">Cantidad</th>
              <th class="text-right" style="width:90px">Costo</th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="!salida.detalles.length"><td colspan="6" class="text-center text-grey-5 q-pa-md">Sin líneas: agregue una para comenzar</td></tr>
            <tr v-for="(linea, idx) in salida.detalles" :key="linea.uid">
              <td class="text-center"><q-btn flat dense round icon="delete" color="negative" size="sm" @click="salida.detalles.splice(idx, 1)" /></td>
              <td>
                <q-select v-model="linea.reactivo_id" dense outlined use-input input-debounce="0" :options="opciones" option-value="id"
                          :option-label="r => r ? `${r.nombre} (${r.unidad})` : ''" emit-value map-options
                          :rules="[v => !!v || 'Seleccione']" @filter="filtrar" @update:model-value="cargarLotes(linea, true)" />
              </td>
              <td>
                <q-select v-model="linea.lote_id" dense outlined :options="linea.lotes" option-value="id" :option-label="etiquetaLote"
                          emit-value map-options :option-disable="l => salida.tipo === 'USO' && l.vencido" :loading="linea.cargando"
                          :disable="!linea.reactivo_id" :rules="[v => !!v || 'Seleccione el lote', v => !loteVencidoEnUso(linea, v) || 'Vencido: solo se puede dar de baja']">
                  <template #option="scope">
                    <q-item v-bind="scope.itemProps">
                      <q-item-section>
                        <q-item-label>{{ scope.opt.lote || 'SIN LOTE' }} <span class="text-grey-6">· compra #{{ scope.opt.lab_compra_id }}</span></q-item-label>
                        <q-item-label caption>
                          vence {{ scope.opt.fecha_vencimiento ? fechaDMY(scope.opt.fecha_vencimiento) : '—' }} · saldo {{ num(scope.opt.saldo) }}
                          <span v-if="scope.opt.vencido" class="text-negative text-weight-bold">· VENCIDO</span>
                        </q-item-label>
                      </q-item-section>
                    </q-item>
                  </template>
                </q-select>
                <div v-if="linea.reactivo_id && !linea.cargando && !linea.lotes.length" class="text-caption text-negative">Sin lotes con saldo</div>
              </td>
              <td class="text-right">{{ loteDe(linea) ? `${num(loteDe(linea).saldo)} ${unidadDe(linea)}` : '—' }}</td>
              <td><q-input v-model.number="linea.cantidad" dense outlined type="number" step="any" min="0" input-class="text-right"
                           :rules="[v => Number(v) > 0 || '> 0', v => !loteDe(linea) || Number(v) <= disponible(linea) || `Máximo ${num(disponible(linea))}`]" /></td>
              <td class="text-right">{{ loteDe(linea) ? money((Number(linea.cantidad) || 0) * loteDe(linea).costo_unitario) : '—' }}</td>
            </tr>
          </tbody>
        </q-markup-table>

        <div class="row items-center justify-end q-gutter-md">
          <div class="text-h6">Costo: <span class="text-primary text-weight-bold">{{ money(costoTotal) }} Bs</span></div>
          <q-btn flat color="grey-7" label="Cancelar" no-caps to="/laboratorio-salidas" />
          <q-btn rounded unelevated color="primary" :label="salida.tipo === 'BAJA' ? 'Registrar baja' : 'Registrar salida por uso'" icon-right="save"
                 no-caps type="submit" :loading="guardando" :disable="!salida.detalles.length" />
        </div>
      </q-form>
    </template>
  </q-page>
</template>

<script setup>
import { ref, computed, watch, getCurrentInstance } from 'vue'
import { useRouter } from 'vue-router'
import { nowBoliviaDateTimeInput } from '../../../addons/dateTime'

const { proxy } = getCurrentInstance()
const router = useRouter()

const habilitado = computed(() => proxy.$store.comprasLaboratorio)
const canRegistrar = computed(() => proxy.$store.hasPermission('Registrar Salidas Laboratorio'))

function money (v) { return Number(v || 0).toFixed(2) }
function num (v) { return Number(Number(v || 0).toFixed(4)).toString() }
function fechaDMY (v) { const [a, m, d] = String(v).slice(0, 10).split('-'); return `${d}/${m}/${a}` }

const ahora = nowBoliviaDateTimeInput()
const tipos = ref([{ value: 'BAJA', label: 'BAJA' }, { value: 'USO', label: 'SALIDA POR USO' }])
const motivos = ref({})
const reactivos = ref([])
const opciones = ref([])
const guardando = ref(false)
const formRef = ref(null)
let uid = 0

const salida = ref({ tipo: 'USO', motivo: null, fecha_hora: nowBoliviaDateTimeInput(), observacion: '', detalles: [] })

function agregarLinea () {
  salida.value.detalles.push({ uid: ++uid, reactivo_id: null, lote_id: null, lotes: [], cargando: false, cantidad: null })
}
function filtrar (val, update) {
  const texto = (val || '').toUpperCase()
  update(() => { opciones.value = reactivos.value.filter(r => r.con_saldo && (!texto || r.nombre.includes(texto) || (r.codigo || '').includes(texto))) })
}

function loteDe (linea) { return linea.lotes.find(l => l.id === linea.lote_id) }
function unidadDe (linea) { return reactivos.value.find(r => r.id === linea.reactivo_id)?.unidad || '' }
function etiquetaLote (l) {
  return l ? `${l.lote || 'SIN LOTE'} · ${l.fecha_vencimiento ? fechaDMY(l.fecha_vencimiento) : 'sin venc.'} · saldo ${num(l.saldo)}${l.vencido ? ' · VENCIDO' : ''}` : ''
}
function loteVencidoEnUso (linea, id) { return salida.value.tipo === 'USO' && !!linea.lotes.find(l => l.id === id)?.vencido }
// Lo que queda del lote descontando las otras líneas del mismo lote (el backend también lo suma).
function disponible (linea) {
  const lote = loteDe(linea)
  if (!lote) return 0
  const otras = salida.value.detalles.filter(l => l !== linea && l.lote_id === linea.lote_id).reduce((s, l) => s + (Number(l.cantidad) || 0), 0)
  return Math.round((lote.saldo - otras) * 10000) / 10000
}
const costoTotal = computed(() => salida.value.detalles.reduce((s, l) => s + (loteDe(l) ? (Number(l.cantidad) || 0) * loteDe(l).costo_unitario : 0), 0))

// Sugerido: el primero en orden FEFO que se pueda usar (en una salida por uso, el primero no vencido).
function sugerir (linea) {
  const usable = linea.lotes.filter(l => !(salida.value.tipo === 'USO' && l.vencido))
  if (!usable.some(l => l.id === linea.lote_id)) linea.lote_id = usable[0]?.id || null
}
async function cargarLotes (linea, nuevo = false) {
  if (nuevo) { linea.lote_id = null; linea.lotes = [] }
  if (!linea.reactivo_id) return
  linea.cargando = true
  try {
    const { data } = await proxy.$axios.get('laboratorio/salidas/lotes', { params: { reactivo_id: linea.reactivo_id, fecha: salida.value.fecha_hora.slice(0, 10) } })
    linea.lotes = data || []
    sugerir(linea)
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudieron cargar los lotes')
  } finally {
    linea.cargando = false
  }
}
function recargarLotes () { salida.value.detalles.forEach(l => cargarLotes(l)) }
function cambiarTipo () {
  salida.value.motivo = null
  salida.value.detalles.forEach(sugerir)
}

async function cargarDatos () {
  try {
    const { data } = await proxy.$axios.get('laboratorio/salidas/form-data')
    tipos.value = data.tipos || tipos.value
    motivos.value = data.motivos || {}
    reactivos.value = data.reactivos || []
    opciones.value = reactivos.value.filter(r => r.con_saldo)
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudieron cargar los reactivos')
  }
}

function errores (e) {
  const lista = e.response?.data?.errors
  return lista ? Object.values(lista).flat().join(' ') : e.response?.data?.message
}

async function registrar () {
  if (!(await formRef.value.validate(true))) {
    proxy.$alert.error('Revise los campos marcados en rojo')
    return
  }
  guardando.value = true
  try {
    const { data } = await proxy.$axios.post('laboratorio/salidas', {
      tipo: salida.value.tipo,
      motivo: salida.value.motivo,
      observacion: salida.value.observacion || null,
      fecha_hora: salida.value.fecha_hora.replace('T', ' '),
      detalles: salida.value.detalles.map(l => ({ lab_compra_detalle_id: l.lote_id, cantidad: l.cantidad })),
    })
    proxy.$alert.success(`${salida.value.tipo === 'BAJA' ? 'Baja' : 'Salida por uso'} #${data.id} registrada`)
    router.push('/laboratorio-salidas')
  } catch (e) {
    proxy.$alert.error(errores(e) || 'Error al registrar la salida')
  } finally {
    guardando.value = false
  }
}

function init () {
  if (!habilitado.value || !canRegistrar.value || reactivos.value.length) return
  cargarDatos()
  if (!salida.value.detalles.length) agregarLinea()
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
.tabla-compra :deep(th), .tabla-compra :deep(td) { padding: 4px; font-size: 11px; }
</style>
