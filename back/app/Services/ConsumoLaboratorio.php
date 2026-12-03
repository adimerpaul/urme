<?php

namespace App\Services;

use App\Models\Solicitude;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Consumo automático de reactivos por las solicitudes de laboratorio
 * (docs/ANALISIS_COMPRAS_LABORATORIO.md §7.3 y §8, Fase 4).
 *
 * Regla principal: el guardado de la solicitud nunca falla ni cambia por el
 * consumo. Con LAB_COMPRAS_HABILITADO=false no hace nada. Con true, corre en un
 * savepoint dentro de la transacción del guardado: si algo falla, se deshace
 * solo el consumo, se registra el error y se devuelve un aviso.
 *
 * - Un examen (ítem) consume cuando tiene al menos un resultado sin fórmula con
 *   valor no vacío (los valores por defecto cuentan).
 * - Por cada reactivo vinculado al examen con cantidad > 0, se copia la cantidad
 *   por prueba vigente y se asigna FEFO (StockLaboratorio::asignarFefo); lo que
 *   no alcanza queda como consumo sin lote (faltante) y genera un aviso.
 * - Corte: no consume un reactivo si la fecha y hora de la solicitud es anterior
 *   a su apertura (StockLaboratorio::debeDescontar).
 * - Idempotente: un ítem que ya tiene consumos activos no vuelve a consumir. Si
 *   pierde sus resultados o se quita, sus consumos se revierten (el saldo vuelve
 *   al mismo lote).
 */
class ConsumoLaboratorio
{
    public const RESULTADOS_BORRADOS = 'RESULTADOS BORRADOS';

    public const EXAMEN_QUITADO = 'EXAMEN QUITADO';

    public const SOLICITUD_ELIMINADA = 'SOLICITUD ELIMINADA';

    public const SOLICITUD_ANULADA = 'SOLICITUD ANULADA';

    /**
     * Concilia los consumos de la solicitud con sus ítems y resultados actuales.
     * Llamar después de guardar los ítems, dentro de la transacción del guardado.
     *
     * @return string[] avisos para la respuesta (faltantes o error del consumo)
     */
    public static function sincronizar(Solicitude $solicitud, ?int $userId): array
    {
        if (! config('laboratorio.compras_habilitado')) {
            return [];
        }

        return self::seguro(fn () => self::conciliar($solicitud, $userId), $solicitud, $userId, 'GUARDAR');
    }

    /** Revierte todos los consumos activos de la solicitud (eliminación o futura anulación). */
    public static function revertirSolicitud(Solicitude $solicitud, ?int $userId, string $motivo = self::SOLICITUD_ELIMINADA): array
    {
        if (! config('laboratorio.compras_habilitado')) {
            return [];
        }

        return self::seguro(function () use ($solicitud, $userId, $motivo) {
            self::revertir(DB::table('lab_consumos')->where('solicitude_id', $solicitud->id), $userId, $motivo);

            return [];
        }, $solicitud, $userId, 'ELIMINAR');
    }

