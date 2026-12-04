<template>
  <q-page class="q-pa-sm sol-lista">
    <!-- Cabecera y filtros en una sola línea -->
    <div class="row items-center no-wrap q-gutter-xs q-mb-xs">
      <div>
        <div class="text-subtitle1 text-weight-bold">Laboratorios creados</div>
        <div class="sol-sub text-grey-6">Solicitudes registradas para pacientes</div>
      </div>
      <q-space />
      <q-input v-model="filters.q" dense outlined clearable debounce="400" style="width:230px"
               placeholder="Código, paciente o CI" @update:model-value="recargar">
        <template #prepend><q-icon name="search" size="16px" /></template>
      </q-input>
      <q-select v-model="filters.estado" dense outlined clearable style="width:160px"
                :options="estados" label="Estado" @update:model-value="recargar" />
      <q-input v-model="filters.desde" dense outlined type="date" label="Desde" style="width:135px"
               @update:model-value="recargar" />
      <q-input v-model="filters.hasta" dense outlined type="date" label="Hasta" style="width:135px"
               @update:model-value="recargar" />
      <q-badge color="primary">{{ pagination.rowsNumber }}</q-badge>
      <q-btn v-if="canCrear" dense unelevated rounded color="positive" icon="add" label="Crear laboratorio"
             no-caps size="11px" to="/solicitudes-laboratorio/nueva" />
      <q-btn flat round dense color="primary" icon="refresh" :loading="loading" @click="recargar">
        <q-tooltip>Actualizar</q-tooltip>
      </q-btn>
    </div>

    <q-table ref="tableRef" flat bordered dense row-key="id" class="tabla-compacta"
             :rows="rows" :columns="columns" :loading="loading"
             v-model:pagination="pagination" :rows-per-page-options="[15, 25, 50, 100]"
             @request="onRequest">
      <template #body-cell-estado="props">
        <q-td :props="props">
          <q-badge :color="estadoColor(props.row.estado)">{{ props.row.estado }}</q-badge>
        </q-td>
      </template>
      <template #body-cell-codigo="props">
        <q-td :props="props">
          <q-badge outline color="primary">{{ props.row.codigo_completo }}</q-badge>
          <!-- Alguna prueba o perfil oculto en el informe (solo en pantalla). -->
          <q-badge v-if="esParcial(props.row)" color="orange-8" class="q-ml-xs">PARCIAL
            <q-tooltip>Hay pruebas o perfiles ocultos: no se imprimen en el informe</q-tooltip>
          </q-badge>
        </q-td>
      </template>
      <template #body-cell-pruebas="props">
        <q-td :props="props" class="sol-pruebas">
          <!-- Se muestran dos y el resto se cuenta, para no estirar la fila -->
          <q-badge v-for="item in pruebasDe(props.row).slice(0, 2)" :key="item.clave"
                   :color="item.perfil ? 'deep-purple-1' : 'grey-3'" :text-color="item.perfil ? 'deep-purple' : 'grey-9'" class="q-mr-xs">
            {{ item.nombre }}
          </q-badge>
          <q-badge v-if="pruebasDe(props.row).length > 2" color="grey-6">
            +{{ pruebasDe(props.row).length - 2 }}
            <q-tooltip>
              <div v-for="item in pruebasDe(props.row).slice(2)" :key="item.clave">
                {{ item.nombre }}
              </div>
            </q-tooltip>
          </q-badge>
        </q-td>
      </template>
      <template #body-cell-total="props">
        <q-td :props="props" class="text-weight-bold">Bs {{ money(props.row.total) }}</q-td>
      </template>
      <template #body-cell-opciones="props">
        <q-td :props="props" class="q-pa-xs">
          <q-btn-dropdown dense unelevated rounded color="primary" label="Opciones" no-caps size="10px">
            <q-list dense style="min-width:200px">
              <q-item clickable v-close-popup @click="verDetalle(props.row)">
                <q-item-section avatar><q-icon name="visibility" color="primary" /></q-item-section>
                <q-item-section>Ver detalle</q-item-section>
              </q-item>
              <q-item clickable v-close-popup @click="imprimir(props.row)">
                <q-item-section avatar><q-icon name="print" color="indigo" /></q-item-section>
                <q-item-section>Imprimir / reimprimir</q-item-section>
              </q-item>
              <q-item clickable v-close-popup @click="imprimirRotulo(props.row)">
                <q-item-section avatar><q-icon name="label" color="teal" /></q-item-section>
                <q-item-section>Imprimir rótulo</q-item-section>
              </q-item>
              <q-item clickable v-close-popup @click="enviarWhatsApp(props.row)">
                <q-item-section avatar><q-icon name="chat" color="positive" /></q-item-section>
                <q-item-section>
                  <q-item-label>Enviar por WhatsApp a Paciente</q-item-label>
                  <q-item-label caption>{{ props.row.paciente?.telefono || 'PACIENTE SIN TELÉFONO' }}</q-item-label>
                </q-item-section>
              </q-item>
              <!-- Siempre visible: sin médico avisa; sin celular válido pide el número para este envío. -->
              <q-item clickable v-close-popup @click="enviarWhatsAppMedico(props.row)">
                <q-item-section avatar><q-icon name="chat" color="positive" /></q-item-section>
                <q-item-section>
                  <q-item-label>Enviar por WhatsApp a Médico</q-item-label>
                  <q-item-label caption>
                    {{ !props.row.doctor ? 'SIN MÉDICO ASIGNADO' : (props.row.doctor.telefono || 'MÉDICO SIN CELULAR') }}
                  </q-item-label>
                </q-item-section>
              </q-item>
              <q-item v-if="canEditar && props.row.estado === 'CREADO'" clickable v-close-popup
                      @click="editar(props.row)">
                <q-item-section avatar><q-icon name="edit" color="primary" /></q-item-section>
                <q-item-section>Modificar</q-item-section>
              </q-item>
              <q-item v-if="canEliminar && props.row.estado === 'CREADO'" clickable v-close-popup
                      @click="eliminar(props.row)">
                <q-item-section avatar><q-icon name="delete" color="negative" /></q-item-section>
                <q-item-section><q-item-label class="text-negative">Eliminar</q-item-label></q-item-section>
              </q-item>
            </q-list>
          </q-btn-dropdown>
        </q-td>
      </template>
    </q-table>

    <!-- Celular del médico solo para este envío: no se guarda en su ficha. -->
    <q-dialog v-model="celularDialog.abierto" persistent>
      <q-card style="width:min(94vw,420px)">
        <q-card-section class="row items-center bg-positive text-white q-py-sm">
          <q-icon name="chat" class="q-mr-sm" />
          <span class="text-subtitle2 text-weight-bold">Enviar por WhatsApp a Médico</span>
          <q-space /><q-btn flat round dense icon="close" v-close-popup />
        </q-card-section>
        <q-form @submit.prevent="confirmarCelularMedico">
          <q-card-section class="q-pa-md">
            <div class="text-body2 q-mb-sm">
              El Dr(a). <b>{{ celularDialog.nombre }}</b> no tiene un celular registrado.
              Ingrese el número para este envío.
            </div>
            <q-input v-model="celularDialog.numero" label="Celular *" dense outlined autofocus
                     inputmode="tel" hint="8 dígitos, por ejemplo 71234567. No se guarda en la ficha del médico."
                     :rules="[v => !!normalizarCelularBolivia(v) || 'Ingrese un celular de 8 dígitos (Bolivia)']" />
          </q-card-section>
          <q-card-actions align="right" class="q-px-md q-pb-md">
            <q-btn flat no-caps label="Cancelar" v-close-popup />
            <q-btn type="submit" no-caps color="positive" icon="send" label="Abrir WhatsApp" />
          </q-card-actions>
        </q-form>
      </q-card>
    </q-dialog>

    <q-dialog v-model="detalleDialog">
      <q-card style="width:min(94vw,850px);max-width:850px">
        <q-card-section class="row items-center bg-primary text-white q-py-sm">
          <q-icon name="biotech" class="q-mr-sm" />
          <span class="text-subtitle2 text-weight-bold">{{ detalle?.codigo_completo }}</span>
          <q-space /><q-btn flat round dense icon="close" v-close-popup />
        </q-card-section>
        <q-card-section v-if="detalle" class="q-pa-sm">
          <div class="row q-col-gutter-xs q-mb-xs sol-datos">
            <div class="col-6 col-sm-3"><span class="text-grey-6">Paciente</span><br>{{ detalle.paciente?.nombre_completo }}</div>
            <div class="col-6 col-sm-3"><span class="text-grey-6">Doctor</span><br>{{ detalle.doctor?.nombre || 'NO ASIGNADO' }}</div>
            <div class="col-6 col-sm-3"><span class="text-grey-6">Fecha</span><br>{{ detalle.fecha_solicitud }} {{ detalle.hora_solicitud }}</div>
            <div class="col-6 col-sm-3">
              <span class="text-grey-6">Estado</span><br>
              <q-badge :color="estadoColor(detalle.estado)">{{ detalle.estado }}</q-badge>
            </div>
          </div>
          <q-list bordered separator dense>
            <!-- Perfiles: se cobran por su precio; sus exámenes figuran como incluidos -->
            <q-item v-for="perfil in detalle.laboratorio_perfiles || []" :key="'p' + perfil.id" dense class="bg-deep-purple-1">
              <q-item-section avatar><q-icon name="playlist_add_check" color="deep-purple" /></q-item-section>
              <q-item-section>
                <q-item-label class="text-weight-bold">{{ perfil.nombre }} <q-badge color="deep-purple">PERFIL</q-badge></q-item-label>
                <q-item-label caption>{{ examenesDePerfil(perfil).join(', ') }}</q-item-label>
              </q-item-section>
              <q-item-section side class="text-weight-bold">Bs {{ money(perfil.precio) }}</q-item-section>
            </q-item>
            <q-expansion-item v-for="item in detalle.laboratorio_items" :key="item.id"
                              dense dense-toggle
                              icon="biotech" :label="item.producto_nombre"
                              :caption="`${item.resultados?.length || 0} datos · ${item.solicitud_laboratorio_perfil_id ? 'Incluido en ' + nombrePerfil(item.solicitud_laboratorio_perfil_id) : 'Bs ' + money(item.precio)}`">
              <q-markup-table dense flat class="tabla-compacta">
                <tbody>
                  <tr v-for="resultado in item.resultados" :key="resultado.id">
                    <td>{{ resultado.nombre }}</td>
                    <td class="text-weight-bold">{{ resultado.valor || '—' }} {{ resultado.unidad || '' }}</td>
                    <td class="text-grey-7">
                      Ref.: <span v-if="resultado.rango_referencia" class="html-rango" v-html="resultado.rango_referencia_html" />
                      <template v-else>—</template>
                    </td>
                  </tr>
                </tbody>
              </q-markup-table>
            </q-expansion-item>
          </q-list>
        </q-card-section>
      </q-card>
    </q-dialog>
  </q-page>
