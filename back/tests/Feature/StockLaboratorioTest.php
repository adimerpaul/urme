<?php

use App\Services\StockLaboratorio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Saldo de laboratorio por lote (Fase 1 de docs/ANALISIS_COMPRAS_LABORATORIO.md).
 * Esquema mínimo en SQLite + las migraciones nuevas reales (sin la de permisos):
 * no ejecuta el resto de las migraciones ni toca datos reales.
 */
beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    app('db')->purge('sqlite');

    Schema::create('users', function ($t) {
        $t->id();
        $t->string('name');
        $t->timestamps();
    });
    Schema::create('proveedores', function ($t) {
        $t->id();
        $t->string('nombre');
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('productos', function ($t) {
        $t->id();
        $t->string('nombre');
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('solicitudes', function ($t) {
        $t->id();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('solicitud_laboratorio_items', function ($t) {
        $t->id();
        $t->foreignId('solicitude_id')->constrained('solicitudes');
        $t->timestamps();
        $t->softDeletes();
    });
    // `reactivos` como la crea 2026_09_02_000800, con filas previas a la columna `tipo`.
    Schema::create('reactivos', function ($t) {
        $t->id();
        $t->string('codigo')->nullable();
        $t->string('nombre');
        $t->string('unidad', 30);
        $t->decimal('stock_actual', 12, 3)->default(0);
        $t->decimal('stock_minimo', 12, 3)->default(0);
        $t->string('estado', 20)->default('ACTIVO');
        $t->text('descripcion')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    DB::table('users')->insert(['id' => 1, 'name' => 'LABORATORISTA']);
    DB::table('reactivos')->insert([
        ['id' => 1, 'codigo' => 'R-1', 'nombre' => 'GLUCOSA', 'unidad' => 'ML', 'stock_actual' => 480, 'stock_minimo' => 50],
        ['id' => 2, 'codigo' => 'R-2', 'nombre' => 'TIRAS DE ORINA', 'unidad' => 'TIRA', 'stock_actual' => 30, 'stock_minimo' => 10],
    ]);
    $this->reactivosAntes = DB::table('reactivos')->orderBy('id')->get()->map(fn ($fila) => (array) $fila)->all();

    foreach (['000100_create_lab_compras_table', '000200_create_lab_compra_detalles_table', '000300_create_lab_consumos_table',
        '000400_create_lab_salidas_tables', '000500_add_tipo_to_reactivos_table'] as $migracion) {
        (require database_path("migrations/2026_11_30_{$migracion}.php"))->up();
    }

    // Una compra con sus lotes: [reactivo, cantidad, vencimiento|null]. Devuelve los ids de los lotes.
    $this->compra = function (array $lotes, string $estado = 'ACTIVO', string $fecha = '2026-11-01 08:00:00', bool $borrada = false): array {
        $compraId = DB::table('lab_compras')->insertGetId(['user_id' => 1, 'fecha_hora' => $fecha, 'estado' => $estado,
            'deleted_at' => $borrada ? now() : null]);

        return array_map(fn ($lote) => DB::table('lab_compra_detalles')->insertGetId([
            'lab_compra_id' => $compraId, 'reactivo_id' => $lote[0], 'presentacion' => 'FRASCO',
            'cantidad_presentaciones' => 1, 'contenido_por_presentacion' => $lote[1], 'cantidad' => $lote[1],
            'fecha_vencimiento' => $lote[2] ?? null,
        ]), $lotes);
    };
    $this->consumo = fn (?int $lote, float $cantidad, string $estado = 'ACTIVO', int $reactivo = 1) => DB::table('lab_consumos')->insertGetId([
        'reactivo_id' => $reactivo, 'lab_compra_detalle_id' => $lote, 'cantidad_por_prueba' => $cantidad, 'cantidad' => $cantidad,
        'fecha_hora' => now(), 'user_id' => 1, 'estado' => $estado,
    ]);
    $this->salida = function (int $lote, float $cantidad, string $estado = 'ACTIVO', bool $borrada = false) {
        $salidaId = DB::table('lab_salidas')->insertGetId(['tipo' => 'USO', 'motivo' => 'REPETICIÓN', 'user_id' => 1,
            'fecha_hora' => now(), 'estado' => $estado, 'deleted_at' => $borrada ? now() : null]);
        DB::table('lab_salida_detalles')->insert(['lab_salida_id' => $salidaId, 'lab_compra_detalle_id' => $lote,
            'reactivo_id' => DB::table('lab_compra_detalles')->where('id', $lote)->value('reactivo_id'), 'cantidad' => $cantidad]);
    };
    // Guarda una asignación FEFO como consumos (lo que hará la Fase 4).
    $this->consumir = function (int $reactivo, float $cantidad, string $fecha) {
        return DB::transaction(function () use ($reactivo, $cantidad, $fecha) {
            $asignacion = StockLaboratorio::asignarFefo($reactivo, $cantidad, $fecha);
            foreach ($asignacion as $linea) {
                ($this->consumo)($linea['lab_compra_detalle_id'], $linea['cantidad'], 'ACTIVO', $reactivo);
            }

            return $asignacion;
        });
    };
});

it('agrega reactivos.tipo con REACTIVO en las filas existentes sin cambiar ninguna otra columna', function () {
    $despues = DB::table('reactivos')->orderBy('id')->get()->map(fn ($fila) => (array) $fila)->all();

    expect(array_column($despues, 'tipo'))->toBe(['REACTIVO', 'REACTIVO'])
        ->and(array_map(fn ($fila) => array_diff_key($fila, ['tipo' => 1]), $despues))->toBe($this->reactivosAntes);
});

it('calcula el saldo del lote con consumos y salidas activos, sin los revertidos ni los anulados', function () {
    [$lote] = ($this->compra)([[1, 100, '2027-06-30']]);
    ($this->consumo)($lote, 10);
    ($this->consumo)($lote, 5, 'REVERTIDO');
    ($this->salida)($lote, 7);
    ($this->salida)($lote, 3, 'ANULADO');
    ($this->salida)($lote, 4, 'ACTIVO', borrada: true);

    $fila = StockLaboratorio::lotesQuery(1)->first();
    expect(StockLaboratorio::saldoLote($lote))->toBe(83.0)
        ->and((float) $fila->consumido)->toBe(10.0)
        ->and((float) $fila->salido)->toBe(7.0)
        ->and(StockLaboratorio::stockReactivo(1))->toBe(83.0);
});

it('no cuenta los lotes de compras anuladas o borradas ni los lotes borrados', function () {
    [$activo] = ($this->compra)([[1, 100]]);
    [$anulado] = ($this->compra)([[1, 40]], 'ANULADO');
    [$deCompraBorrada] = ($this->compra)([[1, 30]], 'ACTIVO', borrada: true);
    [$borrado] = ($this->compra)([[1, 20]]);
    DB::table('lab_compra_detalles')->where('id', $borrado)->update(['deleted_at' => now()]);

    expect(StockLaboratorio::saldoLote($anulado))->toBe(0.0)
        ->and(StockLaboratorio::saldoLote($deCompraBorrada))->toBe(0.0)
        ->and(StockLaboratorio::saldoLote($borrado))->toBe(0.0)
        ->and(StockLaboratorio::stockReactivo(1))->toBe(100.0)
        ->and(StockLaboratorio::lotesDisponibles(1, '2026-12-01')->pluck('id')->all())->toBe([$activo]);
});

it('asigna FEFO repartiendo en dos lotes, salta los vencidos y deja los sin vencimiento al final', function () {
    // Ejemplo del §8: A vence 03/2027 con 2 mL, B vence 08/2027 con 500 mL.
    [$vencido] = ($this->compra)([[1, 50, '2026-01-31']], fecha: '2025-06-01 08:00:00');
    [$sinVencimiento, $b, $a] = ($this->compra)([[1, 100, null], [1, 500, '2027-08-31'], [1, 2, '2027-03-31']]);

    expect(StockLaboratorio::lotesDisponibles(1, '2026-12-01')->pluck('id')->all())->toBe([$a, $b, $sinVencimiento]);

    $asignacion = ($this->consumir)(1, 5, '2026-12-01');
    expect($asignacion)->toBe([['lab_compra_detalle_id' => $a, 'cantidad' => 2.0], ['lab_compra_detalle_id' => $b, 'cantidad' => 3.0]])
        ->and(StockLaboratorio::saldoLote($a))->toBe(0.0)
        ->and(StockLaboratorio::saldoLote($b))->toBe(497.0)
        ->and(StockLaboratorio::saldoLote($vencido))->toBe(50.0);

    // Revertir (examen quitado): los saldos vuelven.
    DB::table('lab_consumos')->update(['estado' => 'REVERTIDO', 'motivo_reversion' => 'EXAMEN QUITADO']);
    expect(StockLaboratorio::saldoLote($a))->toBe(2.0)
        ->and(StockLaboratorio::saldoLote($b))->toBe(500.0);
});

it('a igual vencimiento usa primero la compra más antigua; un lote que vence ese mismo día todavía se usa', function () {
    [$nuevo] = ($this->compra)([[1, 10, '2027-01-31']], fecha: '2026-11-20 08:00:00');
    [$antiguo] = ($this->compra)([[1, 10, '2027-01-31']], fecha: '2026-10-01 08:00:00');
    [$venceHoy] = ($this->compra)([[1, 10, '2026-12-01']]);

    expect(StockLaboratorio::lotesDisponibles(1, '2026-12-01')->pluck('id')->all())->toBe([$venceHoy, $antiguo, $nuevo])
        ->and(StockLaboratorio::lotesDisponibles(1, '2026-12-02')->pluck('id')->all())->toBe([$antiguo, $nuevo]);
});

it('registra como faltante sin lote lo que no alcanza; el stock puede quedar negativo', function () {
    [$vencido] = ($this->compra)([[1, 50, '2026-01-31']]);
    [$lote] = ($this->compra)([[1, 3, '2027-05-31']]);

    $asignacion = ($this->consumir)(1, 10, '2026-12-01');
    expect($asignacion)->toBe([['lab_compra_detalle_id' => $lote, 'cantidad' => 3.0], ['lab_compra_detalle_id' => null, 'cantidad' => 7.0]])
        // El vencido sigue en el stock hasta que se le dé de baja.
        ->and(StockLaboratorio::stockReactivo(1))->toBe(43.0)
        ->and(StockLaboratorio::faltantesPorReactivo()->all())->toBe([1 => 7.0]);

    ($this->salida)($vencido, 50);
    expect(StockLaboratorio::stockReactivo(1))->toBe(-7.0);
});

it('no usa dos veces el mismo saldo en consumos sucesivos', function () {
    [$lote] = ($this->compra)([[2, 5, '2027-05-31']]);

    expect(($this->consumir)(2, 4, '2026-12-01'))->toBe([['lab_compra_detalle_id' => $lote, 'cantidad' => 4.0]])
        ->and(($this->consumir)(2, 4, '2026-12-01'))->toBe([['lab_compra_detalle_id' => $lote, 'cantidad' => 1.0], ['lab_compra_detalle_id' => null, 'cantidad' => 3.0]])
        ->and(StockLaboratorio::saldoLote($lote))->toBe(0.0)
        ->and(StockLaboratorio::stockReactivo(2))->toBe(-3.0);
});

it('exige una transacción para asignar y no asigna cantidades nulas', function () {
    ($this->compra)([[1, 10]]);

    expect(fn () => StockLaboratorio::asignarFefo(1, 1))->toThrow(LogicException::class)
        ->and(DB::transaction(fn () => StockLaboratorio::asignarFefo(1, 0)))->toBe([]);
});

it('calcula el stock por reactivo solo con sus propios lotes', function () {
    ($this->compra)([[1, 100], [2, 30], [1, 20.5]]);
    ($this->consumir)(2, 12, '2026-12-01');

    expect(StockLaboratorio::stockPorReactivo()->all())->toEqual([1 => 120.5, 2 => 18.0])
        ->and(StockLaboratorio::stockReactivo(99))->toBe(0.0);
});

it('lista los lotes con consumos o salidas activos para bloquear la anulación de la compra', function () {
    [$conConsumoRevertido, $conSalida, $sinMovimientos] = ($this->compra)([[1, 10], [1, 10], [2, 10]]);
    $compraId = DB::table('lab_compra_detalles')->where('id', $conSalida)->value('lab_compra_id');
    ($this->consumo)($conConsumoRevertido, 2, 'REVERTIDO');
    ($this->salida)($conSalida, 1, 'ANULADO');

    expect(StockLaboratorio::lotesConMovimientos($compraId))->toBeEmpty();

    ($this->salida)($conSalida, 1);
    ($this->consumo)($conConsumoRevertido, 2);
    expect(StockLaboratorio::lotesConMovimientos($compraId)->pluck('id')->sort()->values()->all())->toBe([$conConsumoRevertido, $conSalida]);
});

it('calcula cantidad, total y costo unitario de una línea de compra', function () {
    // 2 cajas de 100 tiras a 350 Bs la caja; 1 frasco de 500 mL a 120 Bs.
    expect(StockLaboratorio::lineaDeCompra(2, 100, 350))->toBe(['cantidad' => 200.0, 'total' => 700.0, 'costo_unitario' => 3.5])
        ->and(StockLaboratorio::lineaDeCompra(1, 500, 120))->toBe(['cantidad' => 500.0, 'total' => 120.0, 'costo_unitario' => 0.24])
        ->and(StockLaboratorio::lineaDeCompra(3, 0.5, 10))->toBe(['cantidad' => 1.5, 'total' => 30.0, 'costo_unitario' => 20.0])
        ->and(fn () => StockLaboratorio::lineaDeCompra(1, 0, 10))->toThrow(InvalidArgumentException::class);
});
