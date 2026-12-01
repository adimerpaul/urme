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
          <div class="text-h6 text-weight-bold">Inventario inicial (compra de apertura)</div>
          <div class="text-caption text-grey-6">El conteo físico de los reactivos e insumos que todavía no tienen lotes.</div>
        </div>
      </div>
      <q-banner dense rounded class="bg-blue-1 text-blue-10 q-mb-sm">
        <template #avatar><q-icon name="info" /></template>
        La fecha y hora del conteo es el <b>corte de consumo</b>: las solicitudes creadas antes ya están incluidas en el conteo y
        no descontarán estos reactivos. La cantidad propuesta es el stock registrado hoy en Reactivos (editable); ese dato no se modifica.
        Si un reactivo tiene varios lotes, agregue una fila por lote.
      </q-banner>

      <q-form ref="formRef" @submit.prevent="registrar">
        <div class="row q-col-gutter-sm q-mb-sm">
          <div class="col-12 col-sm-3">
            <q-input v-model="fechaHora" label="Fecha y hora del conteo *" dense outlined type="datetime-local" :max="ahora"
                     :rules="[v => !!v || 'Requerido']" />
          </div>
          <div class="col-12 col-sm-9">
            <q-input v-model="comentario" v-uppercase label="Comentario" dense outlined placeholder="INVENTARIO INICIAL" maxlength="500" />
          </div>
        </div>

        <q-markup-table dense flat bordered separator="horizontal" class="full-width q-mb-sm rounded-borders tabla-compra">
          <thead>
            <tr class="bg-grey-1 text-grey-7 text-uppercase">
              <th style="width:40px">Incluir</th>
              <th class="text-left">Reactivo / insumo</th>
              <th class="text-right" style="width:110px">Stock registrado</th>
              <th class="text-right" style="width:130px">Cantidad contada<br><span class="text-lowercase">(en su unidad)</span></th>
              <th class="text-right" style="width:110px">Costo unit. (Bs)</th>
              <th class="text-left" style="width:120px">Lote</th>
              <th class="text-left" style="width:140px">Vencimiento</th>
              <th style="width:70px"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="cargando"><td colspan="8" class="text-center q-pa-md"><q-spinner color="primary" size="24px" /></td></tr>
            <tr v-else-if="!filas.length">
              <td colspan="8" class="text-center text-grey-6 q-pa-md">Todos los reactivos activos ya tienen inventario: no hay nada que abrir.</td>
            </tr>
            <tr v-for="(fila, idx) in filas" :key="fila.uid" :class="fila.incluir ? '' : 'text-grey-5'">
              <td class="text-center"><q-checkbox v-model="fila.incluir" dense /></td>
              <td>
                {{ fila.reactivo.nombre }} <span class="text-grey-6">({{ fila.reactivo.unidad }})</span>
                <q-badge v-if="fila.reactivo.tipo === 'INSUMO'" color="grey-3" text-color="grey-8" class="q-ml-xs">INSUMO</q-badge>
                <span v-if="fila.extra" class="text-caption text-grey-6"> · otro lote</span>
              </td>
              <td class="text-right">{{ fila.extra ? '' : num(fila.reactivo.stock_actual) }}</td>
              <td><q-input v-model.number="fila.cantidad" dense outlined type="number" step="any" min="0" input-class="text-right"
                           :disable="!fila.incluir"
                           :rules="[v => !fila.incluir || Number(v) > 0 || '> 0']" /></td>
              <td><q-input v-model.number="fila.costo" dense outlined type="number" step="any" min="0" input-class="text-right" :disable="!fila.incluir" /></td>
              <td><q-input v-model="fila.lote" v-uppercase dense outlined :disable="!fila.incluir" maxlength="100" /></td>
              <td><q-input v-model="fila.fecha_vencimiento" dense outlined type="date" :disable="!fila.incluir" /></td>
              <td class="text-center">
                <q-btn v-if="!fila.extra" flat dense round icon="add" color="primary" size="sm" @click="otroLote(idx)"><q-tooltip>Otro lote</q-tooltip></q-btn>
                <q-btn v-else flat dense round icon="delete" color="negative" size="sm" @click="filas.splice(idx, 1)" />
              </td>
            </tr>
          </tbody>
        </q-markup-table>

        <div class="row items-center justify-end q-gutter-md">
          <div class="text-body2 text-grey-7">{{ incluidas.length }} lote(s) de {{ reactivosIncluidos }} reactivo(s)</div>
          <q-btn flat color="grey-7" label="Cancelar" no-caps to="/laboratorio-compras" />
          <q-btn rounded unelevated color="primary" label="Registrar inventario inicial" icon-right="save" no-caps type="submit"
                 :loading="guardando" :disable="!incluidas.length" />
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
const canCrear = computed(() => proxy.$store.hasPermission('Crear Compras Laboratorio'))
function num (v) { return Number(Number(v || 0).toFixed(4)).toString() }

