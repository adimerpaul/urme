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
      <div class="row items-center q-mb-md">
        <div>
          <div class="text-h5 text-weight-bold">Alertas de inventario de laboratorio</div>
          <div class="text-body2 text-grey-6">Vencimientos, stock mínimo, faltantes, errores de consumo y solicitudes fuera de corte</div>
        </div>
        <q-space />
        <q-input v-model.number="dias" type="number" min="1" max="365" dense outlined label="Días para «por vencer»" style="width:170px" class="q-mr-sm"
                 @update:model-value="cargar" />
        <q-btn flat round icon="refresh" color="primary" :loading="cargando" @click="cargar" />
      </div>

      <div v-for="s in secciones" :key="s.clave" class="q-mb-md">
        <div class="row items-center q-mb-xs">
          <q-icon :name="s.icono" :color="s.color" size="20px" class="q-mr-xs" />
          <span class="text-subtitle2 text-weight-bold">{{ s.titulo }}</span>
          <q-badge :color="filas(s).length ? s.color : 'grey-5'" class="q-ml-sm" rounded>{{ filas(s).length }}</q-badge>
          <span class="text-caption text-grey-6 q-ml-sm">{{ s.ayuda }}</span>
        </div>
        <q-markup-table v-if="filas(s).length" dense flat bordered separator="horizontal" class="tabla-alertas">
          <thead><tr class="bg-grey-1 text-grey-7 text-uppercase"><th v-for="c in s.columnas" :key="c[0]" :class="c[2] ? 'text-right' : 'text-left'">{{ c[1] }}</th></tr></thead>
          <tbody>
            <tr v-for="(f, i) in filas(s)" :key="i">
              <td v-for="c in s.columnas" :key="c[0]" :class="[c[2] ? 'text-right' : '', c[2] && Number(f[c[0]]) < 0 ? 'text-negative text-weight-bold' : '']">
                {{ c[2] ? num(f[c[0]]) : (f[c[0]] ?? '—') }}
              </td>
            </tr>
          </tbody>
        </q-markup-table>
        <div v-else class="text-caption text-positive q-ml-lg">Sin alertas</div>
      </div>
    </template>
  </q-page>
</template>

<script setup>
import { ref, computed, watch, getCurrentInstance } from 'vue'

const { proxy } = getCurrentInstance()
const habilitado = computed(() => proxy.$store.comprasLaboratorio)
const canVer = computed(() => proxy.$store.hasPermission('Ver Inventario Laboratorio'))
const dias = ref(30)
const datos = ref(null)
const cargando = ref(false)
function num (v) { return Number(v || 0).toLocaleString('es-BO', { maximumFractionDigits: 4 }) }
function filas (s) { return datos.value?.secciones?.[s.clave] || [] }

// [campo, etiqueta, numérico]
const secciones = [
  { clave: 'vencidos', titulo: 'Lotes vencidos con saldo', icono: 'event_busy', color: 'negative', ayuda: 'Corresponde darlos de baja.',
    columnas: [['reactivo', 'Reactivo / insumo'], ['lote', 'Lote'], ['fecha_vencimiento', 'Venció'], ['saldo', 'Saldo', true], ['lab_compra_id', 'Compra']] },
  { clave: 'por_vencer', titulo: 'Lotes por vencer', icono: 'hourglass_bottom', color: 'orange-9', ayuda: 'Con saldo, dentro de los días indicados.',
    columnas: [['reactivo', 'Reactivo / insumo'], ['lote', 'Lote'], ['fecha_vencimiento', 'Vence'], ['dias', 'Días', true], ['saldo', 'Saldo', true]] },
  { clave: 'bajo_minimo', titulo: 'Stock en o bajo el mínimo', icono: 'trending_down', color: 'warning', ayuda: 'Stock calculado; negativo si hay faltantes.',
    columnas: [['reactivo', 'Reactivo / insumo'], ['tipo', 'Tipo'], ['unidad', 'Unidad'], ['stock', 'Stock', true], ['stock_minimo', 'Mínimo', true]] },
  { clave: 'faltantes', titulo: 'Consumos sin lote (faltantes)', icono: 'report', color: 'negative', ayuda: 'Se consumió sin stock registrado: revise compras o la apertura.',
    columnas: [['reactivo', 'Reactivo'], ['unidad', 'Unidad'], ['cantidad', 'Faltante', true], ['consumos', 'Consumos', true], ['ultimo', 'Último']] },
  { clave: 'errores', titulo: 'Errores del consumo automático', icono: 'error', color: 'negative', ayuda: 'Se resuelven al volver a guardar la solicitud sin error.',
    columnas: [['fecha', 'Fecha'], ['codigo_solicitud', 'Solicitud'], ['operacion', 'Operación'], ['usuario', 'Usuario'], ['mensaje', 'Mensaje']] },
  { clave: 'fuera_de_corte', titulo: 'Solicitudes que no consumieron por el corte de apertura', icono: 'content_cut', color: 'blue-8',
    ayuda: 'Registradas después de la apertura pero con fecha anterior (para control).',
    columnas: [['codigo_solicitud', 'Solicitud'], ['fecha_solicitud', 'Fecha de la solicitud'], ['registrada', 'Registrada'], ['examen', 'Examen'], ['reactivo', 'Reactivo'], ['apertura', 'Apertura']] },
]

async function cargar () {
  cargando.value = true
  try {
    datos.value = (await proxy.$axios.get('laboratorio/alertas', { params: { dias: dias.value || 30 } })).data
  } catch (e) {
    proxy.$alert.error(e.response?.data?.message || 'No se pudieron cargar las alertas')
  } finally {
    cargando.value = false
  }
}
watch(() => [proxy.$store.isLogged, habilitado.value], ([logueado]) => { if (logueado && habilitado.value && canVer.value) cargar() }, { immediate: true })
</script>

<style scoped>
.tabla-alertas :deep(th), .tabla-alertas :deep(td) { font-size: 11px; padding: 3px 8px; }
</style>
