<?php

namespace App\Services;

use App\Models\Reactivo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Alertas del inventario de laboratorio (Fase 5), para la pantalla y la campana:
 * por vencer, vencidos con saldo, bajo el mínimo, faltantes sin lote, errores
 * del consumo automático y solicitudes que no consumieron por el corte de apertura.
 */
class AlertasLaboratorio
{
    public static function todas(int $dias = 30): array
    {
        $secciones = [
            'por_vencer' => self::porVencer($dias),
            'vencidos' => self::vencidos(),
            'bajo_minimo' => self::bajoMinimo(),
            'faltantes' => self::faltantes(),
            'errores' => self::errores(),
            'fuera_de_corte' => self::fueraDeCorte(),
        ];

        return ['dias' => $dias, 'secciones' => $secciones, 'total' => array_sum(array_map('count', $secciones))];
    }

    /** Lotes con saldo que vencen entre hoy y hoy + $dias. */
    public static function porVencer(int $dias): array
    {
        $hoy = now()->toDateString();

        return self::lotesConSaldo()
            ->filter(fn ($l) => $l->fecha_vencimiento && $l->fecha_vencimiento >= $hoy && $l->fecha_vencimiento <= now()->addDays($dias)->toDateString())
            ->map(fn ($l) => self::lote($l))->values()->all();
    }

    /** Lotes vencidos que todavía tienen saldo (corresponde darlos de baja). */
    public static function vencidos(): array
    {
        $hoy = now()->toDateString();

        return self::lotesConSaldo()->filter(fn ($l) => $l->fecha_vencimiento && $l->fecha_vencimiento < $hoy)
            ->map(fn ($l) => self::lote($l))->values()->all();
    }

    /** Reactivos activos con inventario iniciado y stock calculado en o bajo su mínimo (o negativo). */
    public static function bajoMinimo(): array
    {
        $stock = StockLaboratorio::stockPorReactivo();

        return Reactivo::whereIn('id', $stock->keys())->where('estado', 'ACTIVO')->orderBy('nombre')->get()
            ->filter(fn ($r) => $stock[$r->id] < 0 || ((float) $r->stock_minimo > 0 && $stock[$r->id] <= (float) $r->stock_minimo))
            ->map(fn ($r) => ['reactivo_id' => $r->id, 'reactivo' => $r->nombre, 'unidad' => $r->unidad, 'tipo' => $r->tipo,
                'stock' => $stock[$r->id], 'stock_minimo' => (float) $r->stock_minimo])->values()->all();
    }

    /** Consumos sin lote vigentes, por reactivo. */
    public static function faltantes(): array
    {
        return DB::table('lab_consumos as k')->join('reactivos as r', 'r.id', '=', 'k.reactivo_id')
            ->whereNull('k.lab_compra_detalle_id')->where('k.estado', 'ACTIVO')
            ->groupBy('k.reactivo_id', 'r.nombre', 'r.unidad')
            ->selectRaw('k.reactivo_id, r.nombre as reactivo, r.unidad, SUM(k.cantidad) as cantidad, COUNT(*) as consumos, MAX(k.fecha_hora) as ultimo')
            ->orderBy('r.nombre')->get()
            ->map(fn ($f) => ['reactivo_id' => (int) $f->reactivo_id, 'reactivo' => $f->reactivo, 'unidad' => $f->unidad,
                'cantidad' => round((float) $f->cantidad, 4), 'consumos' => (int) $f->consumos, 'ultimo' => $f->ultimo])->all();
    }