    /** Ítems (ids) que cuentan como «con resultado cargado». */
    public static function itemsConResultado(array $itemIds): array
    {
        if (! $itemIds) {
            return [];
        }

        return DB::table('solicitud_laboratorio_resultados')
            ->whereIn('solicitud_laboratorio_item_id', $itemIds)
            ->whereNull('deleted_at')
            ->where(fn ($query) => $query->whereNull('formula')->orWhere('formula', ''))
            ->whereNotNull('valor')
            ->whereRaw("TRIM(valor) <> ''")
            ->distinct()
            ->pluck('solicitud_laboratorio_item_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Savepoint propio: un error del consumo deshace solo el consumo, nunca el
     * guardado. El error queda en lab_consumo_errores (alerta de la Fase 5) y se
     * da por resuelto cuando la solicitud vuelve a procesarse sin error.
     */
    private static function seguro(callable $accion, Solicitude $solicitud, ?int $userId, string $operacion): array
    {
        try {
            $avisos = DB::transaction($accion);
            DB::table('lab_consumo_errores')->where('solicitude_id', $solicitud->id)->whereNull('resuelto_en')
                ->update(['resuelto_en' => now(), 'updated_at' => now()]);

            return $avisos;
        } catch (Throwable $e) {
            report($e);
            try {
                DB::table('lab_consumo_errores')->insert([
                    'solicitude_id' => $solicitud->id,
                    'codigo_solicitud' => $solicitud->codigo_solicitud,
                    'operacion' => $operacion,
                    'mensaje' => mb_substr($e->getMessage(), 0, 2000),
                    'user_id' => $userId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (Throwable $registro) {
                report($registro);
            }

            return ["No se pudo registrar el consumo de reactivos de la solicitud {$solicitud->codigo_solicitud}. La solicitud se guardó; avise al administrador."];
        }
    }

    private static function conciliar(Solicitude $solicitud, ?int $userId): array
    {
        $items = DB::table('solicitud_laboratorio_items')
            ->where('solicitude_id', $solicitud->id)
            ->whereNull('deleted_at')
            ->get(['id', 'producto_id']);
        $vigentes = $items->pluck('id')->map(fn ($id) => (int) $id)->all();
        $conResultado = self::itemsConResultado($vigentes);
        $consumoActivo = DB::table('lab_consumos')
            ->where('solicitude_id', $solicitud->id)
            ->where('estado', 'ACTIVO')
            ->distinct()
            ->pluck('solicitud_laboratorio_item_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // 1. Reversiones: ítems quitados o que se quedaron sin resultados.
        foreach ($consumoActivo as $itemId) {
            $motivo = ! in_array($itemId, $vigentes, true) ? self::EXAMEN_QUITADO
                : (! in_array($itemId, $conResultado, true) ? self::RESULTADOS_BORRADOS : null);
            if ($motivo) {
                self::revertir(DB::table('lab_consumos')->where('solicitud_laboratorio_item_id', $itemId), $userId, $motivo);
            }
        }

        // 2. Consumos nuevos: ítems con resultado que todavía no consumieron.
        $pendientes = $items->filter(fn ($item) => in_array((int) $item->id, $conResultado, true) && ! in_array((int) $item->id, $consumoActivo, true));
        if ($pendientes->isEmpty()) {
            return [];
        }
        $vinculos = self::vinculos($pendientes->pluck('producto_id')->unique()->all());
        if ($vinculos->isEmpty()) {
            return [];
        }

        // Lotes de todos los reactivos bloqueados de una vez y en orden: evita bloqueos cruzados.
        DB::table('lab_compra_detalles')->whereIn('reactivo_id', $vinculos->flatten(1)->pluck('reactivo_id')->unique()->sort()->values())
            ->orderBy('id')->lockForUpdate()->pluck('id');

        $fechaSolicitud = Carbon::parse($solicitud->fecha_solicitud->toDateString().' '.substr((string) $solicitud->hora_solicitud, 0, 8));
        $ahora = now();
        $corte = [];
        $faltantes = [];
        foreach ($pendientes as $item) {
            foreach ($vinculos->get($item->producto_id, collect()) as $vinculo) {
                $corte[$vinculo->reactivo_id] ??= StockLaboratorio::debeDescontar($vinculo->reactivo_id, $fechaSolicitud);
                if (! $corte[$vinculo->reactivo_id]) {
                    continue;
                }
                foreach (StockLaboratorio::asignarFefo($vinculo->reactivo_id, (float) $vinculo->cantidad, $ahora) as $linea) {
                    DB::table('lab_consumos')->insert([
                        'reactivo_id' => $vinculo->reactivo_id,
                        'lab_compra_detalle_id' => $linea['lab_compra_detalle_id'],
                        'solicitude_id' => $solicitud->id,
                        'solicitud_laboratorio_item_id' => $item->id,
                        'producto_id' => $item->producto_id,
                        'cantidad_por_prueba' => $vinculo->cantidad,
                        'cantidad' => $linea['cantidad'],
                        'fecha_hora' => $ahora,
                        'user_id' => $userId,
                        'estado' => 'ACTIVO',
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ]);
                    if ($linea['lab_compra_detalle_id'] === null) {
                        $faltantes[$vinculo->reactivo_id] = [
                            'nombre' => $vinculo->nombre,
                            'unidad' => $vinculo->unidad,
                            'cantidad' => ($faltantes[$vinculo->reactivo_id]['cantidad'] ?? 0) + $linea['cantidad'],
                        ];
                    }
                }
            }
        }

        return array_values(array_map(fn ($f) => sprintf('Stock insuficiente de %s: faltan %s %s (registrado como consumo sin lote).',
            $f['nombre'], rtrim(rtrim(number_format($f['cantidad'], 4, '.', ''), '0'), '.'), $f['unidad']), $faltantes));
    }

    /** Vínculos examen → reactivo con cantidad > 0 (reactivos no eliminados), por producto_id. */
    private static function vinculos(array $productoIds): Collection
    {
        return DB::table('servicio_laboratorio_reactivos as v')
            ->join('reactivos as r', 'r.id', '=', 'v.reactivo_id')
            ->whereIn('v.producto_id', $productoIds)
            ->whereNull('v.deleted_at')
            ->whereNull('r.deleted_at')
            ->where('v.cantidad', '>', 0)
            ->orderBy('v.reactivo_id')
            ->get(['v.producto_id', 'v.reactivo_id', 'v.cantidad', 'r.nombre', 'r.unidad'])
            ->groupBy('producto_id');
    }

    private static function revertir($consulta, ?int $userId, string $motivo): void
    {
        $consulta->where('estado', 'ACTIVO')->update([
            'estado' => 'REVERTIDO',
            'revertido_en' => now(),
            'revertido_por_id' => $userId,
            'motivo_reversion' => $motivo,
            'updated_at' => now(),
        ]);
    }
}