</template>

<script setup>
import { computed, getCurrentInstance, ref } from 'vue'
import { nowBoliviaDateTimeInput } from '../../../addons/dateTime'
import { imprimirRotuloSolicitudLaboratorio } from '../../../addons/solicitudLaboratorioRotuloPrint'
import { imprimirSolicitudLaboratorio } from '../../../addons/solicitudLaboratorioPrint'
import { normalizarCelularBolivia, normalizarTelefono } from '../../../addons/telefono'

const { proxy } = getCurrentInstance()
const tableRef = ref(null)
const rows = ref([])
const loading = ref(false)
const detalle = ref(null)
const detalleDialog = ref(false)
const hoy = nowBoliviaDateTimeInput().slice(0, 10)
const filters = ref({ q: '', estado: null, desde: hoy, hasta: hoy })
const estados = ['CREADO', 'ATENDIENDO', 'ENVIADO_ANALITICA', 'ANALIZADO', 'FINALIZADO']
const pagination = ref({ page: 1, rowsPerPage: 25, rowsNumber: 0 })
const canCrear = computed(() => proxy.$store.hasPermission('Crear Solicitudes Laboratorio'))
const canEditar = computed(() => proxy.$store.hasPermission('Editar Solicitudes Laboratorio'))
const canEliminar = computed(() => proxy.$store.hasPermission('Eliminar Solicitudes Laboratorio'))