    /** Errores del consumo automático no resueltos (se resuelven al volver a guardar la solicitud sin error). */
    public static function errores(): array
    {
        return DB::table('lab_consumo_errores as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->whereNull('e.resuelto_en')->orderByDesc('e.id')->limit(200)
            ->get(['e.id', 'e.solicitude_id', 'e.codigo_solicitud', 'e.operacion', 'e.mensaje', 'e.created_at', 'u.name as usuario'])
            ->map(fn ($e) => ['id' => (int) $e->id, 'solicitude_id' => $e->solicitude_id, 'codigo_solicitud' => $e->codigo_solicitud,
                'operacion' => $e->operacion, 'mensaje' => mb_substr($e->mensaje, 0, 300), 'fecha' => $e->created_at, 'usuario' => $e->usuario])->all();
    }

    /**
     * Solicitudes registradas después de la apertura de un reactivo pero con fecha
     * anterior a ella: por el corte no consumieron ese reactivo (para control).
     * Solo exámenes con resultado cargado y vínculo con cantidad > 0, sin consumo vigente.
     */
    public static function fueraDeCorte(): array
    {
        $aperturas = DB::table('lab_compra_detalles as d')->join('lab_compras as c', 'c.id', '=', 'd.lab_compra_id')
            ->whereNull('d.deleted_at')->whereNull('c.deleted_at')->where('c.estado', 'ACTIVO')->where('c.es_apertura', true)
            ->groupBy('d.reactivo_id')->selectRaw('d.reactivo_id, MIN(c.fecha_hora) as apertura')->pluck('apertura', 'reactivo_id');
        if ($aperturas->isEmpty()) {
            return [];
        }
        $items = DB::table('solicitud_laboratorio_items as i')
            ->join('solicitudes as s', 's.id', '=', 'i.solicitude_id')
            ->join('servicio_laboratorio_reactivos as v', 'v.producto_id', '=', 'i.producto_id')
            ->join('reactivos as r', 'r.id', '=', 'v.reactivo_id')
            ->whereNull('i.deleted_at')->whereNull('s.deleted_at')->whereNull('v.deleted_at')->where('v.cantidad', '>', 0)
            ->whereIn('v.reactivo_id', $aperturas->keys())
            ->where('s.created_at', '>=', $aperturas->min())
            ->get(['i.id as item_id', 'i.producto_nombre', 's.id as solicitude_id', 's.codigo_solicitud', 's.fecha_solicitud', 's.hora_solicitud',
                's.created_at', 'v.reactivo_id', 'r.nombre as reactivo']);
        $conResultado = ConsumoLaboratorio::itemsConResultado($items->pluck('item_id')->unique()->values()->all());
        $consumidos = DB::table('lab_consumos')->where('estado', 'ACTIVO')->whereIn('solicitud_laboratorio_item_id', $items->pluck('item_id'))
            ->get(['solicitud_laboratorio_item_id', 'reactivo_id'])->map(fn ($c) => $c->solicitud_laboratorio_item_id.'|'.$c->reactivo_id)->all();

        return $items->filter(function ($i) use ($aperturas, $conResultado, $consumidos) {
            $apertura = Carbon::parse($aperturas[$i->reactivo_id]);
            $fecha = Carbon::parse(Carbon::parse($i->fecha_solicitud)->toDateString().' '.substr((string) $i->hora_solicitud, 0, 8));

            return Carbon::parse($i->created_at)->gte($apertura) && $fecha->lt($apertura)
                && in_array((int) $i->item_id, $conResultado, true) && ! in_array($i->item_id.'|'.$i->reactivo_id, $consumidos, true);
        })->map(fn ($i) => ['solicitude_id' => (int) $i->solicitude_id, 'codigo_solicitud' => $i->codigo_solicitud,
            'fecha_solicitud' => Carbon::parse($i->fecha_solicitud)->toDateString().' '.substr((string) $i->hora_solicitud, 0, 5),
            'registrada' => Carbon::parse($i->created_at)->format('Y-m-d H:i'), 'examen' => $i->producto_nombre, 'reactivo' => $i->reactivo,
            'apertura' => Carbon::parse($aperturas[$i->reactivo_id])->format('Y-m-d H:i')])->values()->all();
    }

    private static function lotesConSaldo()
    {
        $nombres = DB::table('reactivos')->pluck('nombre', 'id');

        return StockLaboratorio::lotesQuery()->whereRaw(StockLaboratorio::saldoSql().' > 0')->get()
            ->each(fn ($l) => $l->reactivo = $nombres[$l->reactivo_id] ?? '');
    }

    private static function lote($l): array
    {
        return ['lote_id' => (int) $l->id, 'reactivo_id' => (int) $l->reactivo_id, 'reactivo' => $l->reactivo, 'lote' => $l->lote ?: 'SIN LOTE',
            'fecha_vencimiento' => $l->fecha_vencimiento, 'dias' => (int) now()->startOfDay()->diffInDays(Carbon::parse($l->fecha_vencimiento), false),
            'saldo' => round((float) $l->saldo, 4), 'lab_compra_id' => (int) $l->lab_compra_id];
    }
}
