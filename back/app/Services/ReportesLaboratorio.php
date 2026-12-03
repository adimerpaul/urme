<?php

namespace App\Services;

use App\Models\LabSalida;
use App\Models\Reactivo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reportes de inventario de laboratorio (Fase 5) en un formato común que usan
 * la pantalla, el PDF y el Excel:
 *
 *   titulo, subtitulo, orientacion, resumen: [[etiqueta, valor, tipo]],
 *   secciones: [[titulo, columnas: [[campo, etiqueta, tipo]], filas: [...], totales: [campo => valor]]],
 *   notas: [...]
 *
 * tipo de columna: texto | numero (4 decimales) | moneda (2) | fecha | fechahora.
 */
class ReportesLaboratorio
{
    /** Inventario valorizado a una fecha (fin del día), por reactivo y por lote. */
    public static function inventario(string $fecha): array
    {
        $corte = Carbon::createFromFormat('!Y-m-d', $fecha)->endOfDay();
        $inventario = KardexLaboratorio::inventario($corte);
        $reactivos = Reactivo::withTrashed()->whereIn('id', $inventario->keys())->get()->keyBy('id')->sortBy('nombre');

        $porReactivo = [];
        $porLote = [];
        foreach ($reactivos as $id => $r) {
            $inv = $inventario[$id];
            $porReactivo[] = ['codigo' => $r->codigo, 'reactivo' => $r->nombre, 'tipo' => $r->tipo, 'unidad' => $r->unidad,
                'saldo' => $inv['saldo'], 'sin_lote' => $inv['sin_lote'], 'stock_minimo' => (float) $r->stock_minimo, 'valor' => $inv['valor']];
            foreach ($inv['lotes'] as $l) {
                $porLote[] = ['reactivo' => $r->nombre, 'unidad' => $r->unidad, 'lote' => $l['lote'] ?: 'SIN LOTE', 'fecha_vencimiento' => $l['fecha_vencimiento'],
                    'costo_unitario' => $l['costo_unitario'], 'saldo' => $l['saldo'], 'valor' => round($l['saldo'] * $l['costo_unitario'], 2)];
            }
        }
        $total = round(array_sum(array_column($porReactivo, 'valor')), 2);

        return [
            'titulo' => 'INVENTARIO VALORIZADO DE LABORATORIO',
            'subtitulo' => 'Al '.$corte->format('d/m/Y').' (fin del día)',
            'orientacion' => 'portrait',
            'resumen' => [['Reactivos e insumos', count($porReactivo), 'numero'], ['Lotes con saldo', count($porLote), 'numero'], ['Valor total (Bs.)', $total, 'moneda']],
            'secciones' => [
                ['titulo' => 'Por reactivo / insumo', 'columnas' => [['codigo', 'Código', 'texto'], ['reactivo', 'Reactivo / insumo', 'texto'], ['tipo', 'Tipo', 'texto'],
                    ['unidad', 'Unidad', 'texto'], ['saldo', 'Saldo', 'numero'], ['sin_lote', 'Faltante sin lote', 'numero'],
                    ['stock_minimo', 'Mínimo', 'numero'], ['valor', 'Valor (Bs.)', 'moneda']], 'filas' => $porReactivo, 'totales' => ['valor' => $total]],
                ['titulo' => 'Por lote', 'columnas' => [['reactivo', 'Reactivo / insumo', 'texto'], ['lote', 'Lote', 'texto'], ['fecha_vencimiento', 'Vence', 'fecha'],
                    ['saldo', 'Saldo', 'numero'], ['unidad', 'Unidad', 'texto'], ['costo_unitario', 'Costo unit. (Bs.)', 'numero'], ['valor', 'Valor (Bs.)', 'moneda']],
                    'filas' => $porLote, 'totales' => ['valor' => round(array_sum(array_column($porLote, 'valor')), 2)]],
            ],
            'notas' => ['Saldo a la fecha según los movimientos registrados (compras, consumos, bajas, salidas y sus anulaciones o reversiones). Los faltantes sin lote restan unidades pero no tienen costo.'],
        ];
    }

