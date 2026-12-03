<template>
  <q-page class="q-pa-md">
    <div v-if="proxy.$store.isLogged && !habilitado" class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="toggle_off" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Módulo no habilitado</div>
      <div class="text-body2 text-grey-6">El inventario de laboratorio todavía no está activo</div>
    </div>
    <div v-else-if="proxy.$store.isLogged && !canVer" class="column items-center justify-center q-gutter-sm" style="min-height:320px">
      <q-icon name="lock" size="72px" color="grey-4" />
      <div class="text-h6 text-grey-5">Sin acceso</div>
    </div>

    <template v-else-if="proxy.$store.isLogged">
      <div class="text-h5 text-weight-bold">Reportes de inventario de laboratorio</div>
      <div class="text-body2 text-grey-6 q-mb-md">Inventario valorizado, consumo, compras y salidas. En pantalla, PDF y Excel.</div>

      <q-tabs v-model="reporte" dense align="left" no-caps active-color="primary" indicator-color="primary" class="text-grey-7" @update:model-value="datos = null">
        <q-tab name="inventario" icon="inventory_2" label="Inventario valorizado" />
        <q-tab name="consumo" icon="science" label="Consumo por período" />
        <q-tab name="compras" icon="shopping_basket" label="Compras por período" />
        <q-tab name="salidas" icon="output" label="Bajas y salidas" />
      </q-tabs>
      <q-separator class="q-mb-md" />

      <div class="row q-col-gutter-sm items-center q-mb-md">
        <template v-if="reporte === 'inventario'">
          <div class="col-auto"><q-input v-model="fecha" type="date" dense outlined stack-label label="A la fecha" style="width:160px" /></div>
        </template>
        <template v-else>
          <div class="col-auto"><q-input v-model="desde" type="date" dense outlined stack-label label="Desde" style="width:160px" /></div>
          <div class="col-auto"><q-input v-model="hasta" type="date" dense outlined stack-label label="Hasta" style="width:160px" /></div>
          <div v-if="reporte === 'compras'" class="col-auto">
            <q-select v-model="proveedorId" :options="proveedores" option-value="id" option-label="nombre" emit-value map-options clearable
                      dense outlined label="Proveedor" style="width:220px" />
          </div>
        </template>
        <div class="col-auto"><q-btn color="primary" icon="search" label="Consultar" no-caps :loading="cargando" @click="consultar" /></div>
        <div class="col-auto"><q-btn outline color="teal" icon="picture_as_pdf" label="PDF" no-caps :loading="descargando === 'pdf'" @click="descargar('pdf')" /></div>
        <div class="col-auto"><q-btn outline color="green-8" icon="table_view" label="Excel" no-caps :loading="descargando === 'excel'" @click="descargar('excel')" /></div>
      </div>

      <ReporteLaboratorio v-if="datos" :reporte="datos" />
      <q-banner v-else class="bg-grey-2">Elija el período y pulse Consultar.</q-banner>
    </template>
  </q-page>
</template>

<script setup>
import { ref, computed, watch, getCurrentInstance } from 'vue'
import ReporteLaboratorio from '../../../components/laboratorio/ReporteLaboratorio.vue'
import { descargarReporteLaboratorio } from '../../../addons/descargaReporte'

const { proxy } = getCurrentInstance()
const habilitado = computed(() => proxy.$store.comprasLaboratorio)
const canVer = computed(() => proxy.$store.hasPermission('Ver Inventario Laboratorio'))

const hoy = new Date()
const ymd = f => `${f.getFullYear()}-${String(f.getMonth() + 1).padStart(2, '0')}-${String(f.getDate()).padStart(2, '0')}`
const reporte = ref('inventario')
const fecha = ref(ymd(hoy))
const desde = ref(ymd(new Date(hoy.getFullYear(), hoy.getMonth(), 1)))
const hasta = ref(ymd(hoy))
const proveedorId = ref(null)
const proveedores = ref([])
const datos = ref(null)
const cargando = ref(false)
const descargando = ref(null)

const params = () => reporte.value === 'inventario'
  ? { fecha: fecha.value }
  : { desde: desde.value, hasta: hasta.value, ...(reporte.value === 'compras' && proveedorId.value ? { proveedor_id: proveedorId.value } : {}) }

async function consultar () {
  cargando.value = true
  try {
    datos.value = (await proxy.$axios.get(`laboratorio/reportes/${reporte.value}`, { params: params() })).data
  } catch (e) {
    datos.value = null
    proxy.$alert.error(e.response?.data?.message || 'No se pudo generar el reporte')
  } finally {
    cargando.value = false
  }
}
async function descargar (formato) {
  descargando.value = formato
  try {
    await descargarReporteLaboratorio(proxy.$axios, reporte.value, params(), formato)
  } catch (e) {
    proxy.$alert.error('No se pudo descargar el reporte')
  } finally {
    descargando.value = null
  }
}

watch(() => [proxy.$store.isLogged, habilitado.value], async ([logueado]) => {
  if (!logueado || !habilitado.value || !canVer.value || proveedores.value.length) return
  try { proveedores.value = (await proxy.$axios.get('laboratorio/proveedores')).data || [] } catch (e) { /* filtro vacío */ }
  consultar()
}, { immediate: true })
</script>
