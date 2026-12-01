<?php

use App\Exports\LabSalidasExport;
use App\Http\Controllers\LabCompraController;
use App\Http\Controllers\LabSalidaController;
use App\Models\User;
use App\Services\StockLaboratorio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\EsquemaLaboratorio;

/*
 * Salidas manuales de laboratorio (Fase 3 de docs/ANALISIS_COMPRAS_LABORATORIO.md):
 * bajas y salidas por uso, por lote. SQLite en memoria con las migraciones nuevas reales.
 */
beforeEach(function () {
    EsquemaLaboratorio::crear();
    config(['laboratorio.compras_habilitado' => true]);
    Carbon::setTestNow('2026-12-01 10:00:00');

    DB::table('reactivos')->insert([
        ['id' => 1, 'codigo' => 'R-1', 'nombre' => 'GLUCOSA', 'unidad' => 'ML', 'estado' => 'ACTIVO', 'tipo' => 'REACTIVO'],
        ['id' => 2, 'codigo' => 'I-1', 'nombre' => 'GUANTES', 'unidad' => 'PAR', 'estado' => 'ACTIVO', 'tipo' => 'INSUMO'],
    ]);
    // Compra del 01/11: GLUCOSA lote V (vencido el 30/11), lote A (vence 03/2027) y lote B (08/2027); GUANTES sin vencimiento.
    $compra = DB::table('lab_compras')->insertGetId(['user_id' => 1, 'fecha_hora' => '2026-11-01 08:00:00', 'estado' => 'ACTIVO']);
    $this->lote = [];
    foreach ([['V', 1, 20, '2026-11-30', 0.5], ['A', 1, 100, '2027-03-31', 0.24], ['B', 1, 500, '2027-08-31', 0.24], ['G', 2, 50, null, 1.5]] as [$nombre, $reactivo, $cantidad, $vence, $costo]) {
        $this->lote[$nombre] = DB::table('lab_compra_detalles')->insertGetId(['lab_compra_id' => $compra, 'reactivo_id' => $reactivo,
            'presentacion' => 'FRASCO', 'cantidad_presentaciones' => 1, 'contenido_por_presentacion' => $cantidad, 'cantidad' => $cantidad,
            'costo_unitario' => $costo, 'lote' => $nombre, 'fecha_vencimiento' => $vence]);
    }
    $this->compraId = $compra;

    $this->permisos = ['Ver Inventario Laboratorio', 'Registrar Salidas Laboratorio', 'Anular Salidas Laboratorio', 'Ver Compras Laboratorio', 'Anular Compras Laboratorio'];
    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->id = 1;
    $usuario->shouldReceive('hasPermissionTo')->andReturnUsing(fn ($p) => in_array($p, $this->permisos, true));

    $this->llamar = function (string $metodo, array $datos = [], array $args = [], string $controlador = LabSalidaController::class) use ($usuario) {
        $request = Request::create('/', $metodo === 'store' ? 'POST' : ($metodo === 'destroy' ? 'DELETE' : 'GET'), $datos);
        $request->setUserResolver(fn () => $usuario);
        try {
            $respuesta = (new $controlador)->{$metodo}($request, ...$args);

            return [$respuesta->getStatusCode(), method_exists($respuesta, 'getData') ? $respuesta->getData(true) : null];
        } catch (HttpException $e) {
            return [$e->getStatusCode(), $e->getMessage()];
        } catch (ValidationException $e) {
            return [422, $e->errors()];
        }
    };
    $this->salida = fn (array $cambios = [], ?array $detalles = null) => [
        'tipo' => 'USO', 'motivo' => 'REPETICIÓN', 'observacion' => 'muestra hemolizada', 'fecha_hora' => '2026-12-01 09:00:00',
        'detalles' => $detalles ?? [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 5]], ...$cambios,
    ];
});

afterEach(fn () => Carbon::setTestNow());

