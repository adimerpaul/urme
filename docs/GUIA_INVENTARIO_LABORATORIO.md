# Inventario de laboratorio: guía rápida

Para el personal de laboratorio. El sistema descuenta los reactivos solo, a
partir de los resultados, y usted registra lo que entra y lo que sale por
otros motivos.

## Lo que hace el sistema solo

- **Cuando un examen tiene un resultado guardado**, descuenta de cada reactivo
  vinculado la **cantidad por prueba** (Reactivos → editar → servicios). Usa
  primero el lote que vence antes y nunca un lote vencido.
- **Si quita el examen, borra sus resultados o elimina la solicitud**, el
  reactivo vuelve al mismo lote. Guardar una solicitud sin cambios no descuenta
  dos veces.
- **Si no hay stock**, la solicitud se guarda igual. Aparece el aviso «Stock
  insuficiente…» y lo que faltó queda como **consumo sin lote**.
- **Una solicitud con fecha anterior al inventario inicial** no descuenta: el
  conteo ya lo incluía.

## Lo que registra usted

| Qué pasó | Dónde (menú Laboratorio) |
|---|---|
| Llegó mercadería | **Nueva compra de laboratorio**: proveedor, factura, y una línea por lote con la presentación, cuántas presentaciones, el contenido de cada una (en la unidad del reactivo), el precio, el lote y el vencimiento. El sistema calcula la cantidad y el costo unitario. |
| Se venció, se dañó o se perdió algo | **Bajas y salidas por uso → Nueva** → **BAJA** (VENCIMIENTO, DAÑO o PÉRDIDA). Los lotes vencidos solo salen por baja. |
| Se usó sin solicitud | **Salida por uso** (INSUMOS, REPETICIÓN, CONTROL DE CALIDAD o CALIBRACIÓN). Los guantes, tubos y demás insumos salen siempre por aquí. |
| Se registró algo mal | Abrir el registro → **Anular** con el motivo. Una compra con lotes ya usados no se anula: primero se anulan sus salidas. |

En cada salida, el sistema sugiere el lote que vence antes y no deja sacar más
de lo que hay.

## Lo que conviene mirar cada día

- **La campana del matraz** (arriba, junto a la de farmacia):
  - lotes por vencer y vencidos (estos, darlos de baja);
  - stock bajo el mínimo;
  - consumos sin lote: falta cargar una compra o hubo un error de conteo;
  - errores de consumo: avisar al administrador.
- **Reactivos:** el **Stock** es el calculado y en rojo indica negativo
  (faltantes). El «Stock histórico» es el dato de antes del módulo y ya no se
  usa.
- **Kardex de reactivos:** todos los movimientos de un reactivo, con su saldo.
  Se puede imprimir en PDF o bajar en Excel.
- **Reportes de inventario:** inventario valorizado, consumo por período,
  compras y bajas y salidas, en PDF o Excel.

## Si algo no cuadra

Compare el **stock** del listado con lo que hay en el estante.
- **Si hay menos:** registre una baja (PÉRDIDA o DAÑO) o una salida por uso.
- **Si hay más:** revise si falta cargar una compra.

Ante una duda, avise al administrador del sistema antes de anular registros.
