<?php

namespace App\Services;

use App\Models\Reactivo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Movimientos de inventario de laboratorio (Fase 5): la base del kardex y del
 * inventario valorizado a una fecha. Cada movimiento afecta a un lote (o a
 * «sin lote» para los faltantes) con una entrada o una salida en la unidad del
 * reactivo, valorizado al costo unitario del lote (los faltantes, a 0).
 *
 *   Ingreso      APERTURA / COMPRA (fecha de la compra)
 *   Egreso       ANULACIÓN DE COMPRA (anulado_en; la compra ya no aporta saldo)
 *   Egreso       CONSUMO (fecha_hora del consumo)
 *   Ingreso      REVERSIÓN DE CONSUMO (revertido_en)
 *   Egreso       BAJA / SALIDA POR USO (fecha_hora de la salida)
 *   Ingreso      ANULACIÓN DE BAJA / ANULACIÓN DE SALIDA (anulado_en)
 *
 * Con todos los movimientos hasta hoy, el saldo coincide con StockLaboratorio
 * (lotes de compras activas − consumos y salidas activos − faltantes activos).
 * Los lotes o compras eliminados (soft delete) no se cuentan, igual que allí.
 */
class KardexLaboratorio
{
    /** Orden dentro del mismo instante: primero lo que entra. */
    private const ORDEN = [
        'APERTURA' => 1, 'COMPRA' => 1, 'REVERSIÓN DE CONSUMO' => 2, 'ANULACIÓN DE BAJA' => 2, 'ANULACIÓN DE SALIDA POR USO' => 2,
        'CONSUMO' => 3, 'BAJA' => 3, 'SALIDA POR USO' => 3, 'ANULACIÓN DE COMPRA' => 4,
    ];