    /** Consumo por las solicitudes en un período (consumos vigentes), por reactivo y por examen. */
    public static function consumo(string $desde, string $hasta): array
    {
        [$inicio, $fin] = self::rango($desde, $hasta);
        $consumos = DB::table('lab_consumos as k')
            ->join('reactivos as r', 'r.id', '=', 'k.reactivo_id')
            ->leftJoin('lab_compra_detalles as l', 'l.id', '=', 'k.lab_compra_detalle_id')
            ->leftJoin('productos as p', 'p.id', '=', 'k.producto_id')
            ->where('k.estado', 'ACTIVO')
            ->whereBetween('k.fecha_hora', [$inicio, $fin])
            ->get(['k.reactivo_id', 'r.codigo', 'r.nombre as reactivo', 'r.unidad', 'k.producto_id', 'p.nombre as examen',
                'k.solicitud_laboratorio_item_id', 'k.cantidad', 'k.lab_compra_detalle_id', 'l.costo_unitario']);

        $porReactivo = $consumos->groupBy('reactivo_id')->map(fn ($g) => [
            'codigo' => $g->first()->codigo, 'reactivo' => $g->first()->reactivo, 'unidad' => $g->first()->unidad,
            'pruebas' => $g->pluck('solicitud_laboratorio_item_id')->unique()->count(),
            'cantidad' => round($g->sum('cantidad'), 4),
            'sin_lote' => round($g->whereNull('lab_compra_detalle_id')->sum('cantidad'), 4),
            'valor' => round($g->sum(fn ($k) => $k->cantidad * (float) $k->costo_unitario), 2),
        ])->sortBy('reactivo')->values()->all();
        $porExamen = $consumos->groupBy(fn ($k) => $k->producto_id.'|'.$k->reactivo_id)->map(fn ($g) => [
            'examen' => $g->first()->examen, 'reactivo' => $g->first()->reactivo, 'unidad' => $g->first()->unidad,
            'pruebas' => $g->pluck('solicitud_laboratorio_item_id')->unique()->count(),
            'cantidad' => round($g->sum('cantidad'), 4),
            'valor' => round($g->sum(fn ($k) => $k->cantidad * (float) $k->costo_unitario), 2),
        ])->sortBy([['examen', 'asc'], ['reactivo', 'asc']])->values()->all();
        $total = round(array_sum(array_column($porReactivo, 'valor')), 2);

        return [
            'titulo' => 'CONSUMO DE REACTIVOS POR PERÍODO',
            'subtitulo' => self::periodo($inicio, $fin),
            'orientacion' => 'portrait',
            'resumen' => [['Pruebas con consumo', $consumos->pluck('solicitud_laboratorio_item_id')->unique()->count(), 'numero'], ['Valor consumido (Bs.)', $total, 'moneda']],
            'secciones' => [
                ['titulo' => 'Por reactivo', 'columnas' => [['codigo', 'Código', 'texto'], ['reactivo', 'Reactivo', 'texto'], ['unidad', 'Unidad', 'texto'],
                    ['pruebas', 'Pruebas', 'numero'], ['cantidad', 'Cantidad', 'numero'], ['sin_lote', 'De ella, sin lote', 'numero'], ['valor', 'Valor (Bs.)', 'moneda']],
                    'filas' => $porReactivo, 'totales' => ['valor' => $total]],
                ['titulo' => 'Por examen', 'columnas' => [['examen', 'Examen', 'texto'], ['reactivo', 'Reactivo', 'texto'], ['unidad', 'Unidad', 'texto'],
                    ['pruebas', 'Pruebas', 'numero'], ['cantidad', 'Cantidad', 'numero'], ['valor', 'Valor (Bs.)', 'moneda']],
                    'filas' => $porExamen, 'totales' => ['valor' => $total]],
            ],
            'notas' => ['Consumos vigentes registrados por las solicitudes en el período (los revertidos no se cuentan). Valor al costo del lote; los faltantes sin lote, a 0.'],
        ];
    }

