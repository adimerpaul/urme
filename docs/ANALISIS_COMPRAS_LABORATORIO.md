# Diagnóstico: compras de laboratorio a partir del proceso de farmacia

Fecha: 2026-11-30. **Solo lectura**: no se modificó código ni datos. Los conteos
(§3) son SELECT sobre `back` y `urme_prueba`; producción no se consultó.
Objetivo: que la unidad de laboratorio haga sus propias compras «con las mismas
opciones que farmacia», sin cambiar nada de farmacia.

## Resumen

1. **La compra de farmacia no toca la caja.** `tipo_pago` es solo informativo:
   se guarda y se imprime, pero no genera ningún egreso (§1.5).
2. **El saldo por lote no excluye las compras anuladas.** `StockLote` calcula
   `comprado − vendido − bajas` sin mirar el estado de la compra. Cada pantalla
   agrega su propio filtro `compras.estado = 'ACTIVO'`: hay 12 lugares que deben
   acordarse de hacerlo (§1.3).
3. **Anular una compra no verifica nada.** Se anula aunque sus lotes ya tengan
   ventas o bajas: el saldo desaparece pero las ventas siguen apuntando al lote.
   Tampoco revierte el precio de venta que la compra cambió en el producto (§1.1).
4. **Hay varias fuentes de stock de farmacia**, con criterios distintos. Por
   ejemplo, el historial cuenta como vendido solo `ACTIVO` y `StockLote` cuenta
   todo lo no anulado (§1.4).
5. **Laboratorio no tiene inventario real.**
   - `reactivos.stock_actual` es un número que se escribe a mano.
   - Nada lo descuenta.
   - El kardex calcula el consumo, pero no tiene ingresos, lotes ni saldos (§2).
6. **Recomendación: opción B (tablas propias de laboratorio)**, compartiendo
   solo `proveedores`. La opción A obliga a tocar las 12 consultas de farmacia
   y el dashboard (§4).
7. **Decisiones tomadas el 2026-11-30** (§6): opción B, presentación y
   contenido por línea, consumo al cargar resultados con reversión, sin egreso
   de caja, insumos en `reactivos` con un tipo, salidas manuales por lote,
   `stock_actual` solo histórico, compra de apertura, anulación bloqueada si hay
   movimientos e interruptor `LAB_COMPRAS_HABILITADO`.
8. **Hoy los resultados se cargan casi siempre al crear la solicitud** (§7):
   el consumo se registrará en el mismo momento en que se crea la solicitud.
   El diseño por fases está en §8.

## 1. Proceso de compra de farmacia

### 1.1 Pantallas, endpoints, validaciones y permisos