    /**
     * Movimientos (opcionalmente de un reactivo) hasta $hasta inclusive, ordenados.
     * Cada fila: fecha, tipo, reactivo_id, lote_id, lote, fecha_vencimiento,
     * documento, detalle, usuario, entrada, salida, costo_unitario.
     */
    public static function movimientos(?int $reactivoId = null, ?Carbon $hasta = null): Collection
    {
        $hasta ??= now();
        $limite = $hasta->format('Y-m-d H:i:s');
        $filas = collect();
        $usuarios = DB::table('users')->pluck('name', 'id');

        // Lotes (compras y aperturas) y anulaciones de compras.
        $lotes = DB::table('lab_compra_detalles as d')
            ->join('lab_compras as c', 'c.id', '=', 'd.lab_compra_id')
            ->leftJoin('proveedores as p', 'p.id', '=', 'c.proveedor_id')
            ->whereNull('d.deleted_at')->whereNull('c.deleted_at')
            ->when($reactivoId, fn ($q) => $q->where('d.reactivo_id', $reactivoId))
            ->get(['d.id', 'd.reactivo_id', 'd.lote', 'd.fecha_vencimiento', 'd.cantidad', 'd.costo_unitario', 'd.presentacion',
                'c.id as compra_id', 'c.fecha_hora', 'c.es_apertura', 'c.estado', 'c.anulado_en', 'c.anulado_por_id', 'c.motivo_anulacion',
                'c.user_id', 'c.nro_factura', 'p.nombre as proveedor']);
        $lotesPorId = $lotes->keyBy('id');
        foreach ($lotes as $l) {
            $base = ['reactivo_id' => (int) $l->reactivo_id, 'lote_id' => (int) $l->id, 'lote' => $l->lote, 'fecha_vencimiento' => $l->fecha_vencimiento,
                'costo_unitario' => (float) $l->costo_unitario];
            $documento = ($l->es_apertura ? 'Apertura #' : 'Compra #').$l->compra_id;
            $filas->push($base + ['fecha' => $l->fecha_hora, 'tipo' => $l->es_apertura ? 'APERTURA' : 'COMPRA', 'documento' => $documento,
                'detalle' => trim(($l->proveedor ?: ($l->es_apertura ? 'Inventario inicial' : 'Sin proveedor')).($l->nro_factura ? ' · Fact. '.$l->nro_factura : '').' · '.$l->presentacion),
                'usuario' => $usuarios[$l->user_id] ?? null, 'entrada' => (float) $l->cantidad, 'salida' => 0.0]);
            if ($l->estado === 'ANULADO' && $l->anulado_en) {
                $filas->push($base + ['fecha' => $l->anulado_en, 'tipo' => 'ANULACIÓN DE COMPRA', 'documento' => $documento,
                    'detalle' => $l->motivo_anulacion, 'usuario' => $usuarios[$l->anulado_por_id] ?? null, 'entrada' => 0.0, 'salida' => (float) $l->cantidad]);
            }
        }

        // Consumos (con lote vigente o sin lote) y sus reversiones.
        $consumos = DB::table('lab_consumos as k')
            ->leftJoin('solicitudes as s', 's.id', '=', 'k.solicitude_id')
            ->leftJoin('productos as pr', 'pr.id', '=', 'k.producto_id')
            ->when($reactivoId, fn ($q) => $q->where('k.reactivo_id', $reactivoId))
            ->get(['k.id', 'k.reactivo_id', 'k.lab_compra_detalle_id', 'k.cantidad', 'k.fecha_hora', 'k.user_id', 'k.estado', 'k.revertido_en',
                'k.revertido_por_id', 'k.motivo_reversion', 's.codigo_solicitud', 'pr.nombre as examen']);
        foreach ($consumos as $k) {
            $lote = $k->lab_compra_detalle_id ? $lotesPorId->get($k->lab_compra_detalle_id) : null;
            if ($k->lab_compra_detalle_id && ! $lote) {
                continue; // lote eliminado: fuera del inventario, como en StockLaboratorio
            }
            $base = ['reactivo_id' => (int) $k->reactivo_id, 'lote_id' => $lote ? (int) $lote->id : null, 'lote' => $lote ? $lote->lote : 'SIN LOTE',
                'fecha_vencimiento' => $lote?->fecha_vencimiento, 'costo_unitario' => $lote ? (float) $lote->costo_unitario : 0.0,
                'documento' => $k->codigo_solicitud ?: 'Solicitud'];
            $filas->push($base + ['fecha' => $k->fecha_hora, 'tipo' => 'CONSUMO', 'detalle' => $k->examen.($lote ? '' : ' · faltante (sin lote)'),
                'usuario' => $usuarios[$k->user_id] ?? null, 'entrada' => 0.0, 'salida' => (float) $k->cantidad]);
            if ($k->estado === 'REVERTIDO' && $k->revertido_en) {
                $filas->push($base + ['fecha' => $k->revertido_en, 'tipo' => 'REVERSIÓN DE CONSUMO', 'detalle' => $k->examen.' · '.$k->motivo_reversion,
                    'usuario' => $usuarios[$k->revertido_por_id] ?? null, 'entrada' => (float) $k->cantidad, 'salida' => 0.0]);
            }
        }

        // Bajas y salidas por uso, y sus anulaciones.
        $salidas = DB::table('lab_salida_detalles as sd')
            ->join('lab_salidas as s', 's.id', '=', 'sd.lab_salida_id')
            ->whereNull('s.deleted_at')
            ->when($reactivoId, fn ($q) => $q->where('sd.reactivo_id', $reactivoId))
            ->get(['sd.reactivo_id', 'sd.lab_compra_detalle_id', 'sd.cantidad', 's.id as salida_id', 's.tipo', 's.motivo', 's.observacion',
                's.fecha_hora', 's.user_id', 's.estado', 's.anulado_en', 's.anulado_por_id', 's.motivo_anulacion']);
        foreach ($salidas as $s) {
            $lote = $lotesPorId->get($s->lab_compra_detalle_id);
            if (! $lote) {
                continue;
            }
            $tipo = $s->tipo === 'BAJA' ? 'BAJA' : 'SALIDA POR USO';
            $base = ['reactivo_id' => (int) $s->reactivo_id, 'lote_id' => (int) $lote->id, 'lote' => $lote->lote, 'fecha_vencimiento' => $lote->fecha_vencimiento,
                'costo_unitario' => (float) $lote->costo_unitario, 'documento' => ($tipo === 'BAJA' ? 'Baja #' : 'Salida #').$s->salida_id];
            $filas->push($base + ['fecha' => $s->fecha_hora, 'tipo' => $tipo, 'detalle' => trim($s->motivo.($s->observacion ? ' · '.$s->observacion : '')),
                'usuario' => $usuarios[$s->user_id] ?? null, 'entrada' => 0.0, 'salida' => (float) $s->cantidad]);
            if ($s->estado === 'ANULADO' && $s->anulado_en) {
                $filas->push($base + ['fecha' => $s->anulado_en, 'tipo' => 'ANULACIÓN DE '.$tipo, 'detalle' => $s->motivo_anulacion,
                    'usuario' => $usuarios[$s->anulado_por_id] ?? null, 'entrada' => (float) $s->cantidad, 'salida' => 0.0]);
            }
        }

        return $filas
            ->map(fn ($f) => ['fecha' => Carbon::parse($f['fecha'])->format('Y-m-d H:i:s')] + $f)
            ->filter(fn ($f) => $f['fecha'] <= $limite)
            ->sortBy([fn ($a, $b) => [$a['fecha'], self::ORDEN[$a['tipo']] ?? 9] <=> [$b['fecha'], self::ORDEN[$b['tipo']] ?? 9]])
            ->values();
    }