it('con el interruptor apagado todos los endpoints responden 404', function () {
    config(['laboratorio.compras_habilitado' => false]);

    foreach ([['index'], ['formData'], ['lotes', ['reactivo_id' => 1]], ['store', ($this->salida)()], ['show', [], [1]],
        ['destroy', ['motivo' => 'X'], [1]], ['exportExcel']] as $caso) {
        expect(($this->llamar)($caso[0], $caso[1] ?? [], $caso[2] ?? [])[0])->toBe(404, $caso[0]);
    }
    expect(DB::table('lab_salidas')->count())->toBe(0);
});

it('exige los permisos de salidas de laboratorio', function () {
    $this->permisos = ['Ver Bajas', 'Crear Bajas', 'Ver Compras Laboratorio'];
    expect(($this->llamar)('index')[0])->toBe(403)
        ->and(($this->llamar)('store', ($this->salida)())[0])->toBe(403);

    // Solo ver: no registra ni anula.
    $this->permisos = ['Ver Inventario Laboratorio'];
    expect(($this->llamar)('index')[0])->toBe(200)
        ->and(($this->llamar)('store', ($this->salida)())[0])->toBe(403)
        ->and(($this->llamar)('destroy', ['motivo' => 'X'], [1])[0])->toBe(403);
});

it('registra una salida por uso en varios lotes, copia el costo y descuenta el saldo', function () {
    [$codigo, $salida] = ($this->llamar)('store', ($this->salida)([], [
        ['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 30],
        ['lab_compra_detalle_id' => $this->lote['G'], 'cantidad' => 4],
    ]));

    expect($codigo)->toBe(201)
        ->and($salida)->toMatchArray(['tipo' => 'USO', 'motivo' => 'REPETICIÓN', 'observacion' => 'MUESTRA HEMOLIZADA', 'estado' => 'ACTIVO'])
        ->and($salida['detalles'][0])->toMatchArray(['reactivo_id' => 1, 'cantidad' => '30.0000', 'costo_unitario' => '0.240000'])
        ->and($salida['detalles'][1])->toMatchArray(['reactivo_id' => 2, 'cantidad' => '4.0000', 'costo_unitario' => '1.500000'])
        ->and(StockLaboratorio::saldoLote($this->lote['A']))->toBe(70.0)
        ->and(StockLaboratorio::saldoLote($this->lote['G']))->toBe(46.0);
});

it('no deja salir más que el saldo, ni sumando dos líneas del mismo lote', function () {
    ($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 90]]));

    expect(($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 10.5]])))
        ->toBe([422, ['detalles' => ['GLUCOSA (lote A): la cantidad (10.5) supera el saldo (10).']]])
        ->and(($this->llamar)('store', ($this->salida)([], [
            ['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 6], ['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 6],
        ]))[1]['detalles'][0])->toContain('supera el saldo (10)')
        ->and(($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 10]]))[0])->toBe(201)
        ->and(StockLaboratorio::saldoLote($this->lote['A']))->toBe(0.0);
});

it('un lote vencido se puede dar de baja pero no usar en una salida por uso', function () {
    expect(($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['V'], 'cantidad' => 5]])))
        ->toBe([422, ['detalles' => ['GLUCOSA (lote V) venció el 30/11/2026: no se puede usar; corresponde darlo de baja.']]]);

    [$codigo] = ($this->llamar)('store', ($this->salida)(['tipo' => 'BAJA', 'motivo' => 'VENCIMIENTO'], [['lab_compra_detalle_id' => $this->lote['V'], 'cantidad' => 20]]));
    expect($codigo)->toBe(201)
        ->and(StockLaboratorio::saldoLote($this->lote['V']))->toBe(0.0);

    // Una salida por uso fechada antes del vencimiento sí puede usar ese lote.
    expect(($this->llamar)('store', ($this->salida)(['fecha_hora' => '2026-11-30 18:00:00'], [['lab_compra_detalle_id' => $this->lote['V'], 'cantidad' => 1]]))[1]['detalles'][0])
        ->toContain('supera el saldo (0)');
});