    /** Compras activas en un período, por proveedor y en detalle (incluye las aperturas). */
    public static function compras(string $desde, string $hasta, ?int $proveedorId = null): array
    {
        [$inicio, $fin] = self::rango($desde, $hasta);
        $compras = DB::table('lab_compras as c')
            ->leftJoin('proveedores as p', 'p.id', '=', 'c.proveedor_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->whereNull('c.deleted_at')->where('c.estado', 'ACTIVO')
            ->whereBetween('c.fecha_hora', [$inicio, $fin])
            ->when($proveedorId, fn ($q) => $q->where('c.proveedor_id', $proveedorId))
            ->orderBy('c.fecha_hora')
            ->get(['c.id', 'c.fecha_hora', 'c.es_apertura', 'c.nro_factura', 'c.tipo_pago', 'c.total', 'p.nombre as proveedor', 'u.name as usuario',
                DB::raw('(SELECT COUNT(*) FROM lab_compra_detalles d WHERE d.lab_compra_id = c.id AND d.deleted_at IS NULL) as lotes')]);
        $nombre = fn ($c) => $c->es_apertura ? 'INVENTARIO INICIAL (APERTURA)' : ($c->proveedor ?: 'SIN PROVEEDOR');

        $detalle = $compras->map(fn ($c) => ['fecha_hora' => $c->fecha_hora, 'documento' => ($c->es_apertura ? 'Apertura #' : 'Compra #').$c->id,
            'proveedor' => $nombre($c), 'nro_factura' => $c->nro_factura, 'tipo_pago' => $c->es_apertura ? null : $c->tipo_pago,
            'lotes' => (int) $c->lotes, 'usuario' => $c->usuario, 'total' => round((float) $c->total, 2)])->all();
        $porProveedor = $compras->groupBy($nombre)->map(fn ($g, $prov) => ['proveedor' => $prov, 'compras' => $g->count(),
            'lotes' => (int) $g->sum('lotes'), 'total' => round($g->sum('total'), 2)])->sortBy('proveedor')->values()->all();
        $total = round($compras->sum('total'), 2);

        return [
            'titulo' => 'COMPRAS DE LABORATORIO POR PERÍODO',
            'subtitulo' => self::periodo($inicio, $fin),
            'orientacion' => 'portrait',
            'resumen' => [['Compras', $compras->where('es_apertura', false)->count(), 'numero'], ['Aperturas', $compras->where('es_apertura', true)->count(), 'numero'],
                ['Total (Bs.)', $total, 'moneda']],
            'secciones' => [
                ['titulo' => 'Por proveedor', 'columnas' => [['proveedor', 'Proveedor', 'texto'], ['compras', 'Compras', 'numero'], ['lotes', 'Lotes', 'numero'],
                    ['total', 'Total (Bs.)', 'moneda']], 'filas' => $porProveedor, 'totales' => ['total' => $total]],
                ['titulo' => 'Detalle', 'columnas' => [['fecha_hora', 'Fecha', 'fechahora'], ['documento', 'Documento', 'texto'], ['proveedor', 'Proveedor', 'texto'],
                    ['nro_factura', 'Factura', 'texto'], ['tipo_pago', 'Pago', 'texto'], ['lotes', 'Lotes', 'numero'], ['usuario', 'Usuario', 'texto'],
                    ['total', 'Total (Bs.)', 'moneda']], 'filas' => $detalle, 'totales' => ['total' => $total]],
            ],
            'notas' => ['Compras activas (las anuladas no se cuentan). La compra no genera egreso de caja; el tipo de pago es informativo.'],
        ];
    }

    /** Bajas y salidas por uso activas en un período, por motivo y por reactivo. */
    public static function salidas(string $desde, string $hasta): array
    {
        [$inicio, $fin] = self::rango($desde, $hasta);
        $lineas = DB::table('lab_salida_detalles as d')
            ->join('lab_salidas as s', 's.id', '=', 'd.lab_salida_id')
            ->join('reactivos as r', 'r.id', '=', 'd.reactivo_id')
            ->whereNull('s.deleted_at')->where('s.estado', 'ACTIVO')
            ->whereBetween('s.fecha_hora', [$inicio, $fin])
            ->get(['s.id', 's.tipo', 's.motivo', 'r.nombre as reactivo', 'r.unidad', 'd.reactivo_id', 'd.cantidad', 'd.costo_unitario']);
        $tipo = fn ($t) => LabSalida::ETIQUETAS[$t] ?? $t;

        $porMotivo = $lineas->groupBy(fn ($l) => $l->tipo.'|'.$l->motivo)->map(fn ($g) => ['tipo' => $tipo($g->first()->tipo), 'motivo' => $g->first()->motivo,
            'registros' => $g->pluck('id')->unique()->count(), 'costo' => round($g->sum(fn ($l) => $l->cantidad * $l->costo_unitario), 2)])
            ->sortBy([['tipo', 'asc'], ['motivo', 'asc']])->values()->all();
        $porReactivo = $lineas->groupBy(fn ($l) => $l->tipo.'|'.$l->motivo.'|'.$l->reactivo_id)->map(fn ($g) => ['tipo' => $tipo($g->first()->tipo),
            'motivo' => $g->first()->motivo, 'reactivo' => $g->first()->reactivo, 'unidad' => $g->first()->unidad,
            'cantidad' => round($g->sum('cantidad'), 4), 'costo' => round($g->sum(fn ($l) => $l->cantidad * $l->costo_unitario), 2)])
            ->sortBy([['tipo', 'asc'], ['motivo', 'asc'], ['reactivo', 'asc']])->values()->all();
        $total = round(array_sum(array_column($porMotivo, 'costo')), 2);

        return [
            'titulo' => 'BAJAS Y SALIDAS POR USO DE LABORATORIO',
            'subtitulo' => self::periodo($inicio, $fin),
            'orientacion' => 'portrait',
            'resumen' => [['Registros', $lineas->pluck('id')->unique()->count(), 'numero'], ['Costo total (Bs.)', $total, 'moneda']],
            'secciones' => [
                ['titulo' => 'Por motivo', 'columnas' => [['tipo', 'Tipo', 'texto'], ['motivo', 'Motivo', 'texto'], ['registros', 'Registros', 'numero'],
                    ['costo', 'Costo (Bs.)', 'moneda']], 'filas' => $porMotivo, 'totales' => ['costo' => $total]],
                ['titulo' => 'Por reactivo / insumo', 'columnas' => [['tipo', 'Tipo', 'texto'], ['motivo', 'Motivo', 'texto'], ['reactivo', 'Reactivo / insumo', 'texto'],
                    ['cantidad', 'Cantidad', 'numero'], ['unidad', 'Unidad', 'texto'], ['costo', 'Costo (Bs.)', 'moneda']], 'filas' => $porReactivo, 'totales' => ['costo' => $total]],
            ],
            'notas' => ['Salidas activas (las anuladas no se cuentan), valorizadas al costo del lote.'],
        ];
    }

    /** Kardex de un reactivo en el formato común. */
    public static function kardex(Reactivo $reactivo, string $desde, string $hasta): array
    {
        $k = KardexLaboratorio::kardex($reactivo, $desde, $hasta);

        return [
            'titulo' => 'KARDEX DE '.$reactivo->nombre,
            'subtitulo' => self::periodo(Carbon::parse($k['desde']), Carbon::parse($k['hasta'])).' · Unidad: '.$reactivo->unidad.($reactivo->codigo ? ' · Código: '.$reactivo->codigo : ''),
            'orientacion' => 'landscape',
            'resumen' => [['Saldo inicial', $k['saldo_inicial'], 'numero'], ['Entradas', $k['total_entradas'], 'numero'], ['Salidas', $k['total_salidas'], 'numero'],
                ['Saldo final', $k['saldo_final'], 'numero'], ['Valor inicial (Bs.)', $k['valor_inicial'], 'moneda'], ['Valor final (Bs.)', $k['valor_final'], 'moneda']],
            'secciones' => [[
                'titulo' => 'Movimientos',
                'columnas' => [['fecha', 'Fecha', 'fechahora'], ['tipo', 'Movimiento', 'texto'], ['documento', 'Documento', 'texto'], ['detalle', 'Detalle', 'texto'],
                    ['lote', 'Lote', 'texto'], ['fecha_vencimiento', 'Vence', 'fecha'], ['entrada', 'Entrada', 'numero'], ['salida', 'Salida', 'numero'],
                    ['saldo', 'Saldo', 'numero'], ['costo_unitario', 'Costo unit.', 'numero'], ['valor', 'Valor (Bs.)', 'moneda'],
                    ['saldo_valorizado', 'Saldo valorizado (Bs.)', 'moneda'], ['usuario', 'Usuario', 'texto']],
                'filas' => $k['movimientos'],
                'totales' => ['entrada' => $k['total_entradas'], 'salida' => $k['total_salidas']],
            ]],
            'notas' => ['Saldo acumulado desde el saldo inicial del período. Los consumos sin lote (faltantes) restan unidades con costo 0.'],
            'datos' => ['saldo_final' => $k['saldo_final'], 'valor_final' => $k['valor_final']],
        ];
    }

    private static function rango(string $desde, string $hasta): array
    {
        return [Carbon::createFromFormat('!Y-m-d', $desde)->format('Y-m-d H:i:s'), Carbon::createFromFormat('!Y-m-d', $hasta)->endOfDay()->format('Y-m-d H:i:s')];
    }

    private static function periodo($inicio, $fin): string
    {
        return 'Del '.Carbon::parse($inicio)->format('d/m/Y').' al '.Carbon::parse($fin)->format('d/m/Y');
    }
}