    /** Kardex de un reactivo entre dos fechas (Y-m-d, ambas incluidas), con saldo acumulado en unidades y valorizado. */
    public static function kardex(Reactivo $reactivo, string $desde, string $hasta): array
    {
        $inicio = Carbon::createFromFormat('!Y-m-d', $desde);
        $fin = Carbon::createFromFormat('!Y-m-d', $hasta)->endOfDay();
        $todos = self::movimientos($reactivo->id, $fin);
        $antes = $todos->filter(fn ($m) => $m['fecha'] < $inicio->format('Y-m-d H:i:s'));
        $saldo = round($antes->sum(fn ($m) => $m['entrada'] - $m['salida']), 4);
        $valor = round($antes->sum(fn ($m) => ($m['entrada'] - $m['salida']) * $m['costo_unitario']), 4);
        $saldoInicial = $saldo;
        $valorInicial = $valor;

        $filas = $todos->filter(fn ($m) => $m['fecha'] >= $inicio->format('Y-m-d H:i:s'))->values()->map(function ($m) use (&$saldo, &$valor) {
            $neto = $m['entrada'] - $m['salida'];
            $saldo = round($saldo + $neto, 4);
            $valor = round($valor + $neto * $m['costo_unitario'], 4);

            return $m + ['valor' => round($neto * $m['costo_unitario'], 4), 'saldo' => $saldo, 'saldo_valorizado' => $valor];
        });

        return [
            'reactivo' => $reactivo,
            'desde' => $inicio->toDateString(),
            'hasta' => $fin->toDateString(),
            'saldo_inicial' => $saldoInicial,
            'valor_inicial' => round($valorInicial, 2),
            'total_entradas' => round($filas->sum('entrada'), 4),
            'total_salidas' => round($filas->sum('salida'), 4),
            'saldo_final' => $saldo,
            'valor_final' => round($valor, 2),
            'movimientos' => $filas->all(),
        ];
    }

    /**
     * Inventario a una fecha: saldo y valor por lote (los lotes en 0 se omiten) y
     * faltantes sin lote por reactivo. Indexado por reactivo_id.
     */
    public static function inventario(Carbon $fecha): Collection
    {
        return self::movimientos(null, $fecha)
            ->groupBy('reactivo_id')
            ->map(function (Collection $movs) {
                $lotes = $movs->groupBy(fn ($m) => $m['lote_id'] ?? 'sin_lote')->map(fn ($m) => [
                    'lote_id' => $m->first()['lote_id'],
                    'lote' => $m->first()['lote'],
                    'fecha_vencimiento' => $m->first()['fecha_vencimiento'],
                    'costo_unitario' => $m->first()['costo_unitario'],
                    'saldo' => round($m->sum(fn ($x) => $x['entrada'] - $x['salida']), 4),
                ])->filter(fn ($l) => abs($l['saldo']) > 0.00005)->values();

                return [
                    'lotes' => $lotes->filter(fn ($l) => $l['lote_id'] !== null)->values()->all(),
                    'sin_lote' => round($lotes->firstWhere('lote_id', null)['saldo'] ?? 0, 4),
                    'saldo' => round($lotes->sum('saldo'), 4),
                    'valor' => round($lotes->sum(fn ($l) => $l['saldo'] * $l['costo_unitario']), 2),
                ];
            });
    }
}