it('valida tipo, motivo según el tipo, fecha y lotes no disponibles', function () {
    $error = fn (array $cambios, ?array $detalles = null) => ($this->llamar)('store', ($this->salida)($cambios, $detalles))[1];

    expect($error(['tipo' => 'DONACION']))->toHaveKey('tipo')
        ->and($error(['motivo' => null]))->toBe(['motivo' => ['Indique el motivo.']])
        ->and($error(['tipo' => 'BAJA', 'motivo' => 'REPETICIÓN']))->toBe(['motivo' => ['El motivo no corresponde al tipo de salida.']])
        ->and($error(['tipo' => 'USO', 'motivo' => 'PÉRDIDA']))->toHaveKey('motivo')
        ->and($error(['fecha_hora' => '2026-12-02 08:00:00']))->toBe(['fecha_hora' => ['La fecha y hora de la salida no puede ser futura.']])
        ->and($error(['fecha_hora' => '2026-10-31 08:00:00'])['detalles'][0])->toContain('no puede ser anterior al ingreso del lote (01/11/2026 08:00)')
        ->and($error([], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 0]]))->toHaveKey('detalles.0.cantidad')
        ->and($error([], [['lab_compra_detalle_id' => 999, 'cantidad' => 1]]))->toBe(['detalles' => ['El lote #999 no está disponible: su compra fue anulada o eliminada.']]);

    DB::table('lab_compras')->update(['estado' => 'ANULADO']);
    expect($error([])['detalles'][0])->toContain('no está disponible')
        ->and(DB::table('lab_salidas')->count())->toBe(0);
});

it('anula con motivo y devuelve el saldo', function () {
    [, $salida] = ($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['B'], 'cantidad' => 40]]));
    expect(StockLaboratorio::saldoLote($this->lote['B']))->toBe(460.0)
        ->and(($this->llamar)('destroy', [], [$salida['id']])[1])->toBe(['motivo' => ['Indique el motivo de la anulación.']])
        ->and(($this->llamar)('destroy', ['motivo' => 'cantidad mal cargada'], [$salida['id']]))->toBe([200, ['message' => 'Salida anulada']])
        ->and(StockLaboratorio::saldoLote($this->lote['B']))->toBe(500.0)
        ->and(DB::table('lab_salidas')->find($salida['id']))
        ->estado->toBe('ANULADO')
        ->motivo_anulacion->toBe('CANTIDAD MAL CARGADA')
        ->anulado_por_id->toEqual(1)
        ->and(($this->llamar)('destroy', ['motivo' => 'otra'], [$salida['id']]))->toBe([422, 'La salida ya se encuentra anulada.']);
});

it('lista los lotes con saldo en orden FEFO, marca los vencidos y omite los sin saldo', function () {
    ($this->llamar)('store', ($this->salida)(['tipo' => 'BAJA', 'motivo' => 'DAÑO'], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 100]]));

    $lotes = ($this->llamar)('lotes', ['reactivo_id' => 1])[1];
    expect(array_column($lotes, 'lote'))->toBe(['V', 'B'])
        ->and(array_column($lotes, 'vencido'))->toBe([true, false])
        ->and($lotes[1])->toMatchArray(['saldo' => 500, 'costo_unitario' => 0.24])
        ->and(array_column(($this->llamar)('lotes', ['reactivo_id' => 1, 'fecha' => '2026-11-15'])[1], 'vencido'))->toBe([false, false]);
});