const columns = [
  { name: 'opciones', label: 'Opciones', field: 'id', align: 'left' },
  { name: 'codigo', label: 'Código', field: 'codigo_completo', align: 'left' },
  { name: 'fecha', label: 'Fecha', field: 'fecha_solicitud', align: 'left' },
  { name: 'paciente', label: 'Paciente', field: row => row.paciente?.nombre_completo, align: 'left' },
  { name: 'doctor', label: 'Doctor', field: row => row.doctor?.nombre || 'NO ASIGNADO', align: 'left' },
  { name: 'pruebas', label: 'Laboratorios', field: 'laboratorio_items', align: 'left' },
  { name: 'estado', label: 'Estado', field: 'estado', align: 'center' },
  { name: 'total', label: 'Total', field: 'total', align: 'right' },
]

function recargar () {
  tableRef.value?.requestServerInteraction()
}
function onRequest ({ pagination: requested }) {
  cargar(requested)
}
async function cargar (requested = pagination.value) {
  loading.value = true
  try {
    const { data } = await proxy.$axios.get('solicitudes-laboratorio', {
      params: {
        page: requested.page,
        per_page: requested.rowsPerPage,
        ...filters.value,
      },
    })
    rows.value = data.data
    pagination.value = {
      page: data.current_page,
      rowsPerPage: data.per_page,
      rowsNumber: data.total,
    }
  } catch (error) {
    proxy.$alert.error(error.response?.data?.message || 'No se pudieron cargar las solicitudes')
  } finally {
    loading.value = false
  }
}
async function verDetalle (row) {
  try {
    const { data } = await proxy.$axios.get(`solicitudes-laboratorio/${row.id}`)
    detalle.value = data
    detalleDialog.value = true
  } catch (error) {
    proxy.$alert.error(error.response?.data?.message || 'No se pudo cargar el detalle')
  }
}
function editar (row) {
  proxy.$router.push({ path: '/solicitudes-laboratorio/nueva', query: { id: row.id } })
}
function esParcial (row) {
  return (row.laboratorio_items || []).some(item => item.visible === false) ||
    (row.laboratorio_perfiles || []).some(perfil => perfil.visible === false)
}
/* Mensaje de un error de axios, también cuando la respuesta es un Blob (descarga de PDF). */
async function mensajeDeError (error) {
  const data = error.response?.data
  if (data instanceof Blob) {
    try { return JSON.parse(await data.text()).message } catch { return null }
  }
  return data?.message
}
async function imprimir (row) {
  try {
    await imprimirSolicitudLaboratorio(proxy.$axios, row.id)
  } catch (error) {
    // 422: todo oculto («No hay pruebas visibles para imprimir»): es un aviso, no un error.
    if (error.response?.status === 422) proxy.$alert.warning(error.response.data?.message || 'No hay pruebas visibles para imprimir')
    else proxy.$alert.error(error.response?.data?.message || 'No se pudo abrir la impresión')
  }
}
async function imprimirRotulo (row) {
  try {
    const { data } = await proxy.$axios.get(`solicitudes-laboratorio/${row.id}`)
    imprimirRotuloSolicitudLaboratorio(data, proxy.$imgBase)
  } catch (error) {
    proxy.$alert.error(error.response?.data?.message || 'No se pudo imprimir el rótulo')
  }
}
async function enviarWhatsApp (row) {
  const telefono = normalizarTelefono(row.paciente?.telefono)
  if (!telefono) {
    proxy.$alert.error('El paciente no tiene un número de teléfono válido')
    return
  }

  const ventanaWhatsApp = window.open('', '_blank')
  try {
    const response = await proxy.$axios.get(`solicitudes-laboratorio/${row.id}/pdf`, { responseType: 'blob' })
    const archivo = new Blob([response.data], { type: 'application/pdf' })
    const urlArchivo = URL.createObjectURL(archivo)
    const enlace = document.createElement('a')
    enlace.href = urlArchivo
    enlace.download = `laboratorio_${row.codigo_solicitud}.pdf`
    enlace.click()

    const mensaje = [
      `Clínica URME - Laboratorio Clínico`,
      `Paciente: ${row.paciente?.nombre_completo || ''}`,
      `Informe: ${row.codigo_completo}`,
      // Solo si la solicitud tiene perfiles: sin perfiles el mensaje queda igual.
      ...((row.laboratorio_perfiles || []).length ? [`Perfiles: ${row.laboratorio_perfiles.map(perfil => perfil.nombre).join(', ')}`] : []),
      `Adjuntamos su informe de laboratorio en formato PDF.`,
    ].join('\n')
    const whatsappUrl = `https://wa.me/${telefono}?text=${encodeURIComponent(mensaje)}`
    if (ventanaWhatsApp) ventanaWhatsApp.location.href = whatsappUrl
    else window.open(whatsappUrl, '_blank')

    setTimeout(() => URL.revokeObjectURL(urlArchivo), 60000)
    proxy.$alert.success('PDF descargado y chat de WhatsApp abierto')
    // Registro en la auditoría de la solicitud («envío iniciado»): no cambia el envío.
    registrarEnvio(row, 'PACIENTE', telefono, false)
      .catch(() => proxy.$alert.warning('El envío se abrió, pero no se pudo registrar en la auditoría'))
  } catch (error) {
    ventanaWhatsApp?.close()
    const mensaje = await mensajeDeError(error)
    if (error.response?.status === 422) proxy.$alert.warning(mensaje || 'No hay pruebas visibles para imprimir')
    else proxy.$alert.error(mensaje || 'No se pudo preparar el envío por WhatsApp')
  }
}

