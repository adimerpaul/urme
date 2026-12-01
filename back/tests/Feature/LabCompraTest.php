<?php

use App\Exports\LabCompraDetalleExport;
use App\Exports\LabComprasExport;
use App\Http\Controllers\LabCompraController;
use App\Http\Controllers\LabProveedorController;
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
 * Compras de laboratorio (Fase 2 de docs/ANALISIS_COMPRAS_LABORATORIO.md).
 * SQLite en memoria con las migraciones nuevas reales; los controladores se
 * llaman directamente con un usuario simulado y sus permisos.
 */
beforeEach(function () {
    EsquemaLaboratorio::crear();
    config(['laboratorio.compras_habilitado' => true]);
    Carbon::setTestNow('2026-12-01 10:00:00');

    DB::table('reactivos')->insert([
        ['id' => 1, 'codigo' => 'R-1', 'nombre' => 'GLUCOSA', 'unidad' => 'ML', 'stock_actual' => 480, 'estado' => 'ACTIVO', 'tipo' => 'REACTIVO'],
        ['id' => 2, 'codigo' => 'R-2', 'nombre' => 'TIRAS DE ORINA', 'unidad' => 'TIRA', 'stock_actual' => 0, 'estado' => 'ACTIVO', 'tipo' => 'REACTIVO'],
        ['id' => 3, 'codigo' => 'I-1', 'nombre' => 'GUANTES', 'unidad' => 'PAR', 'stock_actual' => 0, 'estado' => 'ACTIVO', 'tipo' => 'INSUMO'],
        ['id' => 4, 'codigo' => 'R-4', 'nombre' => 'REACTIVO VIEJO', 'unidad' => 'ML', 'stock_actual' => 0, 'estado' => 'INACTIVO', 'tipo' => 'REACTIVO'],
    ]);
    DB::table('proveedores')->insert(['id' => 1, 'nombre' => 'DISTRIBUIDORA LAB', 'estado' => 'ACTIVO']);

    $this->permisos = ['Ver Compras Laboratorio', 'Crear Compras Laboratorio', 'Anular Compras Laboratorio'];
    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->id = 1;
    $usuario->shouldReceive('hasPermissionTo')->andReturnUsing(fn ($p) => in_array($p, $this->permisos, true));

    // Llama a un método de controlador; devuelve [código HTTP, datos o mensaje].
    $this->llamar = function (string $metodo, array $datos = [], array $args = [], string $controlador = LabCompraController::class) use ($usuario) {
        $request = Request::create('/', in_array($metodo, ['store', 'apertura'], true) ? 'POST' : ($metodo === 'destroy' ? 'DELETE' : 'GET'), $datos);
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
    $this->linea = fn (array $cambios = []) => [
        'reactivo_id' => 2, 'presentacion' => 'caja x 100 tiras', 'cantidad_presentaciones' => 2,
        'contenido_por_presentacion' => 100, 'precio' => 350, 'lote' => 'l-01', 'fecha_vencimiento' => '2027-06-30', ...$cambios,
    ];
    $this->compra = fn (array $cambios = [], ?array $lineas = null) => [
        'proveedor_id' => 1, 'fecha_hora' => '2026-11-30 09:00:00', 'nro_factura' => 'f-123', 'tipo_pago' => 'TRANSFERENCIA',
        'detalles' => $lineas ?? [($this->linea)()], ...$cambios,
    ];
});

afterEach(fn () => Carbon::setTestNow());

it('con el interruptor apagado todos los endpoints responden 404', function () {
    config(['laboratorio.compras_habilitado' => false]);

    foreach ([['index'], ['formData'], ['store', ($this->compra)()], ['apertura', []], ['show', [], [1]], ['destroy', ['motivo' => 'X'], [1]],
        ['exportExcel'], ['exportDetalleExcel', [], [1]]] as $caso) {
        expect(($this->llamar)($caso[0], $caso[1] ?? [], $caso[2] ?? [])[0])->toBe(404, $caso[0]);
    }
    expect(($this->llamar)('index', [], [], LabProveedorController::class)[0])->toBe(404)
        ->and(($this->llamar)('store', ['nombre' => 'X'], [], LabProveedorController::class)[0])->toBe(404)
        ->and(DB::table('lab_compras')->count())->toBe(0)
        ->and(DB::table('proveedores')->count())->toBe(1);
});

it('exige los permisos de laboratorio (no los de compras de farmacia)', function () {
    $this->permisos = ['Ver Compras', 'Crear Compras', 'Eliminar Compras'];

    expect(($this->llamar)('index')[0])->toBe(403)
        ->and(($this->llamar)('store', ($this->compra)())[0])->toBe(403)
        ->and(($this->llamar)('destroy', ['motivo' => 'X'], [1])[0])->toBe(403)
        ->and(($this->llamar)('index', [], [], LabProveedorController::class)[0])->toBe(403);
});

it('registra la compra: el servidor calcula cantidad, total y costo unitario del lote', function () {
    [$codigo, $compra] = ($this->llamar)('store', ($this->compra)([], [
        ($this->linea)(['cantidad' => 99999, 'total' => 1]),
        ($this->linea)(['reactivo_id' => 3, 'presentacion' => 'caja x 50 pares', 'cantidad_presentaciones' => 1, 'contenido_por_presentacion' => 50,
            'precio' => 75, 'lote' => null, 'fecha_vencimiento' => null]),
    ]));

    expect($codigo)->toBe(201)
        ->and($compra['total'])->toBe('775.00')
        ->and($compra['es_apertura'])->toBeFalse()
        ->and($compra['nro_factura'])->toBe('F-123')
        ->and($compra['detalles'][0])->toMatchArray(['presentacion' => 'CAJA X 100 TIRAS', 'cantidad' => '200.0000', 'total' => '700.00',
            'costo_unitario' => '3.500000', 'lote' => 'L-01', 'fecha_vencimiento' => '2027-06-30'])
        ->and($compra['detalles'][1])->toMatchArray(['cantidad' => '50.0000', 'costo_unitario' => '1.500000', 'lote' => null])
        ->and(StockLaboratorio::stockReactivo(2))->toBe(200.0)
        ->and(StockLaboratorio::stockReactivo(3))->toBe(50.0);
});

it('valida fecha futura, contenido, reactivo inactivo o borrado y vencimiento anterior a la compra', function () {
    $errores = fn (array $datos) => ($this->llamar)('store', $datos);

    expect($errores(($this->compra)(['fecha_hora' => '2026-12-02 08:00:00'])))->toBe([422, ['fecha_hora' => ['La fecha y hora de la compra no puede ser futura.']]])
        ->and($errores(($this->compra)([], [($this->linea)(['contenido_por_presentacion' => 0])]))[1])->toHaveKey('detalles.0.contenido_por_presentacion')
        ->and($errores(($this->compra)([], [($this->linea)(['cantidad_presentaciones' => -1])]))[1])->toHaveKey('detalles.0.cantidad_presentaciones')
        ->and($errores(($this->compra)([], [($this->linea)(['fecha_vencimiento' => '2026-11-29'])]))[1])->toHaveKey('detalles.0.fecha_vencimiento')
        ->and($errores(($this->compra)(['tipo_pago' => 'CHEQUE']))[1])->toHaveKey('tipo_pago')
        ->and($errores(($this->compra)([], [($this->linea)(['reactivo_id' => 4])])))->toBe([422, 'Solo se compran reactivos e insumos activos. Inactivos: REACTIVO VIEJO']);

    DB::table('reactivos')->where('id', 3)->update(['deleted_at' => now()]);
    expect($errores(($this->compra)([], [($this->linea)(['reactivo_id' => 3])]))[0])->toBe(422)
        ->and(DB::table('lab_compras')->count())->toBe(0);
});

it('exige la apertura antes de comprar un reactivo con stock registrado y sin lotes', function () {
    expect(($this->llamar)('store', ($this->compra)([], [($this->linea)(['reactivo_id' => 1])])))
        ->toBe([422, 'Primero cargue el inventario inicial (compra de apertura) de: GLUCOSA']);

    ($this->llamar)('apertura', ['fecha_hora' => '2026-11-30 07:00:00', 'detalles' => [($this->linea)(['reactivo_id' => 1, 'presentacion' => 'inventario inicial',
        'cantidad_presentaciones' => 480, 'contenido_por_presentacion' => 1, 'precio' => 0])]]);

    // Una compra con fecha anterior al conteo ya está incluida en él.
    expect(($this->llamar)('store', ($this->compra)(['fecha_hora' => '2026-11-30 06:00:00'], [($this->linea)(['reactivo_id' => 1])])))
        ->toBe([422, 'La fecha es anterior a la apertura de GLUCOSA (30/11/2026 07:00): esa mercadería ya está incluida en el conteo inicial.']);

    expect(($this->llamar)('store', ($this->compra)([], [($this->linea)(['reactivo_id' => 1])]))[0])->toBe(201)
        ->and(StockLaboratorio::stockReactivo(1))->toBe(680.0);
});

it('carga la apertura sin proveedor ni factura, solo para reactivos sin lotes, y no modifica reactivos', function () {
    $antes = DB::table('reactivos')->orderBy('id')->get()->toArray();
    $apertura = ['fecha_hora' => '2026-11-30 07:00:00', 'detalles' => [
        ($this->linea)(['reactivo_id' => 1, 'presentacion' => 'inventario inicial', 'cantidad_presentaciones' => 300, 'contenido_por_presentacion' => 1, 'precio' => 0, 'lote' => 'A1', 'fecha_vencimiento' => '2027-03-31']),
        ($this->linea)(['reactivo_id' => 1, 'presentacion' => 'inventario inicial', 'cantidad_presentaciones' => 180, 'contenido_por_presentacion' => 1, 'precio' => 0, 'lote' => 'A2', 'fecha_vencimiento' => '2027-08-31']),
    ]];

    expect(($this->llamar)('apertura', [...$apertura, 'proveedor_id' => 1])[1])->toHaveKey('proveedor_id')
        ->and(($this->llamar)('apertura', [...$apertura, 'nro_factura' => 'F-1'])[1])->toHaveKey('nro_factura');

    [$codigo, $compra] = ($this->llamar)('apertura', $apertura);
    expect($codigo)->toBe(201)
        ->and($compra)->toMatchArray(['es_apertura' => true, 'proveedor_id' => null, 'nro_factura' => null, 'comentario' => 'INVENTARIO INICIAL', 'total' => '0.00'])
        ->and(StockLaboratorio::stockReactivo(1))->toBe(480.0)
        ->and(DB::table('reactivos')->orderBy('id')->get()->toArray())->toEqual($antes);

    // Ya tiene lotes: una segunda apertura se rechaza.
    expect(($this->llamar)('apertura', $apertura))->toBe([422, 'La apertura es solo para reactivos sin lotes. Ya tienen inventario: GLUCOSA']);

    // Anulada la apertura (sin movimientos), se puede volver a cargar.
    expect(($this->llamar)('destroy', ['motivo' => 'conteo mal hecho'], [$compra['id']])[0])->toBe(200)
        ->and(($this->llamar)('apertura', $apertura)[0])->toBe(201);
});

it('fija el corte de consumo en la apertura; sin apertura, en la primera compra; sin lotes, no descuenta', function () {
    expect(StockLaboratorio::inicioInventario(1))->toBeNull()
        ->and(StockLaboratorio::debeDescontar(1, '2026-12-01 08:00:00'))->toBeFalse();

    ($this->llamar)('apertura', ['fecha_hora' => '2026-11-30 07:00:00', 'detalles' => [($this->linea)(['reactivo_id' => 1, 'cantidad_presentaciones' => 480, 'contenido_por_presentacion' => 1, 'precio' => 0])]]);
    ($this->llamar)('store', ($this->compra)(['fecha_hora' => '2026-11-30 09:00:00'], [($this->linea)(['reactivo_id' => 1])]));
    ($this->llamar)('store', ($this->compra)(['fecha_hora' => '2026-11-29 15:00:00'], [($this->linea)(['reactivo_id' => 2])]));

    expect(StockLaboratorio::inicioInventario(1)?->format('Y-m-d H:i'))->toBe('2026-11-30 07:00')
        ->and(StockLaboratorio::debeDescontar(1, '2026-11-30 06:59:59'))->toBeFalse()
        ->and(StockLaboratorio::debeDescontar(1, '2026-11-30 07:00:00'))->toBeTrue()
        ->and(StockLaboratorio::inicioInventario(2)?->format('Y-m-d H:i'))->toBe('2026-11-29 15:00');
});

it('bloquea la anulación si algún lote tiene consumos o salidas activas', function () {
    [, $compra] = ($this->llamar)('store', ($this->compra)());
    $lote = $compra['detalles'][0]['id'];
    $consumo = DB::table('lab_consumos')->insertGetId(['reactivo_id' => 2, 'lab_compra_detalle_id' => $lote, 'cantidad_por_prueba' => 1,
        'cantidad' => 1, 'fecha_hora' => now(), 'estado' => 'ACTIVO']);

    expect(($this->llamar)('destroy', [], [$compra['id']])[1])->toBe(['motivo' => ['Indique el motivo de la anulación.']])
        ->and(($this->llamar)('destroy', ['motivo' => 'error'], [$compra['id']]))
        ->toBe([422, 'No se puede anular: hay lotes con consumos, salidas o bajas. TIRAS DE ORINA (lote L-01): consumido 1, salidas 0']);

    DB::table('lab_consumos')->where('id', $consumo)->update(['estado' => 'REVERTIDO']);
    $salida = DB::table('lab_salidas')->insertGetId(['tipo' => 'BAJA', 'motivo' => 'DAÑO', 'fecha_hora' => now(), 'estado' => 'ACTIVO']);
    DB::table('lab_salida_detalles')->insert(['lab_salida_id' => $salida, 'lab_compra_detalle_id' => $lote, 'reactivo_id' => 2, 'cantidad' => 3]);
    expect(($this->llamar)('destroy', ['motivo' => 'error'], [$compra['id']])[1])->toContain('salidas 3');

    DB::table('lab_salidas')->where('id', $salida)->update(['estado' => 'ANULADO']);
    expect(($this->llamar)('destroy', ['motivo' => 'factura duplicada'], [$compra['id']]))->toBe([200, ['message' => 'Compra anulada']])
        ->and(DB::table('lab_compras')->where('id', $compra['id'])->first())
        ->estado->toBe('ANULADO')
        ->anulado_por_id->toEqual(1)
        ->motivo_anulacion->toBe('FACTURA DUPLICADA')
        ->and(StockLaboratorio::stockReactivo(2))->toBe(0.0)
        ->and(($this->llamar)('destroy', ['motivo' => 'otra vez'], [$compra['id']]))->toBe([422, 'La compra ya se encuentra anulada.']);
});

it('lista con filtros y resumen, y muestra el detalle con el saldo de cada lote', function () {
    [, $c1] = ($this->llamar)('store', ($this->compra)(['fecha_hora' => '2026-11-20 09:00:00']));
    [, $c2] = ($this->llamar)('store', ($this->compra)(['fecha_hora' => '2026-11-30 09:00:00', 'proveedor_id' => null], [($this->linea)(['reactivo_id' => 3, 'precio' => 10])]));
    ($this->llamar)('apertura', ['fecha_hora' => '2026-11-30 07:00:00', 'detalles' => [($this->linea)(['reactivo_id' => 1, 'precio' => 0])]]);
    ($this->llamar)('destroy', ['motivo' => 'x'], [$c2['id']]);
    DB::table('lab_consumos')->insert(['reactivo_id' => 2, 'lab_compra_detalle_id' => $c1['detalles'][0]['id'], 'cantidad_por_prueba' => 5,
        'cantidad' => 5, 'fecha_hora' => now(), 'estado' => 'ACTIVO']);

    [, $todo] = ($this->llamar)('index');
    expect($todo['resumen'])->toEqual(['total_compras' => 700, 'total_anuladas' => 20, 'cantidad' => 3])
        ->and(array_column($todo['compras']['data'], 'id'))->toHaveCount(3)
        ->and(($this->llamar)('index', ['es_apertura' => 'true'])[1]['compras']['total'])->toBe(1)
        ->and(($this->llamar)('index', ['estado' => 'ANULADO'])[1]['compras']['data'][0]['id'])->toBe($c2['id'])
        ->and(($this->llamar)('index', ['fecha_inicio' => '2026-11-25'])[1]['compras']['total'])->toBe(2)
        ->and(($this->llamar)('index', ['proveedor_id' => 1])[1]['compras']['total'])->toBe(1);

    $detalle = ($this->llamar)('show', [], [$c1['id']])[1];
    expect($detalle['proveedor']['nombre'])->toBe('DISTRIBUIDORA LAB')
        ->and($detalle['detalles'][0])->toMatchArray(['consumido' => 5, 'salido' => 0, 'saldo' => 195])
        ->and(($this->llamar)('show', [], [$c2['id']])[1]['detalles'][0]['saldo'])->toEqual(0);

    // Un proveedor borrado sigue apareciendo en sus compras.
    DB::table('proveedores')->where('id', 1)->update(['deleted_at' => now()]);
    expect(($this->llamar)('show', [], [$c1['id']])[1]['proveedor']['nombre'])->toBe('DISTRIBUIDORA LAB');
});

it('exporta el listado y el detalle a Excel con los filtros', function () {
    Excel::fake();
    [, $compra] = ($this->llamar)('store', ($this->compra)());
    ($this->llamar)('apertura', ['fecha_hora' => '2026-11-30 07:00:00', 'detalles' => [($this->linea)(['reactivo_id' => 1, 'precio' => 0])]]);

    ($this->llamar)('exportExcel', ['es_apertura' => 'false']);
    Excel::assertDownloaded('compras_laboratorio_20261201_100000.xlsx', fn (LabComprasExport $export) => $export->collection()->count() === 1
        && $export->collection()->first()[2] === 'COMPRA');

    ($this->llamar)('exportDetalleExcel', [], [$compra['id']]);
    Excel::assertDownloaded("compra_laboratorio_{$compra['id']}_20261201_100000.xlsx", function (LabCompraDetalleExport $export) {
        $filas = $export->array();

        return $filas[5][1] === 'TIRAS DE ORINA' && $filas[5][6] === '=E6*F6' && $filas[5][9] === '=IF(F6=0,0,H6/F6)' && end($filas)[8] === '=SUM(I6:I6)';
    });
});

it('lista y crea proveedores con los endpoints de laboratorio', function () {
    DB::table('proveedores')->insert(['id' => 2, 'nombre' => 'INACTIVO SRL', 'estado' => 'INACTIVO']);

    expect(array_column(($this->llamar)('index', [], [], LabProveedorController::class)[1], 'nombre'))->toBe(['DISTRIBUIDORA LAB'])
        ->and(($this->llamar)('store', ['nombre' => ' insumos médicos '], [], LabProveedorController::class))
        ->toBe([201, ['id' => 3, 'nombre' => 'INSUMOS MÉDICOS', 'nit' => null]]);

    $this->permisos = ['Ver Compras Laboratorio'];
    expect(($this->llamar)('store', ['nombre' => 'X'], [], LabProveedorController::class)[0])->toBe(403);
});

it('form-data trae reactivos e insumos activos con su stock y si ya tienen lotes', function () {
    ($this->llamar)('store', ($this->compra)());

    $reactivos = collect(($this->llamar)('formData')[1]['reactivos'])->keyBy('id');
    expect($reactivos->keys()->all())->toBe([1, 3, 2])
        ->and($reactivos[2])->toMatchArray(['tiene_lotes' => true, 'stock' => 200])
        ->and($reactivos[1])->toMatchArray(['tiene_lotes' => false, 'stock' => 0, 'stock_actual' => '480.000'])
        ->and($reactivos[3]['tipo'])->toBe('INSUMO');
});