| Parte | Pantalla | Endpoint (`back/routes/api.php`) | Permiso | Notas |
|---|---|---|---|---|
| Proveedores | `front/src/pages/index/proveedores/index.vue` (ruta con «Ver Compras», [`permissions.js:18`](../front/src/router/permissions.js#L18)) | `GET/POST/PUT/DELETE /proveedores` (:208-211) | Ver, Crear, Editar y Eliminar **Compras** ([`ProveedorController.php:12`](../back/app/Http/Controllers/ProveedorController.php#L12), :35, :53, :72) | Solo valida `nombre` (:36, :54). Eliminar es borrado lógico y no revisa si tiene compras (:70-75). Tabla: nombre, nit, razón social, contacto, teléfono, email, dirección, estado, observación ([migración `2026_07_05_000100`](../back/database/migrations/2026_07_05_000100_create_proveedores_table.php)). |
| Registrar compra | `front/src/pages/index/compras/crear.vue` («Crear Compras», [`permissions.js:16`](../front/src/router/permissions.js#L16)) | `POST /compras` (:218) → [`CompraController::store`](../back/app/Http/Controllers/CompraController.php#L55-L132) | Crear Compras (:57) | Ver el detalle debajo de la tabla. |
| Alta rápida de producto | Diálogo de `crear.vue` (:64, :104, :334-360) | `POST /productos-farmacia` → `ProductoFarmaciaController::store` (:115-123) | Crear Productos Farmacia (:117) | Crea el producto de tipo FARMACIA y lo agrega a la línea. |
| Listado | `compras/index.vue` («Ver Compras», [`permissions.js:17`](../front/src/router/permissions.js#L17)) | `GET /compras` → `index` (:16-44) | Ver Compras (:18) | Filtros: fechas, proveedor, usuario y estado (:174-191). El resumen da el total de las activas y el de las anuladas (:36-41). |
| Detalle | `compras/index.vue` (:292) | `GET /compras/{id}` (:46-53) | Ver Compras | Impresión con `addons/compraPrint.js`. |
| Exportaciones | `compras/index.vue` (:73-75, :111-116) | `GET /compras/export-excel` (:148-154), `GET /compras/{id}/export-excel` (:156-170) | Ver Compras | `ComprasExport` y `CompraDetalleExport` (el segundo, con fórmulas). |
| Anulación | `compras/index.vue` (:118, deshabilitada si ya está anulada) | `DELETE /compras/{id}` → `destroy` (:134-146) | Eliminar Compras (:136) | ⚠ Solo cambia `estado = 'ANULADO'`. **No revisa** si los lotes tienen ventas o bajas, ni revierte el `productos.precio` que la compra actualizó (:118-120). |

**Validaciones de `store`** ([`CompraController.php:59-83`](../back/app/Http/Controllers/CompraController.php#L59-L83)):

- `fecha_hora` es obligatoria y la elige el usuario, sin límite hacia atrás ni
  hacia adelante. `proveedor_id` es opcional.
- `detalles` debe tener al menos una línea. En cada una:
  - `producto_id` es obligatorio (ya no se aceptan nombres libres, :66);
  - `precio` ≥ 0 y `cantidad` > 0;
  - `factor`, `precio_venta`, `lote` y `fecha_vencimiento` son opcionales.
- **Todos los productos deben ser de tipo FARMACIA**; si no, responde 422
  (:76-83).
- No se exige `lote` ni `fecha_vencimiento`. Aun así, en los datos el 99,7 %
  de las líneas tienen lote (§3).

Otros permisos ([`Permisos.php:35-45`](../back/app/Support/Permisos.php#L35-L45)):

- «Editar Compras» no tiene endpoint de compras: solo sirve para editar
  proveedores.
- «Editar Lotes Farmacia» permite corregir el lote y el vencimiento (§1.4).

### 1.2 Qué guarda cada detalle (`compra_detalles`)

Esquema en la [migración `2026_07_05_000300`](../back/database/migrations/2026_07_05_000300_create_compra_detalles_table.php)
y modelo [`CompraDetalle.php:16-30`](../back/app/Models/CompraDetalle.php#L16-L30):

| Columna | Qué es | Cómo se usa |
|---|---|---|
| `producto_id`, `nombre` | Producto y su nombre al momento de la compra | El nombre se copia en mayúsculas (:108) |
| `cantidad` | Unidades compradas (decimal 10,4) | **Es el «comprado» del lote** en `StockLote` |
| `precio`, `total` | Costo unitario y costo de la línea | Valor de la compra; último precio de compra en el catálogo (`ProductoController.php:482-490`); costo de las bajas |
| `factor` | Margen sobre el costo (por defecto **1,3** en la pantalla, `crear.vue:250`, :294) | Solo en la pantalla: `precio_venta = precio × factor` (`crear.vue:261-266`). **No es una conversión de unidades.** |
| `precio_venta` | Precio de venta sugerido | Si viene, **actualiza `productos.precio`** (:118-120). El dashboard lo usa para valorizar el stock (`DashboardController.php:487-499`) |
| `lote`, `fecha_vencimiento` | Identifican el lote | Venta y baja por lote, vencimientos (FEFO en las pantallas), edición de lotes |

`compras` ([migración `2026_07_05_000200`](../back/database/migrations/2026_07_05_000200_create_compras_table.php)) guarda:
`user_id`, `proveedor_id`, `fecha_hora`, `nro_factura`, `tipo_pago` (EFECTIVO
por defecto), `comentario`, `estado` (ACTIVO o ANULADO) y `total`.

### 1.3 `StockLote`: saldo y compras anuladas

[`StockLote.php`](../back/app/Services/StockLote.php):

```
existencia = compra_detalles.cantidad − vendido − dado de baja     (:46-49; nunca negativa)
vendido    = Σ venta_detalles de ventas con estado ≠ ANULADO       (:23-32, :58-66)
bajado     = Σ baja_detalles de bajas ACTIVO                       (:34-43, :69-77)
```

`disponibleDe()` (:84-95) calcula lo mismo en el momento, sin el tope en 0. Lo
usan la venta (`VentaController.php:361`) y la baja (`BajaController.php:212`)
con `lockForUpdate`.

⚠ **`StockLote` no mira `compras.estado`.** Cada consulta que lo usa debe
filtrar la compra anulada por su cuenta. Hoy lo hacen:

| Dónde | Filtro de compra ACTIVO |
|---|---|
| `VentaController.php:355` (venta por lote) | ✔ |
| `BajaController.php:135`, :207 (lotes para baja) | ✔ |
| `ProductoController.php:45`, :144, :486, :494 (catálogo, lotes disponibles, último precio) | ✔ |
| `ProductoFarmaciaController.php:35`, :66 (stock por producto) | ✔ |
| `ProductoVencimientoController.php:82`, :97 (por vencer y vencidos) | ✔ |
| `DashboardController.php:472`, :496, :510 (stock crítico, valorizado, consultas) | ✔ |
| `ProductoHistorial.php:35` (saldo 0 si la compra no está activa) | ✔ |

Hoy los 12 lugares lo hacen bien, pero cualquier consulta nueva que olvide el
filtro sumará los lotes de compras anuladas.

### 1.4 Funciones que dependen de las compras

| Función | Dónde | Cómo depende |
|---|---|---|
| **Edición de lotes** | [`ProductoLoteController.php:14-51`](../back/app/Http/Controllers/ProductoLoteController.php#L14-L51) (`PUT /productos/{p}/historial/{tipo}/{detalle}`) | Exige «Editar Lotes Farmacia» y un producto de tipo FARMACIA (:16-18). Corrige el lote y el vencimiento del `compra_detalles` y los copia a sus ventas y bajas vinculadas (:33-42). |
| **Historial del producto** | [`ProductoHistorial.php`](../back/app/Services/ProductoHistorial.php) | Compras con su saldo y ventas. ⚠ Cuenta como vendido solo las ventas `ACTIVO` (:23-28): una venta `PENDIENTE` no descuenta allí, pero sí en `StockLote`. |
| **Por vencer y vencidos** | [`ProductoVencimientoController.php:75-110`](../back/app/Http/Controllers/ProductoVencimientoController.php#L75-L110) | Lotes de compras activas, con vencimiento, solo de productos FARMACIA (:83) y con saldo (`StockLote::conSaldoSql`, :85). |
| **Bajas** | [`BajaController.php`](../back/app/Http/Controllers/BajaController.php) | Solo productos FARMACIA (:107-113, `tipoFarmaciaId` :290-298, que **crea** el tipo si no existe aunque la llamada sea un GET). Lotes con saldo de compras activas (:129-150). Al guardar verifica el lote y el saldo (:203-216). Anular la baja devuelve el saldo (:253-266). |
| **Stock por producto** | `ProductoFarmaciaController.php:34-52`, :66-89 | Suma propia: comprado (compras activas) − todas las ventas no anuladas del producto (tengan o no lote) − bajas. No pasa por `StockLote`. |
| **Catálogo general** | `ProductoController.php:44-46` | ⚠ Su columna `stock` es **solo lo comprado** (sin descontar ventas ni bajas). |
| **Stock crítico** | [`DashboardController.php:464-485`](../back/app/Http/Controllers/DashboardController.php#L464-L485) | Saldo por producto entre 1 y 10. Une con `productos` (*inner join*). |
| **Stock valorizado** | `DashboardController.php:487-500` | Σ saldo × (precio de venta o costo). ⚠ **No une con `productos` ni filtra por tipo**: suma **todos** los lotes de `compra_detalles`. |

### 1.5 ¿La compra genera un egreso en caja?

**No.** `CompraController` no crea movimientos en `ventas` (EGRESO) ni en
`caja_movimientos` (caja administrativa o general). No hay ninguna referencia en
el controlador ni en el modelo.

`tipo_pago` (EFECTIVO, TRANSFERENCIA, TARJETA o CREDITO; `crear.vue:50-51`)
solo se muestra:
- en el listado (`compras/index.vue:135`);
- en las exportaciones (`ComprasExport.php:52`, `CompraDetalleExport.php:26`);
- en la impresión (`compraPrint.js:148`).

Si la compra se paga desde una caja, hoy ese gasto se registra aparte, a mano.

### 1.6 Commits recientes del compañero

Ningún commit del compañero desde el 01/10 tocó compras, proveedores,
`StockLote`, bajas, lotes ni reactivos:
- sus commits del 18/11 son builds del PWA;
- el merge `d076126` solo trajo a `ReactivoController` el filtro de perfiles de
  la Fase 1, que es mío.

## 2. Inventario de laboratorio

### 2.1 Tabla `reactivos`

Esquema en la [migración `2026_09_02_000800`](../back/database/migrations/2026_09_02_000800_create_reactivos_tables.php):

- `codigo`, `nombre`;
- `unidad` (30; ML, µL, TIRA, DETERMINACIÓN, TACO…);
- `stock_actual` y `stock_minimo` (decimal 12,3);
- `estado`, `descripcion`.

`servicio_laboratorio_reactivos` vincula cada examen (`producto_id`) con un
reactivo y la `cantidad` que gasta por prueba.

- **`stock_actual` y `stock_minimo` se escriben a mano**, en el formulario del
  reactivo ([`reactivos/index.vue:29-30`](../front/src/pages/index/reactivos/index.vue#L29-L30)).
  El backend solo valida que sean ≥ 0
  ([`ReactivoController.php:82-83`](../back/app/Http/Controllers/ReactivoController.php#L82-L83)).
- **Nada los descuenta ni los suma automáticamente**: ninguna otra parte del
  código los modifica. El listado pinta el stock en rojo si
  `stock_actual ≤ stock_minimo` (`reactivos/index.vue:14`).
- No hay lote, vencimiento, proveedor ni costo.
- Al editar un reactivo, sus vínculos con los exámenes se borran y se crean de
  nuevo (:59-61), lo que ya está anotado en `PENDIENTES.md`.

### 2.2 `ReactivoKardex`

[`ReactivoKardex.php:12-58`](../back/app/Services/ReactivoKardex.php#L12-L58):

- **Consumo:** por cada examen vinculado, la cantidad configurada **hoy** (:16)
  por cada ítem de solicitud del período, por `fecha_solicitud` (:19-21).
- **Estados:** la solicitud no debe estar `ANULADO` (:21) y debe estar
  `ANALIZADO` o `FINALIZADO`, **o** tener al menos un resultado con valor
  (:22-25). Hoy todas las solicitudes están en `CREADO` (§3), así que en la
  práctica cuenta las que tienen resultados.
- **Qué muestra:** salidas agrupadas por día y usuario que registró la
  solicitud (:27-43), con los exámenes y su cantidad.
  - Ingresos, lote, vencimiento y saldos vienen en `null` (:33-38, :52-55),
    porque no hay de dónde sacarlos.
  - La nota lo dice: «no se modifica el stock» (:56).
- **Limitaciones:**
  - Si se cambia la cantidad por prueba, el consumo del pasado también cambia,
    porque se recalcula con el valor actual.
  - `ReactivoKardexTest` falla porque llama a `datos()` con 2 argumentos (fallo
    conocido).

### 2.3 Insumos de laboratorio (tubos, guantes)

**No existe nada específico.** No hay tablas, tipos ni categorías de insumos de
laboratorio:
- «insumos» solo aparece como texto de farmacia («Medicamentos e insumos del
  tipo FARMACIA», `ProductoFarmaciaController.php:17`);
- las categorías padre son LABORATORIO, FARMACIA, SERVICIOS MÉDICOS,
  HOSPITALIZACIÓN e IMAGENOLOGÍA, y en `LABORATORIO` cuelgan los exámenes, no
  materiales.

Hoy, un guante o un tubo solo podrían cargarse como producto de FARMACIA o como
«reactivo».

## 3. Conteos (solo números)

| | `back` | `urme_prueba` |
|---|---|---|
| Compras por estado | ACTIVO 2, ANULADO 1 | ACTIVO 2 |
| Compras por tipo de pago | EFECTIVO 3 | EFECTIVO 2 |
| `compra_detalles` (con lote / con vencimiento) | 733 (731 / 691) | 732 (731 / 691) |
| Detalles de productos que no son de farmacia | 0 | 0 |
| Proveedores | 0 | 0 |
| Productos de farmacia / con lote en compras activas | 677 / 676 | 677 / 676 |
| Lotes de compras anuladas / con ventas o bajas | 1 / 0 | 0 / 0 |
| Bajas | 0 | 0 |
| Reactivos / activos / con `stock_actual` > 0 | 10 / 10 / 10 | 17 / 17 / 17 |
| Vínculos reactivo-examen vigentes | 10 | 11 |
| Solicitudes por estado | CREADO 12 | CREADO 30 |

Las dos compras activas son las del inventario oficial de farmacia, cargadas
por migración. No hay proveedores cargados en ninguna de las dos bases.

## 4. Evaluación de opciones

### 4.1 Opción A: reutilizar `compras` y `compra_detalles`

- **Esquema:**
  - `compras.unidad` (string, por defecto `'FARMACIA'`, con índice);
  - `compra_detalles.reactivo_id` (FK nullable).

  `producto_id` ya admite null.
- **Qué cambia en farmacia, que no debería cambiar:** **todas** las consultas
  sobre `compras` y `compra_detalles` deberían filtrar `unidad = 'FARMACIA'`, o
  la compra de laboratorio aparecería en farmacia:
  - listado, resumen y exportaciones (`CompraController.php:27-41`, :148-170);
  - el último precio de compra del catálogo (`ProductoController.php:482`);
  - el **stock valorizado del dashboard** (`DashboardController.php:487-500`),
    que hoy suma todos los lotes sin unirse con `productos`;
  - los 12 lugares de §1.3.

  Además, `store` exige tipo FARMACIA (:76-83) y habría que ramificarlo; la
  anulación, el detalle y la impresión también. Comparten permisos («Ver
  Compras»…), así que quien compra para farmacia vería las compras de
  laboratorio, salvo que se dupliquen los permisos.
- **Migraciones:** dos columnas aditivas. Las filas existentes quedan con
  `unidad = 'FARMACIA'` por defecto, que es un valor nuevo en una columna
  nueva, no una modificación.
- **Stock de reactivos por lote:** `comprado` sale de los `compra_detalles` con
  `reactivo_id`, pero `consumido` y `bajas` **no tienen dónde guardarse**:
  - `venta_detalles` es de farmacia;
  - `baja_detalles` exige un producto de farmacia (`BajaController.php:107-113`).

  Igual harían falta tablas nuevas de consumo y de bajas de laboratorio, o
  ramificar bajas.
- **Stock inicial:** una «compra de inventario inicial» con `unidad =
  'LABORATORIO'` (filas nuevas), cargada desde la pantalla, no por migración.
- **Riesgo principal:** mezclar las dos unidades en tablas que leen muchas
  pantallas de farmacia. Un filtro olvidado (como el del dashboard) cambia los
  números de farmacia.

### 4.2 Opción B: tablas propias de laboratorio (recomendada)

**Esquema** (todo nuevo; solo `CREATE TABLE`):

| Tabla | Columnas principales |
|---|---|
| `lab_compras` | `user_id`, `proveedor_id` (FK a la misma `proveedores`), `fecha_hora`, `nro_factura`, `tipo_pago`, `comentario`, `estado`, `total`, `anulado_en`, `anulado_por_id` |
| `lab_compra_detalles` (= el lote) | `lab_compra_id`, `reactivo_id`, `presentacion` (p. ej. «CAJA X 100 TIRAS»), `cantidad_presentacion`, `contenido_por_presentacion`, `cantidad` (en la unidad del reactivo), `precio`, `total`, `lote`, `fecha_vencimiento` |
| `lab_consumos` | `lab_compra_detalle_id`, `reactivo_id`, `cantidad`, `origen` (SOLICITUD, AJUSTE…), `solicitud_laboratorio_item_id`, `user_id`, `fecha_hora`, `estado` |
| `lab_bajas`, `lab_baja_detalles` | Igual que las bajas de farmacia, sobre `lab_compra_detalles` |

- **Qué cambia en farmacia:** **nada**. Ni consultas ni permisos. `proveedores`
  se comparte solo para leer y crear proveedores; los permisos de proveedores
  se pueden separar o dejar como están.
- **Migraciones:** 4 o 5 `CREATE TABLE` (aditivas) y una de permisos nuevos
  (Ver, Crear y Anular Compras Laboratorio; Ver y Crear Bajas Laboratorio),
  que agrega filas y se las da a `admin`, como las demás.
- **Stock por lote** (servicio único `StockLaboratorio`, el equivalente de
  `StockLote`, que **incluye** el filtro de compra activa):
  ```
  saldo del lote = cantidad (compra ACTIVA) − Σ lab_consumos ACTIVO − Σ lab_baja_detalles de bajas ACTIVAS
  stock del reactivo = Σ saldos de sus lotes
  ```
- **FEFO:** cada consumo se asigna al lote con vencimiento más próximo y saldo
  disponible (con `lockForUpdate`, como la venta). Si un lote no alcanza, el
  consumo se reparte en varios.
- **Stock inicial, sin tocar datos existentes:** desde la pantalla, una acción
  «Cargar inventario inicial» crea **una compra nueva** (sin proveedor,
  comentario «INVENTARIO INICIAL») con un lote por reactivo:
  - cantidad propuesta = `reactivos.stock_actual`, editable;
  - lote y vencimiento, si se conocen.

  `reactivos.stock_actual` no se modifica. Desde ese momento deja de usarse: se
  muestra el stock calculado y la columna queda como dato histórico.
- **Costo:** se duplica código de compras (controlador, pantalla, export).
  Se puede reducir reutilizando componentes del frontend (la tabla de líneas,
  los diálogos de proveedor).

### 4.3 Decisiones que hacen falta para cualquiera de las dos

1. **Unidad de compra frente a unidad de uso.** El reactivo se descuenta en mL,
   µL, tiras o determinaciones, pero se compra por frasco o caja. Hace falta
   `contenido_por_presentacion`. El `factor` de farmacia (margen de venta, 1,3)
   **no sirve** para eso. Laboratorio tampoco vende reactivos, así que
   `precio_venta` y `factor` no aplican: «las mismas opciones que farmacia»
   sería proveedor, factura, tipo de pago, lote, vencimiento, costo,
   exportaciones, anulación y bajas, pero no el margen.
2. **Cuándo se consume.** El kardex usa «tiene resultados o está
   ANALIZADO/FINALIZADO». Para descontar stock hay que fijar un evento (al
   guardar el primer resultado del examen, o al pasar a ANALIZADO) y qué pasa al
   borrarlo o al anular la solicitud (anular el consumo). Conviene guardar la
   cantidad usada en ese momento, para que cambiar la configuración no
   reescriba el pasado.
3. **Caja.** ¿La compra de laboratorio debe generar un egreso (caja
   administrativa o general) cuando se paga en efectivo? Hoy farmacia no lo
   hace (§1.5).
4. **Insumos (tubos, guantes).** ¿Se tratan como «reactivos» sin examen
   vinculado (solo compra y baja o ajuste) o como un catálogo aparte?

## 5. Problemas a no repetir en laboratorio

| Problema en farmacia | Cómo evitarlo en laboratorio |
|---|---|
| **Anular una compra con lotes ya usados** (`CompraController.php:134-146`): el saldo desaparece y las ventas quedan apuntando a un lote anulado | Bloquear la anulación si algún lote tiene consumos o bajas activas (422 con el detalle). Registrar `anulado_en` y `anulado_por_id`. |
| **Compras anuladas en el saldo**: `StockLote` no filtra y cada pantalla lo hace por su cuenta (§1.3) | El filtro de compra ACTIVA va **dentro** del servicio único (`StockLaboratorio`). Ninguna pantalla calcula el saldo por su cuenta. |
| **Doble fuente de stock**: `StockLote`, la suma por producto de `ProductoFarmaciaController`, la columna `stock` del catálogo (solo lo comprado) y el historial (que cuenta solo `ACTIVO`) | Una sola fuente: el servicio. `reactivos.stock_actual` deja de editarse (se muestra el calculado). El kardex, el listado y las alertas leen del servicio. |
| La compra cambia el precio del producto y la anulación no lo revierte (:118-120) | No aplica: laboratorio no vende reactivos. No guardar `precio_venta`. |
| Consumo con la configuración actual (el kardex reescribe el pasado) | Guardar el consumo con su cantidad en `lab_consumos`. El kardex lee de allí. |
| `fecha_hora` libre en la compra | Mantenerla editable (son facturas atrasadas), pero mostrar quién la registró y cuándo (`created_at`), y no permitir fechas futuras. |
| Proveedor borrado lógicamente sin revisar compras (`ProveedorController.php:70-75`) | Las compras guardan `proveedor_id`; el listado debe mostrar los proveedores borrados (`withTrashed`). |
| `tipoFarmaciaId()` crea datos en una consulta (`BajaController.php:290-298`) | No crear catálogos desde un GET. |

## 6. Decisiones (2026-11-30)

| # | Tema | Decisión |
|---|---|---|
| 1 | Opción | **B**: tablas propias de laboratorio. Solo se comparte `proveedores`. Farmacia no cambia en nada. |
| 2 | Unidad de compra | Cada línea registra la **presentación** comprada, la **cantidad de presentaciones** y el **contenido por presentación** (en la unidad del reactivo). El lote ingresa con `cantidad = presentaciones × contenido`. `costo_unitario = precio ÷ contenido`. Sin precio de venta ni factor. |
| 3 | Consumo | Se descuenta cuando un examen de la solicitud tiene **al menos un resultado cargado**, con la cantidad por prueba vigente en ese momento (copiada). Se revierte si se borran sus resultados, se quita el examen o se anula o elimina la solicitud. Asignación **FEFO** dentro de un único servicio de saldo. **«Resultado cargado»** = un dato **sin fórmula** con valor no vacío; **los valores por defecto cuentan**, las fórmulas no (§7.3). |
| 4 | Caja | La compra **no** genera egreso, igual que farmacia. `tipo_pago` es informativo. |
| 5 | Insumos | En la tabla `reactivos`, con una columna nueva `tipo` (REACTIVO o INSUMO). Los existentes quedan como REACTIVO. Los insumos no se vinculan a exámenes. |
| 6 | Salidas manuales | Además de las bajas (vencimiento, daño), una **salida por uso** con motivo (insumos, repetición, control de calidad, calibración), por lote y anulable. |
| 7 | `stock_actual` | No se borra ni se modifica, pero **deja de ser la fuente**: la pantalla muestra el stock calculado. `stock_minimo` sigue para las alertas. |
| 8 | Stock inicial | Una **compra de apertura** cargada desde la pantalla. |
| 9 | Anulación de compra | Bloqueada si algún lote tuvo consumos, salidas o bajas. |
| 10 | Interruptor | `LAB_COMPRAS_HABILITADO=false` hasta terminar todas las fases. |

## 7. ¿Cuándo se cargan hoy los resultados?

### 7.1 Cómo funciona

- **La solicitud y sus resultados se guardan en la misma llamada.** No hay una
  pantalla ni un endpoint aparte para cargar resultados:
  - `store` crea la solicitud, sus ítems y sus resultados con los valores
    recibidos ([`SolicitudeController.php:160-181`](../back/app/Http/Controllers/SolicitudeController.php#L160-L181),
    `syncLaboratorios` :825-856, `guardarExamen` :858-896);
  - `update` hace lo mismo al editar, **solo si la solicitud está en CREADO**
    (:190-211, :193).
- **Al agregar un examen, la pantalla precarga los valores por defecto**
  (`precargarDefectos`, [`nueva.vue:1066-1074`](../front/src/pages/index/solicitudes-laboratorio/nueva.vue#L1066-L1074)).
  Hay 148 datos de examen con valor por defecto, en las dos bases. Esos
  valores se guardan como resultado aunque nadie los toque. Además, los datos
  con fórmula se calculan en la pantalla y se envían ya calculados (:1117).
- **Quitar un examen o vaciar sus datos:**
  - un examen que se quita de la solicitud se borra con *soft delete*, junto
    con sus resultados (:851-855);
  - un dato que ya no está en la configuración del examen se borra (:895);
  - un valor que se vacía queda en `null`.
- **Estados.** Ningún código cambia el estado de la solicitud: todas se crean
  en CREADO (:169) y ahí se quedan. ANALIZADO, FINALIZADO y ANULADO solo
  aparecen en el filtro del kardex (`ReactivoKardex.php:21-23`). **Hoy no
  existe «anular solicitud»**: solo eliminar (*soft delete*), y solo en CREADO
  (:446-453).

### 7.2 Qué muestran los datos (solo conteos)

| | `back` | `urme_prueba` |
|---|---|---|
| Ítems de examen vigentes | 31 | 107 |
| Ítems con algún resultado con valor | 20 | 74 |
| … con algún valor escrito a mano (sin fórmula y distinto del valor por defecto) | 18 | 74 |
| Resultados con valor que no cambiaron desde la creación de la solicitud | 22 de 22 | 275 de 285 |
| Solicitudes editadas después de crearse | 1 de 12 | 7 de 30 |
| Solicitudes eliminadas | 1 | 0 |

«No cambiaron desde la creación» compara el `updated_at` del resultado con el
`created_at` de la solicitud (±2 s): Eloquent solo actualiza `updated_at` si
el valor cambia, así que es una aproximación.

### 7.3 Cómo afecta al consumo

1. **El consumo se registra casi siempre al crear la solicitud.** La regla «el
   examen tiene al menos un resultado cargado» se cumple en el mismo guardado
   que crea la solicitud, en el 96–100 % de los casos. No hay un paso «en
   proceso» separado: el descuento sigue al registro, no a un momento
   posterior.
2. **Qué cuenta como «resultado cargado»** (decidido el 2026-11-30).
   - Cuenta un dato **sin fórmula** con un valor no vacío.
   - Las fórmulas no cuentan, porque derivan de otros datos que ya cuentan.
   - **Los valores por defecto sí cuentan.** La pantalla no distingue un
     valor por defecto aceptado de uno no tocado. Si no contaran, un resultado
     real igual al valor por defecto (por ejemplo «NEGATIVO») nunca
     descontaría. El efecto es que un examen con valores por defecto descuenta
     al crear la solicitud aunque se procese más tarde; si se quita, se
     revierte.
   - En `back`, 2 ítems descuentan solo por valores por defecto (20 − 18).
3. **Los eventos de reversión que existen hoy** son tres, y los tres pasan por
   `SolicitudeController`:
   - vaciar todos los valores de un examen (`update`);
   - quitar el examen (`update` → `syncLaboratorios`);
   - eliminar la solicitud (`destroy`).

   «Anular solicitud» no existe. Si se agrega en el futuro, debe llamar a la
   misma reversión (lo cubre una prueba, §8 Fase 4).
4. **Hace falta un corte con la apertura.** Las solicitudes creadas **antes**
   de la compra de apertura ya están reflejadas en el conteo físico de esa
   apertura. Si se editan después, no deben descontar.
   - **Implementado (2026-12-01):** el corte compara la **fecha y hora de la
     solicitud** (`fecha_solicitud` + `hora_solicitud`) con la apertura del
     reactivo, no `created_at`. Así lo pidió la decisión de la Fase 4: «una
     solicitud cuya fecha es anterior a la apertura no consume».
5. **Faltante de stock.** No se puede impedir guardar el resultado de un
   paciente por falta de stock en el sistema. Lo que no alcance con los lotes
   queda como un consumo **sin lote**: descuenta del stock del reactivo, que
   puede quedar negativo, y se muestra como alerta.

## 8. Diseño por fases

Todas las fases se hacen en `master`, con el interruptor apagado. Con
`LAB_COMPRAS_HABILITADO=false`:
- las rutas nuevas responden 404;
- el menú no muestra las pantallas nuevas;
- `SolicitudeController` no registra consumos;
- reactivos y kardex funcionan como hoy.

Cada fase se prueba en `urme_prueba`, se commitea con tu OK y no se sube a
producción hasta la Fase 6.

### Fase 1: esquema, servicio de saldo y permisos (sin pantallas)

**Migraciones** (todas aditivas; se ejecutan con `--path`, primero en
`urme_prueba`):

| Migración | Contenido |
|---|---|
| `…_create_lab_compras_table` | `id`, `user_id`, `proveedor_id` (FK `proveedores`, nullable), `fecha_hora`, `nro_factura` (nullable), `tipo_pago` (EFECTIVO por defecto), `es_apertura` (bool, false), `comentario`, `estado` (ACTIVO o ANULADO), `total` (decimal 12,2), `anulado_en`, `anulado_por_id`, `motivo_anulacion`, timestamps, softDeletes |
| `…_create_lab_compra_detalles_table` (el lote) | `lab_compra_id`, `reactivo_id`, `presentacion` (string 100, p. ej. «CAJA X 100 TIRAS»), `cantidad_presentaciones` (decimal 12,4, > 0), `contenido_por_presentacion` (decimal 14,4, > 0), `cantidad` (decimal 14,4 = las dos anteriores multiplicadas), `precio` (decimal 12,2, por presentación), `total` (decimal 12,2), `costo_unitario` (decimal 14,6 = precio ÷ contenido), `lote` (nullable), `fecha_vencimiento` (nullable), timestamps, softDeletes. Índices `(reactivo_id, fecha_vencimiento)` y `lab_compra_id`. |
| `…_create_lab_consumos_table` | `reactivo_id`, `lab_compra_detalle_id` (nullable: consumo **sin lote** por faltante), `solicitude_id`, `solicitud_laboratorio_item_id`, `producto_id` (el examen), `cantidad_por_prueba` (copiada del vínculo), `cantidad` (la parte asignada a este lote), `fecha_hora`, `user_id`, `estado` (ACTIVO o REVERTIDO), `revertido_en`, `revertido_por_id`, `motivo_reversion` (RESULTADOS BORRADOS, EXAMEN QUITADO, SOLICITUD ELIMINADA o SOLICITUD ANULADA), timestamps. Índices `(lab_compra_detalle_id, estado)`, `(solicitud_laboratorio_item_id, estado)` y `(reactivo_id, fecha_hora)`. |
| `…_create_lab_salidas_tables` | `lab_salidas`: `tipo` (BAJA o USO), `motivo` (BAJA: VENCIMIENTO, DAÑO, OTRO; USO: INSUMOS, REPETICIÓN, CONTROL DE CALIDAD, CALIBRACIÓN, OTRO), `observacion`, `user_id`, `fecha_hora`, `estado` (ACTIVO o ANULADO), `anulado_en`, `anulado_por_id`, timestamps, softDeletes. `lab_salida_detalles`: `lab_salida_id`, `lab_compra_detalle_id`, `reactivo_id`, `cantidad`, `costo_unitario` (copiado del lote), timestamps. |
| `…_add_tipo_to_reactivos_table` | `reactivos.tipo` string(20), por defecto `'REACTIVO'`, con índice. Es una columna nueva: las filas existentes toman el valor por defecto y no se modifica ninguna otra columna. |
| `…_add_lab_compras_permissions` | Permisos nuevos con `Permission::updateOrCreate`, limpieza de caché y asignación a `admin`, como `2026_09_26_000500`. |

Las bajas y las salidas por uso comparten una sola pareja de tablas
(`lab_salidas`), en lugar de `lab_bajas` (§4.2), porque se comportan igual:
lote, cantidad y anulación. Las distingue `tipo`.

**Permisos** (módulo «Laboratorio» en `Permisos::MODULOS`, con descripción):

| Permiso | Qué permite |
|---|---|
| Ver Compras Laboratorio | Listado, detalle, impresión y Excel de compras de laboratorio; elegir proveedores |
| Crear Compras Laboratorio | Registrar compras (incluida la de apertura) y dar de alta proveedores desde la compra |
| Anular Compras Laboratorio | Anular una compra sin movimientos |
| Ver Inventario Laboratorio | Existencias por lote, vencimientos, alertas y reporte de existencias |
| Registrar Salidas Laboratorio | Bajas y salidas por uso |
| Anular Salidas Laboratorio | Anular una baja o salida |

El kardex sigue bajo «Ver Reactivos». En `front/src/router/permissions.js` se
registra cada ruta nueva.

**Interruptor:**
- `config/laboratorio.php`: `'compras_habilitado' => filter_var(env('LAB_COMPRAS_HABILITADO', false), FILTER_VALIDATE_BOOLEAN)`,
  igual que `perfiles_habilitado` (:18);
- `.env.example`;
- `UserController::configuracion()` (:43-48) agrega
  `lab_compras_habilitado` para que el frontend oculte el menú.

**Servicio `App\Services\StockLaboratorio`** (la única fuente del saldo):

```
saldo del lote = cantidad                         (solo si la compra está ACTIVA y sin borrar)
               − Σ lab_consumos ACTIVO del lote
               − Σ lab_salida_detalles de salidas ACTIVAS del lote
stock del reactivo = Σ saldos de sus lotes − Σ consumos ACTIVO sin lote (faltantes)
```

Métodos:
- `lotesSql()` / `saldoLoteSql()`: fragmentos para `selectRaw`, con el filtro
  de compra activa **incluido**;
- `saldoLote($id)`;
- `stockReactivo($id)` / `stockPorReactivo()`;
- `lotesDisponibles($reactivoId, $fecha)`: orden FEFO;
- `asignarFefo($reactivoId, $cantidad, $fecha)`: con `lockForUpdate`;
- `lotesConMovimientos($compraId)`: para bloquear la anulación.

**Regla FEFO:**
- primero los lotes con vencimiento más próximo **no vencidos** a la fecha del
  consumo;
- después los lotes sin vencimiento, por fecha de compra e `id`;
- los lotes vencidos no se asignan: se dan de baja;
- si nada alcanza, el resto queda como consumo sin lote.

Ejemplo: reactivo GLUCOSA (mL). Lote A vence 03/2027, saldo 2 mL. Lote B vence
08/2027, saldo 500 mL. Un examen gasta 5 mL:

| Línea | Lote | Cantidad |
|---|---|---|
| 1 | A | 2 |
| 2 | B | 3 |

Los saldos quedan en A = 0 y B = 497. Si se quita el examen, las dos líneas
pasan a REVERTIDO y los saldos vuelven a 2 y 500.

**Pruebas de la Fase 1:** saldo con compra anulada (= 0); con consumos y
salidas; FEFO con reparto en dos lotes; lote vencido saltado; faltante sin
lote; concurrencia (dos asignaciones sobre el mismo lote con `lockForUpdate`;
en SQLite basta verificar que no se pase del saldo); costo unitario.

### Fase 2: compras de laboratorio (backend y pantallas)

**Backend** (`LabCompraController`, `LabProveedorController`; rutas bajo
`/laboratorio/...`, declaradas antes de las de `{id}`):

| Endpoint | Permiso | Reglas |
|---|---|---|
| `GET /laboratorio/compras` (+ `/export-excel`) | Ver Compras Laboratorio | Filtros: fechas, proveedor, usuario, estado y apertura. Totales de activas y anuladas. Proveedores con `withTrashed`. |
| `GET /laboratorio/compras/{id}` (+ `/export-excel`) | Ver Compras Laboratorio | Detalle con el saldo actual de cada lote (servicio). |
| `POST /laboratorio/compras` | Crear Compras Laboratorio | `fecha_hora` obligatoria y **no futura**. Al menos una línea, con reactivo ACTIVO (REACTIVO o INSUMO), presentación, presentaciones > 0, contenido > 0 y precio ≥ 0. `lote` y `fecha_vencimiento` son opcionales, pero si hay vencimiento debe ser posterior a la fecha de compra. El backend calcula `cantidad`, `total` y `costo_unitario` (no los acepta del cliente). |
| `POST /laboratorio/compras/apertura` | Crear Compras Laboratorio | `es_apertura = true`, sin proveedor, comentario «INVENTARIO INICIAL». Solo para reactivos que **todavía no tienen ningún lote**. La pantalla propone `stock_actual` como cantidad (presentación «APERTURA», contenido 1), editable. `reactivos` no se modifica. |
| `DELETE /laboratorio/compras/{id}` | Anular Compras Laboratorio | Motivo obligatorio. **422 si algún lote tiene consumos, salidas o bajas activas**, con la lista de lotes. Guarda `anulado_en` y `anulado_por_id`. |
| `GET /laboratorio/proveedores` | Ver Compras Laboratorio | Solo lectura, para el selector (proveedores activos de la tabla compartida). |
| `POST /laboratorio/proveedores` | Crear Compras Laboratorio | Alta rápida desde la compra (agrega una fila en `proveedores`). La pantalla de proveedores de farmacia y su `ProveedorController` no cambian. |

**Frontend:**
- `src/pages/index/laboratorio-compras/index.vue`: listado, detalle, anular,
  imprimir y Excel;
- `crear.vue`: cabecera y tabla de líneas. Toma el diseño de
  `compras/crear.vue`, sin factor ni precio de venta, con presentación,
  presentaciones, contenido, «= cantidad en {unidad}» y costo unitario
  calculados en vivo;
- `apertura.vue`: lista de reactivos sin lotes con `stock_actual` propuesto;
- `src/addons/labCompraPrint.js`: impresión, siguiendo `compraPrint.js`;
- menú «Laboratorio» → «Compras de laboratorio», visible solo con el
  interruptor y el permiso.

**Pruebas de la Fase 2:**
- validaciones: fecha futura, contenido 0, reactivo inactivo, vencimiento
  anterior a la compra;
- cálculo de cantidad y costo;
- apertura rechazada si el reactivo ya tiene lotes;
- anulación bloqueada con movimientos y permitida sin ellos;
- 404 con el interruptor apagado;
- permisos.

**Reglas agregadas al implementar la Fase 2 (2026-11-30):**
- **Apertura antes de la primera compra.** Una compra normal de un reactivo
  **sin lotes y con `stock_actual` > 0** se rechaza: «Primero cargue el
  inventario inicial». Si no, el stock registrado antes del inventario se
  perdería. Los reactivos con `stock_actual` = 0 se pueden comprar
  directamente; su primera compra es el corte.
- **Compra anterior al conteo.** Una compra con fecha anterior a la apertura
  de alguno de sus reactivos se rechaza, porque lo comprado antes del conteo
  ya está incluido en él.
- **Corte de consumo** (`StockLaboratorio::inicioInventario` /
  `debeDescontar`, para la Fase 4): es la fecha y hora de la apertura
  vigente; sin apertura, la de la primera compra activa; sin lotes, el
  reactivo no descuenta. Si la apertura se anula (solo es posible sin
  movimientos), se puede volver a cargar.
- **Rutas y permisos:**
  - endpoints bajo `/api/laboratorio/compras` y `/api/laboratorio/proveedores`
    (`LabCompraController`, `LabProveedorController`);
  - pantallas `/laboratorio-compras`, `/laboratorio-compras/crear` y
    `/laboratorio-compras/apertura`;
  - el menú usa el getter `comprasLaboratorio` del store.

### Fase 3: salidas manuales (bajas y salidas por uso)

- **Backend** (`LabSalidaController`):
  - `GET /laboratorio/salidas` con filtros;
  - `GET /laboratorio/salidas/lotes?reactivo_id=`: lotes con saldo, en orden
    FEFO, incluidos los vencidos, para darlos de baja;
  - `POST /laboratorio/salidas`: tipo, motivo y detalle por lote. Verifica el
    saldo de cada lote con `lockForUpdate` dentro de la transacción y copia el
    costo unitario;
  - `DELETE /laboratorio/salidas/{id}`: anula con motivo y devuelve el saldo.
- **Frontend:** `laboratorio-salidas/index.vue` y su diálogo de registro
  (elegir reactivo → lote → cantidad, con el saldo a la vista).
- **Pruebas:** salida mayor que el saldo (422), anulación que devuelve el
  saldo, baja de un lote vencido, motivo obligatorio según el tipo.

**Como quedó implementada (2026-12-01):**
- **Motivos** (decisión del 2026-12-01; reemplazan la lista de §6, que tenía
  OTRO):
  - BAJA: VENCIMIENTO, DAÑO, PÉRDIDA;
  - SALIDA POR USO (`tipo = USO`): INSUMOS, REPETICIÓN, CONTROL DE CALIDAD,
    CALIBRACIÓN.

  El motivo es obligatorio y debe corresponder al tipo. La observación es
  opcional.
- **Validaciones de cada lote**, dentro de la transacción y con
  `lockForUpdate`:
  - el lote debe estar vigente (compra activa);
  - la suma de las líneas del mismo lote no puede superar su saldo;
  - en una salida por uso, el lote no puede estar vencido a la fecha de la
    salida (sí se puede dar de baja);
  - la salida no puede ser anterior al ingreso del lote;
  - la fecha de la salida no puede ser futura.
- **Lotes:** la pantalla los muestra en orden FEFO y sugiere el primero que se
  puede usar.
- **Anulación:** pide motivo; la columna se agregó con la migración
  `2026_12_01_000100`, porque la tabla de la Fase 1 no la tenía.
- **Listado:**
  - filtros por fechas, tipo, motivo, reactivo y estado;
  - resumen con el costo de bajas y de salidas por uso (Σ cantidad × costo
    del lote);
  - detalle, impresión y Excel (una fila por lote).
- **Detalle de la compra (Fase 2):** muestra las salidas de cada lote, incluidas
  las anuladas.
- **Permisos:**
  - ver: «Ver Inventario Laboratorio», «Registrar Salidas Laboratorio» o
    «Anular Salidas Laboratorio»;
  - registrar: «Registrar Salidas Laboratorio»;
  - anular: «Anular Salidas Laboratorio».

### Fase 4: consumo automático desde las solicitudes

**Servicio `App\Services\ConsumoLaboratorio`:**

```
sincronizar(Solicitude $s, array $itemsConResultadoAntes): void
  // Se llama dentro de la misma transacción de store/update, después de syncLaboratorios.
  si el interruptor está apagado → no hace nada
  para cada ítem vigente de la solicitud:
      cuenta = tiene algún resultado sin fórmula con valor no vacío (§7.3)
      si cuenta y el ítem no tiene consumos ACTIVO:
          para cada reactivo vinculado a su examen (servicio_laboratorio_reactivos):
              si la apertura del reactivo es posterior a created_at de la solicitud → saltar (corte, §7.3)
              cantidad = cantidad_por_prueba vigente (se copia)
              asignarFefo(...) → filas en lab_consumos (una por lote, más la de faltante si la hay)
      si no cuenta y tiene consumos ACTIVO → revertir(item, 'RESULTADOS BORRADOS')
  para cada ítem quitado en esta edición (soft delete) → revertir(item, 'EXAMEN QUITADO')

revertirSolicitud(Solicitude $s, string $motivo): void   // destroy; y la futura «anular»
```

- **Una vez descontado, el consumo no se recalcula** mientras el examen siga
  con resultados. Cambiar un valor o la configuración del examen no toca el
  pasado. Si el examen se vacía y vuelve a cargarse, se revierte y se descuenta
  de nuevo, con la configuración de ese momento.
- **Cambios mínimos en `SolicitudeController`**, protegidos por el interruptor:
  - en `store` y `update`, llamar a `ConsumoLaboratorio::sincronizar` dentro de
    la transacción;
  - en `update`, guardar antes los ítems que ya contaban, para detectar los
    quitados;
  - en `destroy`, envolver en una transacción y llamar a
    `revertirSolicitud(…, 'SOLICITUD ELIMINADA')`.
- **Respuesta:** si hubo faltantes, `conAvisos` agrega «Stock insuficiente de
  {reactivo}: faltan {n} {unidad}». Se muestra como aviso y **no bloquea** el
  guardado.
- **Insumos:** no tienen vínculos con exámenes, así que nunca se descuentan
  aquí; salen por «salida por uso» (Fase 3).
- **Perfiles:** el consumo es por examen (ítem). Un perfil no tiene reactivos
  propios: ya lo valida `ReactivoController` (:90-94).

**Pruebas de la Fase 4:**
- crear con resultados → consumo FEFO;
- crear solo con valores por defecto → consume;
- crear sin valores → no consume;
- editar y vaciar → revierte;
- quitar el examen → revierte;
- volver a cargar → consume con la configuración nueva;
- cambiar la cantidad por prueba → el consumo pasado no cambia;
- eliminar la solicitud → revierte todo;
- solicitud anterior a la apertura → no consume;
- faltante → consumo sin lote y aviso;
- interruptor apagado → nada;
- examen dentro de un perfil → consume por examen.

**Como quedó implementada (2026-12-01):**
- **Servicio:** `App\Services\ConsumoLaboratorio::sincronizar()` se llama en
  `store` y `update` dentro de la transacción del guardado, después de
  `syncLaboratorios`. `revertirSolicitud()` se llama en `destroy`, en una
  transacción junto con el borrado.
- **Con el interruptor en `false` no hace nada:** `destroy` mantiene el camino
  de siempre.
- **El guardado nunca falla por el consumo.** El consumo corre en un savepoint:
  si algo falla, se deshace solo el consumo, se registra el error (`report`) y
  la respuesta trae un aviso.
- **Faltantes:** van en `avisos_inventario`, que solo aparece si hay alguno, y
  la pantalla los muestra como advertencias. Sin faltantes, la respuesta es
  igual a la de antes.
- **Conciliación por ítem**, con el «resultado cargado» de §7.3 (sin fórmula,
  valor no vacío; los valores por defecto cuentan):
  - un ítem con resultado y sin consumos activos, consume;
  - un ítem quitado revierte con EXAMEN QUITADO;
  - un ítem sin resultados revierte con RESULTADOS BORRADOS;
  - un ítem con consumos activos no se recalcula.
- **Reactivos que no consumen:** los que tienen cantidad 0 y los eliminados.
- **Bloqueos:** los lotes de todos los reactivos involucrados se bloquean una
  sola vez, en orden, para evitar bloqueos cruzados.
- **Medición en `urme_prueba`** (solicitud de 40 exámenes y 93 resultados;
  medianas de 5; `php -S` local):

  | | Antes | Interruptor en `false` | Interruptor en `true` |
  |---|---|---|---|
  | Crear | 1172 ms | 1145 ms | 1191 ms |
  | Editar sin cambios | 698 ms | 708 ms | 724 ms |
  | Eliminar | 478 ms | 471 ms | 469 ms |

### Fase 5: reactivos, alertas, kardex y reportes

- **Reactivos e insumos** (`reactivos/index.vue`, `ReactivoController`):
  - columna y filtro `tipo`;
  - un INSUMO no admite vínculos con exámenes (422 si los trae);
  - con el interruptor encendido:
    - la columna «Stock» muestra el **calculado** (`StockLaboratorio`);
    - `stock_actual` aparece solo como «Stock registrado antes del
      inventario» y el formulario no lo envía; el backend lo **ignora** al
      editar (deja de ser obligatorio en `validated`, :82);
    - eliminar un reactivo con lotes o consumos activos responde 422.
  - Una ficha de **lotes** por reactivo: lote, vencimiento, comprado,
    consumido, salidas y saldo.
  - Al editar un reactivo, sus vínculos se borran y se crean de nuevo
    (:59-61). El consumo ya guarda su cantidad, así que no se ve afectado.
- **Alertas** (`GET /laboratorio/inventario/alertas`, Ver Inventario
  Laboratorio):
  - lotes **por vencer**, con plazo configurable en días o meses (como
    `ProductoVencimientoController.php:28-30`), y **vencidos** con saldo;
  - reactivos con **stock ≤ `stock_minimo`** (calculado);
  - consumos **sin lote** (faltantes).

  Se muestran en una pantalla «Inventario de laboratorio» y como contador en
  el menú. No van al dashboard de farmacia.
- **Kardex con ingresos y saldos** (`ReactivoKardex`, con el interruptor
  encendido):
  - saldo inicial a la fecha de inicio (calculado con los movimientos
    anteriores);
  - ingresos: lotes de compras activas, incluida la apertura;
  - salidas: consumos activos (por solicitud: código y examen), salidas por
    uso y bajas;
  - las reversiones como línea propia que devuelve el saldo, en la fecha de la
    reversión;
  - saldo acumulado por línea y lote/vencimiento en cada movimiento;
  - la nota «no se modifica el stock» se quita.

  Con el interruptor apagado, el kardex sigue igual que hoy. De paso se
  corrige `ReactivoKardexTest` (firma de 3 argumentos).
- **Reportes:**
  - PDF del kardex (`reactivos-kardex.blade.php`, adaptado);
  - Excel de compras (listado y detalle);
  - PDF y Excel de **existencias valorizadas** por reactivo y lote
    (saldo × costo unitario);
  - PDF de salidas por período.

  Íconos SVG de `PdfTema` y texto ASCII «-» en los PDF (dompdf).
- **Pruebas:**
  - kardex: saldo inicial, ingreso, consumo, reversión y saldo final cuadran
    con `StockLaboratorio`;
  - alertas: por vencer, vencido, mínimo y faltante;
  - insumo con vínculos → 422;
  - con el interruptor encendido, `stock_actual` no cambia al editar.

**Como quedó implementada (2026-12-02):**
- **Movimientos:** `App\Services\KardexLaboratorio` arma, desde las tablas
  `lab_*`, los movimientos de cada lote con su costo unitario:
  - entradas: apertura y compra; reversión de un consumo; anulación de una
    baja o de una salida;
  - salidas: anulación de una compra; consumo; baja; salida por uso.

  De ahí salen el kardex (saldo inicial, saldo acumulado en unidades y
  valorizado) y el inventario a una fecha.
- **Cuadre:** el saldo del kardex al final del período coincide con
  `StockLaboratorio` y con el inventario valorizado. Lo cubre un test, y se
  verificó en `urme_prueba` para todos los reactivos con inventario.
- **Faltantes:** restan unidades con costo 0.
- **Reportes** (`App\Services\ReportesLaboratorio`, `LabReporteController`,
  `GET /laboratorio/reportes/{inventario|consumo|compras|salidas|kardex}`):
  un formato común (título, resumen, secciones, columnas, filas, totales)
  para pantalla, PDF (`reportes/laboratorio-inventario.blade.php`) y Excel
  (`LabReporteExport`).
- **Alertas** (`App\Services\AlertasLaboratorio`, `GET /laboratorio/alertas`):
  - lotes por vencer (días configurables) y vencidos con saldo;
  - stock en o bajo el mínimo, o negativo;
  - faltantes;
  - errores de consumo;
  - solicitudes fuera del corte.

  Se muestran en la pantalla «Alertas de inventario» y en una campana nueva
  (`CampanaLaboratorio`), junto a la de farmacia.
- **Errores de consumo:** la Fase 4 solo los registraba en el log. Ahora quedan
  en `lab_consumo_errores` (migración `2026_12_02_000100`) y se marcan
  resueltos cuando la solicitud se vuelve a guardar sin error.
- **Reactivos (con el interruptor):**
  - tipo, stock calculado (negativo en rojo), mínimo, próximo vencimiento y
    estado del stock;
  - `stock_actual` como «Stock histórico (antes del módulo)», de solo lectura:
    el backend ya no lo exige ni lo modifica;
  - un INSUMO no admite servicios;
  - un reactivo con inventario no se elimina.
  - **La cantidad por prueba se muestra en el formulario.** Estaba oculta y
    siempre valía 1, pero desde la Fase 4 es la que se descuenta.
- **Kardex:** con el interruptor, la pantalla usa el kardex nuevo; apagado,
  sigue el de siempre.

### Fase 6: pruebas integrales y despliegue

1. **`urme_prueba`:**
   - todas las migraciones con `--path`, una por una;
   - `LAB_COMPRAS_HABILITADO=true` solo en la prueba;
   - recorrido completo con Playwright:
     - apertura de 3 reactivos;
     - compra con dos lotes de vencimientos distintos;
     - solicitud con resultados (FEFO);
     - edición que quita un examen (reversión);
     - salida por uso y baja de un vencido;
     - intento de anular la compra (bloqueado);
     - kardex y alertas.
   - Huella md5 de `reactivos`, `compras`, `compra_detalles`, `solicitudes` y
     resultados antes y después: **solo pueden cambiar las tablas `lab_*`**.
     `reactivos` cambia solo en la columna nueva `tipo`.
   - Al final se borran los datos de prueba.
2. **Producción** (lo haces tú, con el anexo que agregaré a
   `DESPLIEGUE_PRODUCCION.md`):
   - respaldo;
   - `git pull`;
   - las 6 migraciones con `--path`, en orden;
   - `php artisan config:clear` y el build del PWA;
   - **el interruptor sigue en `false`**: nada cambia para los usuarios.
3. **Encendido:**
   - `LAB_COMPRAS_HABILITADO=true` y `config:clear`;
   - el laboratorio hace el conteo físico y carga la **apertura** de cada
     reactivo;
   - a partir de esa hora, las solicitudes nuevas descuentan (§7.3).
4. **Reversa:** volver el interruptor a `false`. Las tablas `lab_*` quedan con
   sus datos, sin efecto en el resto del sistema.

**Cómo quedó (2026-12-02):**
- **Recorrido completo en `urme_prueba`** por la API, con el interruptor
  encendido y las pantallas capturadas:
  - alta de un insumo, apertura de 6 lotes y compra con proveedor nuevo;
  - solicitudes con consumo, con faltante y con perfiles (examen compartido);
  - ediciones de la solicitud: quitar un examen, vaciar un resultado, volver
    a cargarlo y guardar sin cambios;
  - una solicitud eliminada y una fuera de corte;
  - una baja, salidas por uso, una salida anulada, una compra anulada y la
    anulación bloqueada de la apertura;
  - alertas, kardex y reportes.

  Cuadre final: los 5 reactivos con inventario dan el mismo saldo y valor en
  el listado, el kardex y el inventario valorizado. Por ejemplo, glucosa
  206 mL y 48,80 Bs; total 257,25 Bs. Al terminar, las 56 tablas quedaron
  iguales a antes de la prueba.
- **Guía de despliegue:** `DESPLIEGUE_PRODUCCION.md` tiene la sección
  «Encender compras de laboratorio», con el orden de los pasos y qué pasa con
  las solicitudes entre el conteo y la carga de la apertura.
- **Guía para el personal:** `docs/GUIA_INVENTARIO_LABORATORIO.md`.
- **Revisión de cantidades:** `back/scripts/cantidades_reactivos.sql`, de
  solo lectura. En `back` hay 10 vínculos: 1 con cantidad 1, 9 con otra
  cantidad y ninguno en 0. Tres vínculos apuntan a productos de farmacia y
  nunca consumirán.

### Riesgos y puntos abiertos

- **Faltantes sin regularizar:** un consumo sin lote queda registrado (stock
  negativo y alerta) aunque después entre una compra; no se reasigna solo a
  un lote. Si el laboratorio quiere cerrarlos, hace falta definir una
  «regularización» (por ejemplo, asignarlos a la próxima compra).

- **Valores por defecto** (§7.3): decidido que cuentan. Si más adelante el
  laboratorio prefiere que no descuenten hasta que alguien escriba un valor,
  el cambio es una línea en el servicio, pero un resultado real igual al valor
  por defecto dejaría de descontar.
- **Rendimiento:** `store` y `update` hacen más trabajo (una consulta FEFO con
  bloqueo por reactivo vinculado). Con 1 o 2 reactivos por examen es
  despreciable.
- **«Anular solicitud»** no existe hoy. Cuando se cree, debe llamar a
  `revertirSolicitud` (hay una prueba que lo recuerda).
- **Proveedores compartidos:** el alta rápida desde laboratorio agrega
  proveedores que farmacia también verá en su selector. Es el comportamiento
  esperado de una tabla compartida.