/** Registra el envío en la auditoría y devuelve el enlace de verificación y el celular del laboratorio. */
async function registrarEnvio (row, destinatario, telefono, numeroManual) {
  const { data } = await proxy.$axios.post(`solicitudes-laboratorio/${row.id}/whatsapp`, {
    destinatario, telefono, numero_manual: numeroManual,
  })
  return data
}

function fechaDMY (fecha) {
  const [anio, mes, dia] = String(fecha || '').slice(0, 10).split('-')
  return dia ? `${dia}/${mes}/${anio}` : '—'
}

// ── Enviar por WhatsApp a médico ──────────────────────────────────
const celularDialog = ref({ abierto: false, row: null, nombre: '', numero: '' })

function enviarWhatsAppMedico (row) {
  const doctor = row.doctor
  if (!doctor || String(doctor.nombre || '').trim().toUpperCase() === 'NO ASIGNADO') {
    proxy.$alert.warning('Esta solicitud no tiene médico asignado: no hay nombre ni número de celular para enviar el resultado.')
    return
  }
  const celular = normalizarCelularBolivia(doctor.telefono)
  if (celular) {
    abrirWhatsAppMedico(row, celular, false)
    return
  }
  celularDialog.value = { abierto: true, row, nombre: doctor.nombre, numero: '' }
}

