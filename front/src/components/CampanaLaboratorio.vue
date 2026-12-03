<template>
  <!-- Alertas del inventario de laboratorio (solo con LAB_COMPRAS_HABILITADO y «Ver Inventario Laboratorio»). -->
  <q-btn v-if="visible" flat round dense color="primary" icon="science" aria-label="Alertas de laboratorio" @click="cargar">
    <q-badge v-if="total > 0" color="negative" floating rounded>{{ total > 99 ? '99+' : total }}</q-badge>
    <q-tooltip>Alertas de inventario de laboratorio</q-tooltip>

    <q-menu anchor="bottom right" self="top right" style="width:320px">
      <div class="row items-center q-px-md q-py-sm campana-header">
        <div class="col">
          <div class="text-subtitle2 text-weight-bold">Inventario de laboratorio</div>
          <div class="text-caption text-grey-7">Por vencer: próximos {{ DIAS }} días</div>
        </div>
        <q-spinner v-if="loading" color="primary" size="18px" />
        <q-badge v-else-if="total > 0" color="negative" rounded>{{ total }}</q-badge>
      </div>
      <q-separator />
      <q-list dense>
        <q-item v-if="!loading && total === 0">
          <q-item-section class="text-center text-grey-6 q-py-md">
            <q-icon name="check_circle" color="positive" size="32px" />
            <div class="text-caption q-mt-xs">Sin alertas</div>
          </q-item-section>
        </q-item>
        <q-item v-for="c in categorias.filter(c => cuenta(c.clave) > 0)" :key="c.clave" clickable v-ripple v-close-popup @click="ir">
          <q-item-section avatar><q-icon :name="c.icono" :color="c.color" /></q-item-section>
          <q-item-section>{{ c.titulo }}</q-item-section>
          <q-item-section side><q-badge :color="c.color" rounded>{{ cuenta(c.clave) }}</q-badge></q-item-section>
        </q-item>
      </q-list>
      <q-separator />
      <q-item clickable v-ripple v-close-popup @click="ir">
        <q-item-section class="text-primary text-weight-medium text-center">Ver alertas de laboratorio</q-item-section>
      </q-item>
    </q-menu>
  </q-btn>
</template>

<script setup>
import { computed, getCurrentInstance, onBeforeUnmount, ref, watch } from 'vue'

const { proxy } = getCurrentInstance()
const DIAS = 30
const REFRESCO_MS = 5 * 60 * 1000
const datos = ref(null)
const loading = ref(false)
let timer = null

const visible = computed(() => proxy.$store.comprasLaboratorio && proxy.$store.hasPermission('Ver Inventario Laboratorio'))
const total = computed(() => datos.value?.total || 0)
const categorias = [
  { clave: 'vencidos', titulo: 'Lotes vencidos con saldo', icono: 'event_busy', color: 'negative' },
  { clave: 'por_vencer', titulo: 'Lotes por vencer', icono: 'hourglass_bottom', color: 'orange-9' },
  { clave: 'bajo_minimo', titulo: 'Stock bajo el mínimo', icono: 'trending_down', color: 'warning' },
  { clave: 'faltantes', titulo: 'Consumos sin lote', icono: 'report', color: 'negative' },
  { clave: 'errores', titulo: 'Errores de consumo', icono: 'error', color: 'negative' },
  { clave: 'fuera_de_corte', titulo: 'Fuera del corte de apertura', icono: 'content_cut', color: 'blue-8' },
]
function cuenta (clave) { return datos.value?.secciones?.[clave]?.length || 0 }

async function cargar () {
  if (!visible.value || loading.value) return
  loading.value = true
  try {
    datos.value = (await proxy.$axios.get('laboratorio/alertas', { params: { dias: DIAS } })).data
  } catch {
    datos.value = null
  } finally {
    loading.value = false
  }
}
function ir () { proxy.$router.push('/laboratorio-alertas') }

// El interruptor llega con /me: se empieza a consultar cuando el módulo está visible.
watch(visible, (v) => {
  if (timer) clearInterval(timer)
  timer = null
  if (!v) return
  cargar()
  timer = setInterval(cargar, REFRESCO_MS)
}, { immediate: true })
onBeforeUnmount(() => { if (timer) clearInterval(timer) })
</script>

<style scoped>
.campana-header { background: #f4f7f6; }
</style>
