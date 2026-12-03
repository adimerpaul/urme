<template>
  <!-- Kardex con lotes, consumos y saldos (inventario de laboratorio encendido). -->
  <div>
    <div class="row items-center q-mb-md">
      <div>
        <div class="text-h6 text-weight-bold">Kardex de reactivos e insumos</div>
        <div class="text-caption text-grey-7">Apertura, compras, consumos, reversiones, bajas, salidas y anulaciones, con saldo acumulado y valorizado</div>
      </div>
    </div>
    <q-form class="row q-col-gutter-sm items-start q-mb-sm" @submit="consultar">
      <div class="col-12 col-sm-4">
        <q-select v-model="reactivo" :options="opciones" :option-label="r => r ? `${r.nombre} (${r.unidad})` : ''" label="Reactivo / insumo" outlined dense
                  use-input clearable input-debounce="300" @filter="filtrar" :rules="[v => !!v || 'Seleccione un reactivo']" />
      </div>
      <div class="col-6 col-sm-2"><q-input v-model="desde" type="date" outlined dense stack-label label="Desde" :rules="[v => !!v || 'Requerido']" /></div>
      <div class="col-6 col-sm-2">
        <q-input v-model="hasta" type="date" outlined dense stack-label label="Hasta" :rules="[v => !!v || 'Requerido', v => !desde || v >= desde || 'Posterior a Desde']" />
      </div>
      <div class="col-auto"><q-btn label="Consultar" icon="search" type="submit" color="primary" no-caps :loading="cargando" /></div>
      <div class="col-auto"><q-btn label="PDF" icon="picture_as_pdf" outline color="teal" no-caps :disable="!datos" :loading="descargando === 'pdf'" @click="descargar('pdf')" /></div>
      <div class="col-auto"><q-btn label="Excel" icon="table_view" outline color="green-8" no-caps :disable="!datos" :loading="descargando === 'excel'" @click="descargar('excel')" /></div>
    </q-form>
    <q-btn-toggle v-model="rango" dense unelevated no-caps toggle-color="primary" color="grey-3" text-color="grey-8" class="q-mb-md"
                  :options="[{ label: 'Este mes', value: 'mes' }, { label: 'Mes pasado', value: 'mes_pasado' }, { label: 'Este año', value: 'anio' }]"
                  @update:model-value="aplicarRango" />
    <ReporteLaboratorio v-if="datos" :reporte="datos" />
    <q-banner v-else class="bg-grey-2">Seleccione un reactivo y un rango de fechas.</q-banner>
  </div>
</template>

<script setup>
import { ref, getCurrentInstance } from 'vue'
import ReporteLaboratorio from './ReporteLaboratorio.vue'
import { descargarReporteLaboratorio } from '../../addons/descargaReporte'

const { proxy } = getCurrentInstance()
const ymd = f => `${f.getFullYear()}-${String(f.getMonth() + 1).padStart(2, '0')}-${String(f.getDate()).padStart(2, '0')}`
const reactivo = ref(null)
const opciones = ref([])
const desde = ref('')
const hasta = ref('')
const rango = ref('mes')
const datos = ref(null)
const cargando = ref(false)
const descargando = ref(null)

function aplicarRango (valor) {
  const hoy = new Date()
  const r = { mes: [new Date(hoy.getFullYear(), hoy.getMonth(), 1), new Date(hoy.getFullYear(), hoy.getMonth() + 1, 0)],
    mes_pasado: [new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1), new Date(hoy.getFullYear(), hoy.getMonth(), 0)],
    anio: [new Date(hoy.getFullYear(), 0, 1), new Date(hoy.getFullYear(), 11, 31)] }[valor]
  if (!r) return
  desde.value = ymd(r[0])
  hasta.value = ymd(r[1])
  if (reactivo.value) consultar()
}
aplicarRango('mes')

async function filtrar (q, update, abort) {
  try {
    const { data } = await proxy.$axios.get('reactivos', { params: { q, per_page: 100 } })
    update(() => { opciones.value = data.data })
  } catch (e) {
    abort()
  }
}
const params = () => ({ reactivo_id: reactivo.value?.id, desde: desde.value, hasta: hasta.value })
async function consultar () {
  if (!reactivo.value || !desde.value || !hasta.value || hasta.value < desde.value) return
  cargando.value = true
  try {
    datos.value = (await proxy.$axios.get('laboratorio/reportes/kardex', { params: params() })).data
  } catch (e) {
    datos.value = null
    proxy.$alert.error(e.response?.data?.message || 'No se pudo consultar el kardex')
  } finally {
    cargando.value = false
  }
}
async function descargar (formato) {
  descargando.value = formato
  try {
    await descargarReporteLaboratorio(proxy.$axios, 'kardex', params(), formato)
  } catch (e) {
    proxy.$alert.error('No se pudo descargar el kardex')
  } finally {
    descargando.value = null
  }
}
</script>