function confirmarCelularMedico () {
  const celular = normalizarCelularBolivia(celularDialog.value.numero)
  if (!celular) {
    proxy.$alert.error('Ingrese un celular de 8 dígitos (Bolivia)')
    return
  }
  const row = celularDialog.value.row
  celularDialog.value.abierto = false
  abrirWhatsAppMedico(row, celular, true)
}

/** Registra el envío y abre wa.me con el mensaje para el médico (enlace de verificación del informe). */
async function abrirWhatsAppMedico (row, celular, numeroManual) {
  // Se abre la pestaña antes de esperar al servidor, para que el navegador no la bloquee.
  const ventanaWhatsApp = window.open('', '_blank')
  try {
    const { enlace, laboratorio_celular: celularLaboratorio, nombre_saludo: nombreSaludo } = await registrarEnvio(row, 'MEDICO', celular, numeroManual)
    const mensaje = mensajeMedico(row, enlace, celularLaboratorio, nombreSaludo)
    const whatsappUrl = `https://wa.me/${celular}?text=${encodeURIComponent(mensaje)}`
    if (ventanaWhatsApp) ventanaWhatsApp.location.href = whatsappUrl
    else window.open(whatsappUrl, '_blank')
    proxy.$alert.success('Chat de WhatsApp abierto con el médico')
  } catch (error) {
    ventanaWhatsApp?.close()
    proxy.$alert.error(error.response?.data?.message || 'No se pudo preparar el envío por WhatsApp')
  }
}