it('filtra el listado por fechas, tipo, motivo, reactivo y estado, con el costo por tipo', function () {
    ($this->llamar)('store', ($this->salida)(['fecha_hora' => '2026-11-20 09:00:00'], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 10]]));
    ($this->llamar)('store', ($this->salida)(['motivo' => 'CALIBRACIÓN'], [['lab_compra_detalle_id' => $this->lote['G'], 'cantidad' => 2]]));
    [, $baja] = ($this->llamar)('store', ($this->salida)(['tipo' => 'BAJA', 'motivo' => 'VENCIMIENTO'], [['lab_compra_detalle_id' => $this->lote['V'], 'cantidad' => 20]]));
    [, $anulada] = ($this->llamar)('store', ($this->salida)(['tipo' => 'BAJA', 'motivo' => 'PÉRDIDA'], [['lab_compra_detalle_id' => $this->lote['B'], 'cantidad' => 5]]));
    ($this->llamar)('destroy', ['motivo' => 'x'], [$anulada['id']]);

    $total = fn (array $filtro) => ($this->llamar)('index', $filtro)[1]['salidas']['total'];
    expect(($this->llamar)('index')[1]['resumen'])->toEqual(['costo_bajas' => 10.0, 'costo_uso' => 5.4, 'cantidad' => 4, 'anuladas' => 1])
        ->and($total(['tipo' => 'BAJA']))->toBe(2)
        ->and($total(['motivo' => 'CALIBRACIÓN']))->toBe(1)
        ->and($total(['reactivo_id' => 2]))->toBe(1)
        ->and($total(['estado' => 'ANULADO']))->toBe(1)
        ->and($total(['fecha_inicio' => '2026-11-25']))->toBe(3)
        ->and(($this->llamar)('show', [], [$baja['id']])[1]['detalles'][0]['lote'])->toMatchArray(['lote' => 'V', 'fecha_vencimiento' => '2026-11-30']);
});

it('exporta a Excel una fila por lote con su costo', function () {
    Excel::fake();
    ($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['A'], 'cantidad' => 10], ['lab_compra_detalle_id' => $this->lote['G'], 'cantidad' => 2]]));

    ($this->llamar)('exportExcel', ['reactivo_id' => 2]);
    Excel::assertDownloaded('salidas_laboratorio_20261201_100000.xlsx', function (LabSalidasExport $export) {
        $filas = $export->collection();

        return $filas->count() === 1 && $filas[0][2] === 'SALIDA POR USO' && $filas[0][5] === 'GUANTES' && $filas[0][11] === 3.0;
    });
});

it('el detalle de la compra muestra las salidas de cada lote y bloquea su anulación', function () {
    [, $salida] = ($this->llamar)('store', ($this->salida)(['tipo' => 'BAJA', 'motivo' => 'DAÑO'], [['lab_compra_detalle_id' => $this->lote['B'], 'cantidad' => 7]]));
    ($this->llamar)('store', ($this->salida)([], [['lab_compra_detalle_id' => $this->lote['B'], 'cantidad' => 3]]));
    ($this->llamar)('destroy', ['motivo' => 'x'], [$salida['id']]);

    $compra = ($this->llamar)('show', [], [$this->compraId], LabCompraController::class)[1];
    $loteB = collect($compra['detalles'])->firstWhere('lote', 'B');
    expect($loteB)->toMatchArray(['salido' => 3, 'saldo' => 497])
        ->and(array_map(fn ($s) => [$s['salida']['tipo'], $s['salida']['motivo'], $s['cantidad'], $s['salida']['estado']], $loteB['salida_detalles']))
        ->toBe([['BAJA', 'DAÑO', '7.0000', 'ANULADO'], ['USO', 'REPETICIÓN', '3.0000', 'ACTIVO']])
        ->and(($this->llamar)('destroy', ['motivo' => 'x'], [$this->compraId], LabCompraController::class)[1])->toContain('salidas 3');
});

it('form-data trae tipos, motivos y los reactivos con saldo', function () {
    ($this->llamar)('store', ($this->salida)(['tipo' => 'BAJA', 'motivo' => 'PÉRDIDA'], [['lab_compra_detalle_id' => $this->lote['G'], 'cantidad' => 50]]));

    $datos = ($this->llamar)('formData')[1];
    expect($datos['tipos'])->toBe([['value' => 'BAJA', 'label' => 'BAJA'], ['value' => 'USO', 'label' => 'SALIDA POR USO']])
        ->and($datos['motivos']['BAJA'])->toBe(['VENCIMIENTO', 'DAÑO', 'PÉRDIDA'])
        ->and(collect($datos['reactivos'])->pluck('con_saldo', 'nombre')->all())->toBe(['GLUCOSA' => true, 'GUANTES' => false]);
});