const ahora = nowBoliviaDateTimeInput()
const fechaHora = ref(nowBoliviaDateTimeInput())
const comentario = ref('')
const filas = ref([])
const cargando = ref(false)
const guardando = ref(false)
const formRef = ref(null)
let uid = 0

const incluidas = computed(() => filas.value.filter(f => f.incluir))
const reactivosIncluidos = computed(() => new Set(incluidas.value.map(f => f.reactivo.id)).size)

function fila (reactivo, extra = false) {
  return {
    uid: ++uid, reactivo, extra,
    // Se proponen los que tienen stock registrado; los demás se pueden marcar.
    incluir: extra || Number(reactivo.stock_actual) > 0,
    cantidad: extra ? null : Number(reactivo.stock_actual) || null,
    costo: 0, lote: '', fecha_vencimiento: '',
  }
}
function otroLote (idx) {
  const base = filas.value[idx]
  let fin = idx + 1
  while (filas.value[fin]?.extra && filas.value[fin].reactivo.id === base.reactivo.id) fin++
  filas.value.splice(fin, 0, fila(base.reactivo, true))
}

async function cargar () {
  cargando.value = true
  try {
    const { data } = await proxy.$axios.get('laboratorio/compras/form-data')
    filas.value = (data.reactivos || []).filter(r => !r.tiene_lotes).map(r => fila(r))
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudieron cargar los reactivos')
  } finally {
    cargando.value = false
  }
}

function primerError (e) {
  const errores = e.response?.data?.errors
  return errores ? Object.values(errores)[0]?.[0] : e.response?.data?.message
}

function registrar () {
  formRef.value.validate(true).then(valido => {
    if (!valido) {
      proxy.$alert.error('Revise las cantidades marcadas en rojo')
      return
    }
    proxy.$alert.dialog(`¿Registrar el inventario inicial de ${reactivosIncluidos.value} reactivo(s), con corte el ${fechaHora.value.replace('T', ' ')}?`)
      .onOk(guardar)
  })
}

async function guardar () {
  guardando.value = true
  try {
    const { data } = await proxy.$axios.post('laboratorio/compras/apertura', {
      fecha_hora: fechaHora.value.replace('T', ' '),
      comentario: comentario.value || null,
      detalles: incluidas.value.map(f => ({
        reactivo_id: f.reactivo.id,
        presentacion: 'INVENTARIO INICIAL',
        cantidad_presentaciones: f.cantidad,
        contenido_por_presentacion: 1,
        precio: f.costo || 0,
        lote: f.lote || null,
        fecha_vencimiento: f.fecha_vencimiento || null,
      })),
    })
    proxy.$alert.success(`Inventario inicial registrado (compra #${data.id})`)
    router.push('/laboratorio-compras')
  } catch (e) {
    proxy.$alert.error(primerError(e) || 'No se pudo registrar el inventario inicial')
  } finally {
    guardando.value = false
  }
}

watch(() => [proxy.$store.isLogged, habilitado.value], ([logueado]) => {
  if (logueado && habilitado.value && canCrear.value && !filas.value.length) cargar()
}, { immediate: true })
</script>

<style scoped>
.compras-compactas :deep(.q-field--dense:not(.q-textarea) .q-field__control),
.compras-compactas :deep(.q-field--dense:not(.q-textarea) .q-field__marginal) { height: 30px; min-height: 30px; }
.compras-compactas :deep(.q-field--dense .q-field__native),
.compras-compactas :deep(.q-field--dense .q-field__input),
.compras-compactas :deep(.q-field--dense .q-field__label) { font-size: 11px; }
.compras-compactas :deep(.q-field__bottom) { min-height: 14px; padding-top: 2px; font-size: 10px; }
.tabla-compra :deep(th), .tabla-compra :deep(td) { padding: 4px; font-size: 11px; }
</style>