/* nombreSaludo: el nombre sin «DR.», «DRA.», «DOCTOR»… (lo arma el backend; la ficha no cambia). */
function mensajeMedico (row, enlace, celularLaboratorio, nombreSaludo) {
  return [
    `Estimado(a) Dr(a). ${nombreSaludo || row.doctor?.nombre || ''}:`,
    '',
    'Le saludamos del Laboratorio de Diagnóstico Clínico URME. Ponemos a su disposición los resultados de laboratorio de su paciente:',
    '',
    `Paciente: ${row.paciente?.nombre_completo || ''}`,
    `Código: ${row.codigo_completo}`,
    `Fecha de solicitud: ${fechaDMY(row.fecha_solicitud)}`,
    '',
    'Puede consultar el informe aquí:',
    enlace,
    '',
    'Ante cualquier consulta, estamos a su disposición.',
    celularLaboratorio ? `Laboratorio URME · ${celularLaboratorio}` : 'Laboratorio URME',
  ].join('\n')
}
function eliminar (row) {
  proxy.$alert.dialog(`¿Eliminar la solicitud ${row.codigo_completo}?`).onOk(async () => {
    try {
      await proxy.$axios.delete(`solicitudes-laboratorio/${row.id}`)
      proxy.$alert.success('Solicitud eliminada')
      recargar()
    } catch (error) {
      proxy.$alert.error(error.response?.data?.message || 'No se pudo eliminar')
    }
  })
}
/* Chips del listado: primero los perfiles, después los exámenes sueltos. */
function pruebasDe (row) {
  return [
    ...(row.laboratorio_perfiles || []).map(perfil => ({ clave: 'p' + perfil.id, nombre: perfil.nombre, perfil: true })),
    ...(row.laboratorio_items || []).filter(item => !item.solicitud_laboratorio_perfil_id)
      .map(item => ({ clave: 'e' + item.id, nombre: item.producto_nombre, perfil: false })),
  ]
}
function nombrePerfil (perfilId) {
  return (detalle.value?.laboratorio_perfiles || []).find(perfil => perfil.id === perfilId)?.nombre || 'un perfil'
}
function examenesDePerfil (perfil) {
  return (detalle.value?.laboratorio_items || []).filter(item => item.solicitud_laboratorio_perfil_id === perfil.id)
    .map(item => item.producto_nombre)
}
function money (value) {
  return Number(value || 0).toFixed(2)
}
function estadoColor (estado) {
  return { CREADO: 'grey-7', ATENDIENDO: 'orange', ENVIADO_ANALITICA: 'indigo', ANALIZADO: 'blue', FINALIZADO: 'positive' }[estado] || 'grey'
}

cargar()
</script>

<style scoped>
.sol-sub {
  font-size: 10px;
  line-height: 1.3;
}
.sol-datos {
  font-size: 11px;
  line-height: 1.4;
}
.sol-pruebas {
  max-width: 320px;
  white-space: normal;
}

.tabla-compacta :deep(th),
.tabla-compacta :deep(td) {
  font-size: 11px;
  padding: 2px 8px;
}

.sol-lista :deep(.q-field--dense:not(.q-textarea) .q-field__control),
.sol-lista :deep(.q-field--dense:not(.q-textarea) .q-field__marginal) {
  height: 30px;
  min-height: 30px;
}
.sol-lista :deep(.q-field--dense .q-field__native),
.sol-lista :deep(.q-field--dense .q-field__input),
.sol-lista :deep(.q-field--dense .q-field__label) {
  font-size: 11px;
}
.sol-lista :deep(.q-field__bottom) {
  min-height: 14px;
  padding-top: 2px;
  font-size: 10px;
}
</style>
