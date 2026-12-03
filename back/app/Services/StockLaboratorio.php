<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Fuente única del stock de laboratorio (docs/ANALISIS_COMPRAS_LABORATORIO.md §8).
 * Un lote es una fila de `lab_compra_detalles`.
 *
 *   saldo del lote     = cantidad − consumos ACTIVO − salidas ACTIVO
 *                        (0 si el lote o su compra están borrados o la compra no está ACTIVO)
 *   stock del reactivo = Σ saldos de sus lotes − consumos ACTIVO sin lote (faltantes)
 *
 * A diferencia de StockLote (farmacia), el filtro de compra activa está aquí
 * dentro: ninguna pantalla debe calcular el saldo por su cuenta.
 *
 * Los métodos *Sql() devuelven fragmentos para selectRaw/whereRaw sobre
 * consultas que ya tienen `lab_compra_detalles` (o su alias) en el FROM o en un JOIN.
 */
class StockLaboratorio
{
    /** Decimales de las cantidades (decimal 14,4 en la base). */
    private const ESCALA = 4;

    public static function consumidoSql(string $tabla = 'lab_compra_detalles'): string
    {
        return "(SELECT COALESCE(SUM(lc.cantidad), 0)
            FROM lab_consumos lc
            WHERE lc.lab_compra_detalle_id = {$tabla}.id
              AND lc.estado = 'ACTIVO')";
    }

    public static function salidoSql(string $tabla = 'lab_compra_detalles'): string
    {
        return "(SELECT COALESCE(SUM(lsd.cantidad), 0)
            FROM lab_salida_detalles lsd
            INNER JOIN lab_salidas ls ON ls.id = lsd.lab_salida_id
            WHERE lsd.lab_compra_detalle_id = {$tabla}.id
              AND ls.deleted_at IS NULL
              AND ls.estado = 'ACTIVO')";
    }

    /** Saldo del lote sin el filtro de compra: usar solo sobre lotesQuery(). */
    public static function saldoSql(string $tabla = 'lab_compra_detalles'): string
    {
        return "({$tabla}.cantidad - ".self::consumidoSql($tabla).' - '.self::salidoSql($tabla).')';
    }

    /**
     * Lotes vigentes (lote y compra sin borrar, compra ACTIVO) con su saldo,
     * en orden FEFO: vencimiento más próximo primero, los sin vencimiento al
     * final; a igual vencimiento, la compra más antigua.
     * Columnas: los de `lab_compra_detalles` + compra_fecha_hora, es_apertura,
     * consumido, salido y saldo.
     */
    public static function lotesQuery(?int $reactivoId = null): Builder
    {
        return DB::table('lab_compra_detalles')
            ->join('lab_compras', 'lab_compras.id', '=', 'lab_compra_detalles.lab_compra_id')
            ->whereNull('lab_compra_detalles.deleted_at')
            ->whereNull('lab_compras.deleted_at')
            ->where('lab_compras.estado', 'ACTIVO')
            ->when($reactivoId, fn ($query) => $query->where('lab_compra_detalles.reactivo_id', $reactivoId))
            ->select('lab_compra_detalles.*', 'lab_compras.fecha_hora as compra_fecha_hora', 'lab_compras.es_apertura')
            ->selectRaw(self::consumidoSql().' as consumido')
            ->selectRaw(self::salidoSql().' as salido')
            ->selectRaw(self::saldoSql().' as saldo')
            ->orderByRaw('CASE WHEN lab_compra_detalles.fecha_vencimiento IS NULL THEN 1 ELSE 0 END')
            ->orderBy('lab_compra_detalles.fecha_vencimiento')
            ->orderBy('lab_compras.fecha_hora')
            ->orderBy('lab_compra_detalles.id');
    }

    /** Saldo actual de un lote; 0 si el lote o su compra no están vigentes. */
    public static function saldoLote(int $loteId): float
    {
        // first() y no value('saldo'): value() reemplaza el select y perdería el cálculo.
        $lote = self::lotesQuery()->where('lab_compra_detalles.id', $loteId)->first();

        return $lote ? self::redondear($lote->saldo) : 0.0;
    }

    /** Consumos ACTIVO sin lote (faltantes), por reactivo_id. */
    public static function faltantesPorReactivo(?array $reactivoIds = null): Collection
    {
        return DB::table('lab_consumos')
            ->whereNull('lab_compra_detalle_id')
            ->where('estado', 'ACTIVO')
            ->when($reactivoIds !== null, fn ($query) => $query->whereIn('reactivo_id', $reactivoIds))
            ->groupBy('reactivo_id')
            ->selectRaw('reactivo_id, SUM(cantidad) as cantidad')
            ->pluck('cantidad', 'reactivo_id')
            ->map(fn ($cantidad) => self::redondear($cantidad));
    }

    /**
     * Stock por reactivo_id: Σ saldos de lotes vigentes − faltantes. Puede ser
     * negativo si hay faltantes. Solo trae los reactivos con lotes o faltantes.
     */
    public static function stockPorReactivo(?array $reactivoIds = null): Collection
    {
        $lotes = DB::query()
            ->fromSub(self::lotesQuery()->reorder()
                ->when($reactivoIds !== null, fn ($query) => $query->whereIn('lab_compra_detalles.reactivo_id', $reactivoIds)), 'lotes')
            ->groupBy('reactivo_id')
            ->selectRaw('reactivo_id, SUM(saldo) as saldo')
            ->pluck('saldo', 'reactivo_id');
        $faltantes = self::faltantesPorReactivo($reactivoIds);

        return $lotes->keys()->merge($faltantes->keys())->unique()
            ->mapWithKeys(fn ($id) => [$id => self::redondear(($lotes[$id] ?? 0) - ($faltantes[$id] ?? 0))]);
    }

    /** Vencimiento más próximo entre los lotes con saldo, por reactivo_id (Y-m-d). */
    public static function proximoVencimientoPorReactivo(?array $reactivoIds = null): Collection
    {
        return DB::query()
            ->fromSub(self::lotesQuery()->reorder()
                ->when($reactivoIds !== null, fn ($query) => $query->whereIn('lab_compra_detalles.reactivo_id', $reactivoIds)), 'lotes')
            ->where('saldo', '>', 0)
            ->whereNotNull('fecha_vencimiento')
            ->groupBy('reactivo_id')
            ->selectRaw('reactivo_id, MIN(fecha_vencimiento) as vence')
            ->pluck('vence', 'reactivo_id')
            ->map(fn ($fecha) => substr((string) $fecha, 0, 10));
    }

    /**
     * Estado del stock calculado de un reactivo: SIN INVENTARIO (sin lotes ni
     * faltantes), NEGATIVO, SIN STOCK, BAJO MÍNIMO u OK.
     */
    public static function estadoStock(?float $stock, float $minimo): string
    {
        return match (true) {
            $stock === null => 'SIN INVENTARIO',
            $stock < 0 => 'NEGATIVO',
            $stock == 0 => 'SIN STOCK',
            $minimo > 0 && $stock <= $minimo => 'BAJO MÍNIMO',
            default => 'OK',
        };
    }

    public static function stockReactivo(int $reactivoId): float
    {
        return self::stockPorReactivo([$reactivoId])->get($reactivoId, 0.0);
    }

    /**
     * Lotes con saldo que se pueden consumir en $fecha, en orden FEFO. Los
     * vencidos (vencimiento anterior al día de $fecha) no se ofrecen: se dan de baja.
     */
    public static function lotesDisponibles(int $reactivoId, $fecha = null): Collection
    {
        $dia = Carbon::parse($fecha ?? now())->toDateString();

        return self::lotesQuery($reactivoId)
            ->where(fn ($query) => $query->whereNull('lab_compra_detalles.fecha_vencimiento')
                ->orWhere('lab_compra_detalles.fecha_vencimiento', '>=', $dia))
            ->whereRaw(self::saldoSql().' > 0')
            ->get()
            ->map(function ($lote) {
                $lote->saldo = self::redondear($lote->saldo);

                return $lote;
            });
    }

    /**
     * Reparte $cantidad del reactivo entre sus lotes en orden FEFO. Devuelve
     * [['lab_compra_detalle_id' => id|null, 'cantidad' => x], ...]; la última
     * línea con id null es lo que no alcanzó (faltante). No escribe nada: quien
     * la llama guarda las filas en la misma transacción.
     *
     * Debe llamarse dentro de una transacción: bloquea los lotes del reactivo
     * (lockForUpdate) para que dos consumos simultáneos no usen el mismo saldo.
     */
    public static function asignarFefo(int $reactivoId, float $cantidad, $fecha = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('StockLaboratorio::asignarFefo debe llamarse dentro de una transacción.');
        }
        $pendiente = self::redondear($cantidad);
        if ($pendiente <= 0) {
            return [];
        }

        DB::table('lab_compra_detalles')->where('reactivo_id', $reactivoId)->lockForUpdate()->pluck('id');

        $asignacion = [];
        foreach (self::lotesDisponibles($reactivoId, $fecha) as $lote) {
            $parte = min($pendiente, $lote->saldo);
            $asignacion[] = ['lab_compra_detalle_id' => (int) $lote->id, 'cantidad' => $parte];
            $pendiente = self::redondear($pendiente - $parte);
            if ($pendiente <= 0) {
                return $asignacion;
            }
        }
        $asignacion[] = ['lab_compra_detalle_id' => null, 'cantidad' => $pendiente];

        return $asignacion;
    }

    /**
     * Lotes de la compra con consumos o salidas ACTIVO: si hay alguno, la compra
     * no se puede anular. Devuelve id, reactivo_id, lote, consumido y salido.
     */
    public static function lotesConMovimientos(int $compraId): Collection
    {
        return DB::table('lab_compra_detalles')
            ->where('lab_compra_id', $compraId)
            ->whereNull('deleted_at')
            ->select('id', 'reactivo_id', 'lote')
            ->selectRaw(self::consumidoSql().' as consumido')
            ->selectRaw(self::salidoSql().' as salido')
            ->get()
            ->filter(fn ($lote) => (float) $lote->consumido > 0 || (float) $lote->salido > 0)
            ->values();
    }

    /** Lotes vigentes (lote y compra sin borrar, compra ACTIVO), sin columnas de saldo. */
    private static function lotesVigentes(): Builder
    {
        return DB::table('lab_compra_detalles')
            ->join('lab_compras', 'lab_compras.id', '=', 'lab_compra_detalles.lab_compra_id')
            ->whereNull('lab_compra_detalles.deleted_at')
            ->whereNull('lab_compras.deleted_at')
            ->where('lab_compras.estado', 'ACTIVO');
    }

    /** De los reactivos dados, los que ya tienen algún lote vigente. */
    public static function reactivosConLotes(array $reactivoIds): array
    {
        return self::lotesVigentes()
            ->whereIn('lab_compra_detalles.reactivo_id', $reactivoIds)
            ->distinct()
            ->pluck('lab_compra_detalles.reactivo_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Corte de consumo (docs/ANALISIS_COMPRAS_LABORATORIO.md §7.3): momento desde
     * el que el reactivo descuenta. Es la fecha de su compra de apertura vigente
     * (el conteo físico ya incluye lo consumido antes); sin apertura, la de su
     * primera compra activa; sin lotes vigentes, null (todavía no descuenta).
     */
    public static function inicioInventario(int $reactivoId): ?Carbon
    {
        $fecha = self::fechaApertura($reactivoId)
            ?? self::lotesVigentes()->where('lab_compra_detalles.reactivo_id', $reactivoId)->min('lab_compras.fecha_hora');

        return $fecha ? Carbon::parse($fecha) : null;
    }

    /** Fecha y hora de la compra de apertura vigente del reactivo (el conteo físico), o null. */
    public static function fechaApertura(int $reactivoId): ?Carbon
    {
        $fecha = self::lotesVigentes()
            ->where('lab_compra_detalles.reactivo_id', $reactivoId)
            ->where('lab_compras.es_apertura', true)
            ->min('lab_compras.fecha_hora');

        return $fecha ? Carbon::parse($fecha) : null;
    }

    /** Si una solicitud creada en $creadaEn debe descontar este reactivo (Fase 4). */
    public static function debeDescontar(int $reactivoId, $creadaEn): bool
    {
        $inicio = self::inicioInventario($reactivoId);

        return $inicio !== null && Carbon::parse($creadaEn)->greaterThanOrEqualTo($inicio);
    }

    /**
     * Cálculo de una línea de compra: el lote ingresa en la unidad del reactivo.
     *   cantidad = presentaciones × contenido; total = presentaciones × precio;
     *   costo_unitario = precio ÷ contenido.
     */
    public static function lineaDeCompra(float $presentaciones, float $contenido, float $precio): array
    {
        if ($presentaciones <= 0 || $contenido <= 0 || $precio < 0) {
            throw new \InvalidArgumentException('Presentaciones y contenido deben ser mayores que 0, y el precio no puede ser negativo.');
        }

        return [
            'cantidad' => self::redondear($presentaciones * $contenido),
            'total' => round($presentaciones * $precio, 2),
            'costo_unitario' => round($precio / $contenido, 6),
        ];
    }

    private static function redondear($valor): float
    {
        return round((float) $valor, self::ESCALA);
    }
}
