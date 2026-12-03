# Pendientes

Temas abiertos que dependen de una revisión o una decisión, y los ya resueltos.
Regla para todos: **los datos de producción no se corrigen por migración**; se
revisan y, si corresponde, se corrigen desde la pantalla.

## Abiertos

| Pendiente | Gravedad | Decide |
|---|---|---|
| [Venta pagada sin vínculo con la solicitud de laboratorio](#venta-pagada-sin-vínculo-con-la-solicitud-de-laboratorio) | Alta | Desarrollo y laboratorio |
| [Perfiles de exámenes como cargo de internación](#perfiles-de-exámenes-como-cargo-de-internación) | Baja | Laboratorio y administración |
| [Movimientos de caja con la hora corrida](#movimientos-de-caja-con-la-hora-corrida-en-producción) | Alta | Administración, caso por caso |
| [Categoría para gastos generales](#categoría-para-gastos-generales) | Media | Administración |
| [Comprobantes impresos](#comprobantes-impresos-frontsrcaddonsprintjs) | Baja | Desarrollo |
| [Catálogo de electrolitos y calcio iónico](#catálogo-de-electrolitos-sin-rango-método-ni-muestra-y-unidad-del-calcio-iónico) | Media | Bioquímico |
| [Gasometría 778](#gasometría-778-su-nombre-promete-parámetros-que-no-tiene) | Media | Bioquímico |
| [Fecha por defecto en UTC en "Crear laboratorio"](#fecha-por-defecto-en-utc-en-crear-laboratorio) | Media | Decidido: se mantiene por ahora |
| [Unidad escrita a mano en reactivos](#unidad-escrita-a-mano-en-reactivos-que-no-se-aplica) | Baja | Desarrollo y laboratorio |
| [Reactivos vinculados a productos dados de baja](#reactivos-vinculados-a-productos-dados-de-baja-r-001-r-006-y-r-009) | Baja | Responsable de reactivos, desde la pantalla |
| [Vínculos de reactivos que se recrean al editar](#vínculos-de-reactivos-que-se-borran-y-recrean-al-editar) | Baja | Desarrollo |
| [Desplegar el cierre de caja con arqueo de efectivo](#desplegar-el-cierre-de-caja-con-arqueo-de-efectivo) | Alta | Administración y desarrollo |
| [Título del perfil al partirse un área posterior](#título-del-perfil-al-partirse-un-área-posterior-limitación-de-dompdf) | Baja | Laboratorio, si algún día se pide |
| [Tests que fallan por causas previas](#tests-que-fallan-por-causas-previas) | Media | Desarrollo |
| [Datos de prueba en `urme_prueba`](#limpieza-de-los-datos-de-prueba-de-urme_prueba) | Baja | Desarrollo |
| [Regularizar faltantes de laboratorio](#regularizar-faltantes-de-laboratorio) | Media | Laboratorio, después de unas semanas de uso |

### Venta pagada sin vínculo con la solicitud de laboratorio

- **Origen:** diagnóstico de perfiles de exámenes (2026-11-10), en
  [`ANALISIS_PERFILES_FASE0.md`](ANALISIS_PERFILES_FASE0.md), §2 y §9. Queda
  **fuera** del proyecto de perfiles y se trata como un proyecto propio.
- **Gravedad:** alta. En la base, la venta y la solicitud no están relacionadas:
  `solicitudes` no tiene `venta_id` ni existe ninguna otra relación entre ambas.
  "Cargar venta pagada" (`nueva.vue`, `aplicarVentaLaboratorio`) solo rellena el
  formulario con el paciente, el doctor y los exámenes. Por eso:
  1. **La misma venta pagada se puede cargar varias veces** y generar varias
     solicitudes: nada la marca como usada.
  2. **Anular la venta no afecta a la solicitud:** sigue vigente, se imprime y
     cuenta en el kardex de reactivos. Eliminar la solicitud tampoco afecta a la
     venta.
  3. **El precio se toma del catálogo, no del cobrado:** la solicitud guarda
     `productos.precio` vigente, y lo recopia en cada edición, aunque el cajero
     haya cobrado otro precio en la venta.
- **Decide:** desarrollo, con el laboratorio. Las opciones van desde
  `solicitudes.venta_id` (o una tabla de enlace) con aviso si la venta ya se usó,
  hasta qué hacer con la solicitud al anular la venta.

### Perfiles de exámenes como cargo de internación

- **Origen:** Fase 2 de perfiles de exámenes (2026-11-11), decisión P2 de
  [`ANALISIS_PERFILES_FASE0.md`](ANALISIS_PERFILES_FASE0.md).
- **Gravedad:** baja. Un perfil (p. ej. IONOGRAMA) **no se puede cargar a una
  internación**: el selector de cargos no lo ofrece y
  `POST /internaciones/{id}/items` lo rechaza con 422. Hay que cargar sus
  exámenes por separado, cada uno con su precio suelto.
- **Por qué:** al cobrar la internación, sus cargos pasan a la venta sin
  `producto_id`, y esa venta no se puede cargar en "Crear laboratorio": el perfil
  no se expandiría en ninguna solicitud.
- **Decide:** laboratorio y administración: si los perfiles deben poder cargarse
  a una internación (con su precio) y cómo llegarían a la solicitud. Depende del
  vínculo venta–solicitud (pendiente de arriba).

### Movimientos de caja con la hora corrida en producción

Hasta el commit `e4dccfb` (2026-11-04), editar un movimiento de caja desde la
pantalla guardaba la fecha 4 horas más tarde: el formulario tomaba la hora UTC
que manda la API como si fuera hora de Bolivia. Cada edición sumaba otras 4
horas, y los movimientos de la noche podían pasar al día siguiente (y salir del
cierre o del reporte de ese día).

Qué hacer, después del despliegue:

1. Ejecutar en producción la consulta de **solo lectura**
   [`back/scripts/consulta_hora.sql`](../back/scripts/consulta_hora.sql) (en
   phpMyAdmin o en el cliente `mysql`). Lista los movimientos cuya `fecha_hora`
   cambió al editarse exactamente +4 h (o un múltiplo), con id, caja, tipo,
   fecha original, fecha después de la edición, fecha actual, usuario y fecha de
   la edición.
2. La administración revisa **caso por caso** y, si la fecha está mal, la corrige
   desde la pantalla de la caja (Editar → Fecha y hora). Con la corrección ya
   desplegada, esa edición guarda la hora elegida.
3. Ojo: si alguien corrió una fecha a propósito exactamente 4 horas, también
   aparece en la lista. Por eso la revisión es manual.

**Nunca por migración** ni con `UPDATE` directo en la base.

### Categoría para gastos generales

Las categorías de gasto (Ventas y cajas) son los tipos de producto: Laboratorio,
Farmacia, Servicios médicos, Hospitalización e Imagenología. Ninguna sirve para
gastos generales como administración, limpieza o refrigerios.

La administración debe decidir si crea una desde la pantalla de tipos de
producto. **No se crea por migración.** Tenga en cuenta que esa categoría
también aparecerá entre las categorías de productos.

### Comprobantes impresos (`front/src/addons/*Print.js`)

Se revisaron todos tras corregir los de caja y compras. **Ninguno más imprime
fechas de la API recortadas como texto en UTC.** Una sola observación, menor:

- `seguroPrint.js:61`: la línea "Generado: …" usa `new Date().toLocaleString('es-BO')`,
  es decir, la zona horaria del equipo que imprime y no America/La_Paz. Es
  correcta mientras los equipos estén en hora de Bolivia. Sus demás fechas
  (`entrega_informe`, `respuesta_auditoria`, `fecha_facturacion`,
  `fecha_cancelacion`) son columnas `date` que llegan como `AAAA-MM-DD` y se
  imprimen bien.

### Catálogo de electrolitos sin rango, método ni muestra, y unidad del calcio iónico

- **Origen:** revisión del catálogo de laboratorio (2026-10-22).
- **Gravedad:** media. Sodio, potasio, cloro, calcio iónico, calcio total,
  magnesio y fósforo salen en el informe con «-» en valores de referencia,
  método y muestra. El calcio iónico está en mg/dL, igual que el total, y no
  tiene rango propio.
- **Decide:** el bioquímico, desde **Laboratorio → Catálogo de pruebas**.
- **Detalle:** [`PENDIENTES_CATALOGO_LABORATORIO.md`](PENDIENTES_CATALOGO_LABORATORIO.md),
  puntos 1 (electrolitos) y 3 (calcio total y calcio iónico).

### Gasometría 778: su nombre promete parámetros que no tiene

- **Origen:** revisión del catálogo de laboratorio (2026-10-22).
- **Gravedad:** media. El producto 778, «GASOMETRIA ARTERIAL CON NA, K, HTO,
  HEMOGLOBINA», solo tiene pH, pCO2, pO2, bicarbonato, exceso de base,
  saturación de oxígeno y lactato: no tiene sodio, potasio, hematocrito ni
  hemoglobina. Además escribe los rangos con punto decimal (`7.35-7.45`).
- **Decide:** el bioquímico: agregar los parámetros que faltan o corregir el
  nombre, desde el catálogo de pruebas.
- **Detalle:** [`PENDIENTES_CATALOGO_LABORATORIO.md`](PENDIENTES_CATALOGO_LABORATORIO.md),
  punto 6.

### Fecha por defecto en UTC en "Crear laboratorio"

- **Origen:** tarea del código laboratorio (2026-11-02).
- **Gravedad:** media. `nueva.vue` toma la fecha por defecto con
  `toISOString()`, que está en UTC: después de las 20:00 (hora de Bolivia)
  propone la fecha del día siguiente. Se puede corregir a mano en el formulario.
- **Decisión:** se **mantiene así por ahora**, por pedido del equipo. Si se
  corrige, puede reutilizar `nowBoliviaDateTimeInput()` de `addons/dateTime.js`.

### Unidad escrita a mano en reactivos que no se aplica

- **Origen:** tarea de unidades de reactivos (2026-11-03).
- **Gravedad:** baja. En «Nuevo reactivo» o al editar, el campo Unidad permite
  escribir (`use-input`), pero al confirmar con Enter o Tab el campo se queda con
  la opción resaltada, no con el texto escrito: escribir `XYZ` deja `ML`. Solo
  se pueden usar las unidades de la lista, que desde el merge de
  `reactivos-unidades` en `master` (`1484a76`) incluye µL, DETERMINACIÓN y TACO.
- **Decide:** desarrollo, junto con el laboratorio: si debe admitir unidades
  libres, o quitar la escritura y dejar solo la lista.

### Reactivos vinculados a productos dados de baja (R-001, R-006 y R-009)

- **Origen:** R-001, en la tarea de unidades de reactivos (2026-11-03); R-006 y
  R-009, en el diagnóstico de perfiles (2026-11-10).
- **Gravedad:** baja (es un dato). En la copia local, tres reactivos están
  vinculados a productos dados de baja el 2026-10-21. En el listado de
  reactivos, el chip del servicio sale sin nombre.
  - R-001 «REACTIVO DE GLUCOSA» → 286 «GLUCOSA 20% 500 ML».
  - R-006 → 157 «CORTYPIREN GOTAS».
  - R-009 → 74 «BOLSA DE ORINA NIPRO».
- **Confirmar en producción** con la consulta 11 (solo lectura) de
  [`back/scripts/consulta_perfiles_fase0.sql`](../back/scripts/consulta_perfiles_fase0.sql).
- **Decide:** el responsable de reactivos, **desde la pantalla de Reactivos**:
  vincular cada uno al servicio de laboratorio correcto o quitar el vínculo. No
  se corrige por código ni por migración.
- **Con el consumo automático (compras de laboratorio, 2026-12-02):**
  - Los tres son vínculos de examen con **productos de farmacia**: como las
    solicitudes no llevan esos productos, **nunca descuentan** el reactivo.
  - `back/scripts/cantidades_reactivos.sql` los marca como «NO ES
    LABORATORIO»; en `back`, el de R-009 también figura con «CANTIDAD 1».
  - El bioquímico debe corregirlos en el **paso 2** de «Encender compras de
    laboratorio» ([`DESPLIEGUE_PRODUCCION.md`](DESPLIEGUE_PRODUCCION.md)), al
    revisar la cantidad por prueba: vincular el examen correcto con su
    cantidad, o quitar el vínculo.

### Vínculos de reactivos que se borran y recrean al editar

- **Origen:** tarea de unidades de reactivos (2026-11-03).
- **Gravedad:** baja. Al guardar un reactivo, `ReactivoController@update` borra
  (soft delete) todos sus vínculos con servicios y los crea de nuevo, aunque no
  cambien. No se pierde información, pero cada edición deja filas borradas y
  registros de auditoría que no corresponden a cambios reales.
- **Decide:** desarrollo: sincronizar solo los vínculos que cambian.

### Desplegar el cierre de caja con arqueo de efectivo

- **Origen:** implementación del 2026-11-18
  ([`ANALISIS_CIERRES_CAJA.md`](ANALISIS_CIERRES_CAJA.md) §8 y §9).
- **Gravedad:** alta. El código nuevo necesita sus migraciones: sin
  `2026_11_18_000100` y `000200`, cerrar caja, anular y cobrar internaciones
  fallan. Además, `master` ya necesita las 3 migraciones de ventas del merge
  `d076126` (`2026_11_11_000300` y las dos `000400`): sin ellas, vender falla.
- **Pasos:** ver el anexo «Cierre de caja» de
  [`DESPLIEGUE_PRODUCCION.md`](DESPLIEGUE_PRODUCCION.md).
  1. Avisar a cajeros y supervisores antes: la diferencia pasa a ser solo de
     efectivo.
  2. Dar el permiso «Anular Ventas Caja Cerrada» a quien corresponda.
  3. En la base local `back`: aplicar las 3 migraciones de `2026_11_18`. Las de
     ventas ya se aplicaron el 2026-11-17. En `urme_prueba` ya están las 6.
- **`pacientes.user_id`** (decidido el 2026-11-18, opción 2): la migración
  `2026_11_11_000500` quedó **solo de esquema**. Se quitó el relleno desde la
  auditoría, así que los pacientes anteriores quedan sin «Registrado por» y los
  nuevos lo guardan. El código ya la necesita para crear pacientes. Aplicada en
  `back` y `urme_prueba` sin cambiar ningún paciente. En producción va con las
  de ventas, en el requisito previo del anexo.
- **Decide:** administración (aviso y permisos); desarrollo (despliegue).

### Título del perfil al partirse un área posterior (limitación de dompdf)

- **Origen:** informe de laboratorio agrupado por área (commit `d67d603`,
  2026-11-14).
- **Gravedad:** baja. Limitación conocida, aceptada. En el PDF, cada área de un
  perfil es una tabla cuyo encabezado (nombre del área y títulos de columna) se
  repite si el área sigue en la página siguiente. El **título del perfil** va solo
  en el encabezado de su **primera** área: si se parte la primera área, el título
  se repite; si se parte una área posterior del mismo perfil, la continuación
  muestra el área y las columnas, pero no el título del perfil.
- **Por qué no se resolvió:** dompdf no permite una fila de encabezado que salga
  solo en las páginas de continuación. La única vía, anidar las tablas de área
  dentro de una tabla del perfil, no es fiable: dompdf no parte una tabla
  anidada en una celda. En la prueba, un área de 45 filas saltó entera de página,
  invadió el pie y **perdió 2 de 70 filas**.
- **Alternativa si algún día se pide:** imprimir el nombre del perfil sobre
  **cada** área del perfil (también en la primera página), por ejemplo como una
  línea chica encima del nombre del área. Es fiable, pero cambia el diseño
  aprobado.
- **Decide:** laboratorio, si lo pide.

### Tests que fallan por causas previas

- **Origen:** estado conocido de la suite (`CLAUDE.md`), revisado el 2026-11-11.
- **Gravedad:** media: hoy la suite no sirve como red de seguridad.
- **Estado en `master`:** `php artisan test` → **8 de 51 fallan** (pasan 43,
  entre ellos los 6 de `ReactivoUnidadTest` y los 33 de perfiles).
  - `ReactivoKardexTest` (2): llaman a `ReactivoKardex::datos()` con 2
    argumentos y la firma ahora pide 3.
  - `EditarLotesFarmaciaTest` (4) y `LaboratorioDescripcionHtmlTest` (2): corren
    todas las migraciones sobre SQLite, es decir, una instalación desde cero, y
    tropiezan con **tres obstáculos seguidos** (probado el 2026-11-11):
    1. «no such table: tipo_producto_padres»: el hook `saving` de
       `TipoProducto` corre en migraciones anteriores a esa tabla. La corrección
       existe en `stash@{0}` (22-10-2026): no ejecutar el hook mientras no exista
       la columna `tipo_producto_padre_id`. **No se aplicó**, porque por sí sola
       no corrige ningún test. El diff completo del stash quedó guardado en
       [`stash_2026-10-22_ajustes_informe.patch`](stash_2026-10-22_ajustes_informe.patch)
       (el cambio está en `back/app/Models/TipoProducto.php`), para no depender
       del stash cuando se descarte.
    2. «no such table: producto_perfil_items»: el hook `deleting` de `Producto`
       (perfiles, Fase 1) consulta esa tabla cuando migraciones antiguas dan de
       baja productos con Eloquent. Se corrige igual, con
       `Schema::hasTable('producto_perfil_items')`. No afecta a producción, donde
       esas migraciones ya corrieron.
    3. «Inventario farmacia: no se encontró el producto KETOROLACO 60MG…»:
       desde que se neutralizó `2026_09_28_000100_reiniciar_inventario_oficial_farmacia`,
       `2026_10_06_000100_actualizar_inventario_farmacia_con_precios` espera los
       productos que creaba esa migración.

    Con 1 y 2 corregidos, los 6 tests siguen fallando por 3. Hay que resolver
    los tres juntos, o hacer que esos tests no ejecuten las migraciones de datos.
- **Decide:** desarrollo.

### Limpieza de los datos de prueba de `urme_prueba`

- **Origen:** verificaciones de las tareas del 2026-11-02 al 2026-11-04.
- **Gravedad:** baja. Solo afecta a la base de pruebas, no a `back` ni a producción.
- **Qué quedó:**
  - solicitudes 41 a 50 (incluidas `LAB-PRUEBA-*` y `LAB-ROTULO-*`), pacientes
    11 a 14 y doctores 1 a 3 (todos con «PRUEBA» en el nombre); el paciente 12
    tiene un teléfono ficticio;
  - reactivos 11 a 16 (`P-*`) y la edición de R-001;
  - la venta pagada #1 de prueba, los gastos de Ventas 2 a 6 y los movimientos
    de caja 1 a 14;
  - la categoría borrada «PRUEBA GASTO BORRADA» (#6) y su subcategoría #52;
  - las migraciones de categoría de gasto aplicadas solo en `urme_prueba`;
  - los tokens de prueba ya están revocados.
- **Decide:** desarrollo. Lo más limpio es volver a copiar `urme_prueba` desde un
  respaldo de `back` en lugar de borrar fila por fila.

### Regularizar faltantes de laboratorio

- **Origen:** compras e inventario de laboratorio, Fases 4 a 6 (2026-12-02), en
  [`ANALISIS_COMPRAS_LABORATORIO.md`](ANALISIS_COMPRAS_LABORATORIO.md) §8,
  «Riesgos y puntos abiertos».
- **Qué pasa hoy:** si una solicitud consume un reactivo sin stock, lo que falta
  queda como **consumo sin lote**. La solicitud se guarda igual, pero el stock
  queda negativo y aparece la alerta «Consumos sin lote». Ese faltante queda
  registrado aunque después entre una compra: no se asigna solo a un lote, así
  que el stock negativo y la alerta siguen.
- **Gravedad:** media. No afecta a las solicitudes ni a farmacia, pero el stock
  del reactivo y su alerta no se corrigen solos.
- **Opciones:**
  1. **Asignarlos a la siguiente compra:** al registrar una compra del reactivo,
     los faltantes pendientes se descuentan de ese lote nuevo.
  2. **Acción manual con motivo:** el responsable regulariza cada faltante desde
     las alertas (lo asigna a un lote o lo da por cerrado), y queda registrado
     quién lo hizo, cuándo y por qué.
- **Decide:** el laboratorio, **después de unas semanas de uso**, viendo
  cuántos faltantes aparecen y por qué (apertura incompleta, compras sin
  cargar, cantidades por prueba mal configuradas).

## Resueltos

- **Test de venta del perfil y `tipo_paciente`** (commit `42da05a`, 2026-11-14):
  desde el merge `d076126`, `POST /ventas` exige `tipo_paciente`, y
  `PerfilSolicitudTest` («vende el perfil como una línea…») fallaba porque no lo
  enviaba y su esquema SQLite de `ventas` no tenía las columnas nuevas. Era el
  test el desactualizado, no el código: la pantalla de venta siempre envía el
  tipo. La suite volvió a 43 de 51 con los 8 fallos conocidos.

- **Azules oscurecidos del informe** (commit `5ed09e1`, 2026-11-11): rehechos a
  mano desde `stash@{0}` (sin aplicarlo):
  - `#0B3D91` en el título del informe, los encabezados de tabla, el nombre de la firma y el título de los perfiles;
  - `#0E4BB6` en el código, el CODELAB y el slogan;
  - `#1D69EE` en el borde del encabezado;
  - `#0F54CC` en los bordes de tabla.

  Los tamaños del stash ya estaban en `master`. Del stash solo queda sin aplicar
  el cambio de `TipoProducto` (ver «Tests que fallan por causas previas»).

- **Perfiles: acceso por URL directa con el interruptor apagado** (Fase 2,
  2026-11-11): `laboratorio/[id].vue` muestra «Este producto es un perfil de
  exámenes y los perfiles están deshabilitados» y oculta «Nuevo dato» y la
  configuración.
- **Perfiles: Farmacia → productos no los filtraba** (Fase 2, 2026-11-11):
  `GET /farmacia/datos` y las exportaciones de productos (PDF y Excel) excluyen
  siempre los perfiles; se administran solo en el catálogo de laboratorio.

- **Hora al editar movimientos de caja** (commit `e4dccfb`, 2026-11-04): el
  formulario convierte la fecha de UTC a hora de Bolivia y, si no se cambia, no
  la reenvía (el backend conserva la original con sus segundos). Los datos que
  ya quedaron corridos se revisan con el punto "Movimientos de caja con la hora
  corrida en producción".
- **Hora de los comprobantes de caja y de compras** (commit `4711d66`,
  2026-11-04): `cajaMovimientoPrint.js` y `compraPrint.js` imprimen la fecha y
  hora de Bolivia.
