-- SOLO LECTURA. Cantidad por prueba configurada para cada examen y reactivo,
-- para que el bioquímico la revise antes de encender LAB_COMPRAS_HABILITADO
-- (docs/DESPLIEGUE_PRODUCCION.md, «Encender compras de laboratorio»).
--
-- Desde el consumo automático (Fase 4), esta cantidad es la que se descuenta del
-- reactivo cada vez que un examen tiene resultado. Antes estaba oculta en la
-- pantalla y los vínculos nuevos quedaban en 1.
--
-- Uso (MySQL/MariaDB de producción; no modifica nada):
--   mysql -u USUARIO -p BASE < scripts/cantidades_reactivos.sql > cantidades_reactivos.tsv
-- o pegarlo en phpMyAdmin (pestaña SQL) y exportar el resultado.
--
-- Columna «revisar»:
--   CANTIDAD 1        el valor por defecto de antes: confirmar si es real
--   CANTIDAD 0        no descuenta nada
--   NO ES LABORATORIO el producto vinculado no es un examen: nunca consumirá
--   PERFIL            un perfil no consume (consumen sus exámenes)
--   REACTIVO INACTIVO el reactivo está inactivo
--
-- Funciona antes y después de las migraciones de compras de laboratorio.

SELECT
    COALESCE(tp.nombre, '-')                       AS area,
    COALESCE(p.codigo, '')                         AS codigo_examen,
    p.nombre                                       AS examen,
    COALESCE(r.codigo, '')                         AS codigo_reactivo,
    r.nombre                                       AS reactivo,
    r.unidad                                       AS unidad,
    v.cantidad                                     AS cantidad_por_prueba,
    r.estado                                       AS estado_reactivo,
    CONCAT_WS(', ',
        CASE WHEN v.cantidad = 1 THEN 'CANTIDAD 1' END,
        CASE WHEN v.cantidad = 0 THEN 'CANTIDAD 0' END,
        CASE WHEN COALESCE(tp.es_laboratorio, 0) = 0 THEN 'NO ES LABORATORIO' END,
        CASE WHEN p.es_perfil = 1 THEN 'PERFIL' END,
        CASE WHEN r.estado <> 'ACTIVO' THEN 'REACTIVO INACTIVO' END
    )                                              AS revisar
FROM servicio_laboratorio_reactivos v
JOIN reactivos r ON r.id = v.reactivo_id AND r.deleted_at IS NULL
JOIN productos p ON p.id = v.producto_id
LEFT JOIN tipo_productos tp ON tp.id = p.tipo_producto_id
WHERE v.deleted_at IS NULL
ORDER BY revisar DESC, area, examen, reactivo;

-- Resumen
SELECT
    COUNT(*)                                       AS vinculos,
    SUM(v.cantidad = 1)                            AS con_cantidad_1,
    SUM(v.cantidad <> 1 AND v.cantidad > 0)        AS con_otra_cantidad,
    SUM(v.cantidad = 0)                            AS con_cantidad_0
FROM servicio_laboratorio_reactivos v
JOIN reactivos r ON r.id = v.reactivo_id AND r.deleted_at IS NULL
WHERE v.deleted_at IS NULL;
