<?php

use App\Exports\LabReporteExport;
use App\Http\Controllers\LabReporteController;
use App\Http\Controllers\ReactivoController;
use App\Models\Reactivo;
use App\Models\Solicitude;
use App\Models\User;
use App\Services\AlertasLaboratorio;
use App\Services\ConsumoLaboratorio;
use App\Services\KardexLaboratorio;
use App\Services\ReportesLaboratorio;
use App\Services\StockLaboratorio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\EsquemaLaboratorio;

/*
 * Fase 5: kardex, inventario valorizado, reportes, alertas y Reactivos con el
 * inventario de laboratorio. SQLite en memoria con las migraciones reales.
 *
 * Escenario de GLUCOSA (reactivo 1, ML):
 *   30/11 07:00 apertura: lote A 100 a 0,20 (vence 2027) y lote B 50 a 0,30 (vence 10/12/2026)
 *   01/12 08:00 compra: lote C 30 a 0,25 · compra D (lote D 20 a 0,40) anulada el 01/12 12:00
 *   01/12 09:00 consumo 10 de A · 09:30 consumo 5 de B, revertido 11:00 · 10:00 faltante sin lote 3
 *   01/12 13:00 baja 4 de B · 14:00 salida por uso 2 de C, anulada 15:00
 *   Stock = A 90 + B 46 + C 30 − 3 = 163; valor = 18 + 13,8 + 7,5 = 39,30
 */
beforeEach(function () {
    EsquemaLaboratorio::crear();
    config(['laboratorio.compras_habilitado' => true]);
    Carbon::setTestNow('2026-12-02 10:00:00');

    DB::table('reactivos')->insert([
        ['id' => 1, 'codigo' => 'R-1', 'nombre' => 'GLUCOSA', 'unidad' => 'ML', 'tipo' => 'REACTIVO', 'stock_actual' => 480, 'stock_minimo' => 200, 'estado' => 'ACTIVO'],
        ['id' => 2, 'codigo' => 'I-1', 'nombre' => 'GUANTES', 'unidad' => 'PAR', 'tipo' => 'INSUMO', 'stock_actual' => 0, 'stock_minimo' => 0, 'estado' => 'ACTIVO'],
    ]);
    DB::table('proveedores')->insert(['id' => 1, 'nombre' => 'DISTRIBUIDORA LAB']);
    $compra = fn (array $datos) => DB::table('lab_compras')->insertGetId(['user_id' => 1, 'estado' => 'ACTIVO', ...$datos]);
    $lote = fn (int $compra, string $nombre, float $cantidad, float $costo, ?string $vence, int $reactivo = 1) => DB::table('lab_compra_detalles')->insertGetId([
        'lab_compra_id' => $compra, 'reactivo_id' => $reactivo, 'presentacion' => 'FRASCO', 'cantidad_presentaciones' => $cantidad,
        'contenido_por_presentacion' => 1, 'cantidad' => $cantidad, 'precio' => $costo, 'total' => round($cantidad * $costo, 2),
        'costo_unitario' => $costo, 'lote' => $nombre, 'fecha_vencimiento' => $vence]);

    $apertura = $compra(['fecha_hora' => '2026-11-30 07:00:00', 'es_apertura' => true, 'total' => 35]);
    $this->lote = ['A' => $lote($apertura, 'A', 100, 0.2, '2027-06-30'), 'B' => $lote($apertura, 'B', 50, 0.3, '2026-12-10')];
    $c = $compra(['fecha_hora' => '2026-12-01 08:00:00', 'proveedor_id' => 1, 'nro_factura' => 'F-1', 'tipo_pago' => 'TRANSFERENCIA', 'total' => 7.5]);
    $this->lote['C'] = $lote($c, 'C', 30, 0.25, '2027-01-31');
    $this->lote['G'] = $lote($c, 'G', 40, 1.5, null, 2);
    $d = $compra(['fecha_hora' => '2026-12-01 08:30:00', 'proveedor_id' => 1, 'total' => 8, 'estado' => 'ANULADO', 'anulado_en' => '2026-12-01 12:00:00',
        'anulado_por_id' => 1, 'motivo_anulacion' => 'DUPLICADA']);
    $this->lote['D'] = $lote($d, 'D', 20, 0.4, '2027-01-31');

    // Una solicitud con su ítem, para los consumos.
    DB::table('productos')->insert(['id' => 10, 'nombre' => 'GLUCOSA EN SANGRE']);
    DB::table('solicitudes')->insert(['id' => 1, 'codigo_solicitud' => 'LAB-20261201-00001', 'fecha_solicitud' => '2026-12-01', 'hora_solicitud' => '08:50']);
    DB::table('solicitud_laboratorio_items')->insert([['id' => 1, 'solicitude_id' => 1, 'producto_id' => 10, 'producto_nombre' => 'GLUCOSA EN SANGRE'],
        ['id' => 2, 'solicitude_id' => 1, 'producto_id' => 10, 'producto_nombre' => 'GLUCOSA EN SANGRE']]);
    $consumo = fn (?int $lote, float $cantidad, string $fecha, array $extra = []) => DB::table('lab_consumos')->insert([
        'reactivo_id' => 1, 'lab_compra_detalle_id' => $lote, 'solicitude_id' => 1, 'solicitud_laboratorio_item_id' => $extra['item'] ?? 1,
        'producto_id' => 10, 'cantidad_por_prueba' => $cantidad, 'cantidad' => $cantidad, 'fecha_hora' => $fecha, 'user_id' => 1,
        'estado' => isset($extra['revertido']) ? 'REVERTIDO' : 'ACTIVO', 'revertido_en' => $extra['revertido'] ?? null,
        'motivo_reversion' => isset($extra['revertido']) ? 'EXAMEN QUITADO' : null]);
    $consumo($this->lote['A'], 10, '2026-12-01 09:00:00');
    $consumo($this->lote['B'], 5, '2026-12-01 09:30:00', ['revertido' => '2026-12-01 11:00:00']);
    $consumo(null, 3, '2026-12-01 10:00:00', ['item' => 2]);
    $salida = function (string $tipo, string $motivo, int $lote, float $cantidad, float $costo, string $fecha, ?string $anulada = null) {
        $id = DB::table('lab_salidas')->insertGetId(['tipo' => $tipo, 'motivo' => $motivo, 'user_id' => 1, 'fecha_hora' => $fecha,
            'estado' => $anulada ? 'ANULADO' : 'ACTIVO', 'anulado_en' => $anulada, 'anulado_por_id' => $anulada ? 1 : null]);
        DB::table('lab_salida_detalles')->insert(['lab_salida_id' => $id, 'lab_compra_detalle_id' => $lote, 'reactivo_id' => 1, 'cantidad' => $cantidad, 'costo_unitario' => $costo]);
    };
    $salida('BAJA', 'DAÑO', $this->lote['B'], 4, 0.3, '2026-12-01 13:00:00');
    $salida('USO', 'REPETICIÓN', $this->lote['C'], 2, 0.25, '2026-12-01 14:00:00', '2026-12-01 15:00:00');

    $this->permisos = ['Ver Inventario Laboratorio', 'Ver Reactivos', 'Crear Reactivos', 'Editar Reactivos', 'Eliminar Reactivos'];
    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->id = 1;
    $usuario->shouldReceive('hasPermissionTo')->andReturnUsing(fn ($p) => in_array($p, $this->permisos, true));
    $this->llamar = function (string $controlador, string $metodo, array $datos = [], array $args = [], string $verbo = 'GET') use ($usuario) {
        $request = Request::create('/', $verbo, $datos);
        $request->setUserResolver(fn () => $usuario);
        try {
            $r = (new $controlador)->{$metodo}($request, ...$args);

            return [$r->getStatusCode(), method_exists($r, 'getData') ? $r->getData(true) : $r];
        } catch (HttpException $e) {
            return [$e->getStatusCode(), $e->getMessage()];
        } catch (ValidationException $e) {
            return [422, $e->errors()];
        }
    };
});

afterEach(fn () => Carbon::setTestNow());

it('cuadra: el saldo final del kardex = stock calculado = inventario valorizado', function () {
    $kardex = KardexLaboratorio::kardex(Reactivo::find(1), '2026-11-01', '2026-12-02');
    $inventario = KardexLaboratorio::inventario(now()->endOfDay())[1];

    expect(StockLaboratorio::stockReactivo(1))->toBe(163.0)
        ->and($kardex['saldo_final'])->toBe(163.0)
        ->and($inventario['saldo'])->toBe(163.0)
        ->and($kardex['valor_final'])->toBe(39.3)
        ->and($inventario['valor'])->toBe(39.3)
        ->and($inventario['sin_lote'])->toBe(-3.0)
        ->and(collect($inventario['lotes'])->pluck('saldo', 'lote')->all())->toBe(['A' => 90.0, 'B' => 46.0, 'C' => 30.0])
        // Insumo con su propio lote.
        ->and(KardexLaboratorio::kardex(Reactivo::find(2), '2026-11-01', '2026-12-02')['saldo_final'])->toBe(StockLaboratorio::stockReactivo(2));
});

it('el kardex lista apertura, compras, consumos, reversiones, bajas, salidas y anulaciones con saldo acumulado', function () {
    $k = KardexLaboratorio::kardex(Reactivo::find(1), '2026-12-01', '2026-12-01');

    expect($k['saldo_inicial'])->toBe(150.0)
        ->and($k['valor_inicial'])->toBe(35.0)
        ->and(array_map(fn ($m) => [substr($m['fecha'], 11, 5), $m['tipo'], $m['lote'], $m['entrada'] - $m['salida'], $m['saldo']], $k['movimientos']))->toBe([
            ['08:00', 'COMPRA', 'C', 30.0, 180.0],
            ['08:30', 'COMPRA', 'D', 20.0, 200.0],
            ['09:00', 'CONSUMO', 'A', -10.0, 190.0],
            ['09:30', 'CONSUMO', 'B', -5.0, 185.0],
            ['10:00', 'CONSUMO', 'SIN LOTE', -3.0, 182.0],
            ['11:00', 'REVERSIÓN DE CONSUMO', 'B', 5.0, 187.0],
            ['12:00', 'ANULACIÓN DE COMPRA', 'D', -20.0, 167.0],
            ['13:00', 'BAJA', 'B', -4.0, 163.0],
            ['14:00', 'SALIDA POR USO', 'C', -2.0, 161.0],
            ['15:00', 'ANULACIÓN DE SALIDA POR USO', 'C', 2.0, 163.0],
        ])
        ->and($k['movimientos'][2]['documento'])->toBe('LAB-20261201-00001')
        ->and($k['movimientos'][2]['detalle'])->toBe('GLUCOSA EN SANGRE')
        ->and($k['movimientos'][2]['valor'])->toBe(-2.0)
        ->and($k['total_entradas'])->toBe(57.0)
        ->and($k['total_salidas'])->toBe(44.0);
});

it('el inventario a una fecha pasada solo cuenta los movimientos hasta ese día', function () {
    $inv = ReportesLaboratorio::inventario('2026-11-30');
    expect($inv['secciones'][0]['filas'])->toBe([['codigo' => 'R-1', 'reactivo' => 'GLUCOSA', 'tipo' => 'REACTIVO', 'unidad' => 'ML', 'saldo' => 150.0,
        'sin_lote' => 0.0, 'stock_minimo' => 200.0, 'valor' => 35.0]])
        ->and($inv['resumen'][2])->toBe(['Valor total (Bs.)', 35.0, 'moneda']);

    $hoy = ReportesLaboratorio::inventario('2026-12-02');
    expect(collect($hoy['secciones'][0]['filas'])->pluck('valor', 'reactivo')->all())->toBe(['GLUCOSA' => 39.3, 'GUANTES' => 60.0])
        ->and($hoy['resumen'][2][1])->toBe(99.3);
});

it('reporta consumo por reactivo y examen, compras por proveedor y salidas por motivo', function () {
    $consumo = ReportesLaboratorio::consumo('2026-12-01', '2026-12-01');
    expect($consumo['secciones'][0]['filas'])->toBe([['codigo' => 'R-1', 'reactivo' => 'GLUCOSA', 'unidad' => 'ML', 'pruebas' => 2, 'cantidad' => 13.0,
        'sin_lote' => 3.0, 'valor' => 2.0]])
        ->and($consumo['secciones'][1]['filas'][0])->toMatchArray(['examen' => 'GLUCOSA EN SANGRE', 'cantidad' => 13.0]);

    $compras = ReportesLaboratorio::compras('2026-11-01', '2026-12-02');
    expect($compras['secciones'][0]['filas'])->toBe([
        ['proveedor' => 'DISTRIBUIDORA LAB', 'compras' => 1, 'lotes' => 2, 'total' => 7.5],
        ['proveedor' => 'INVENTARIO INICIAL (APERTURA)', 'compras' => 1, 'lotes' => 2, 'total' => 35.0],
    ])->and($compras['resumen'][0])->toBe(['Compras', 1, 'numero']);

    $salidas = ReportesLaboratorio::salidas('2026-12-01', '2026-12-01');
    expect($salidas['secciones'][0]['filas'])->toBe([['tipo' => 'BAJA', 'motivo' => 'DAÑO', 'registros' => 1, 'costo' => 1.2]]);
});

it('las alertas muestran por vencer, vencidos, bajo mínimo, faltantes, errores y solicitudes fuera de corte', function () {
    $vencido = DB::table('lab_compras')->insertGetId(['user_id' => 1, 'fecha_hora' => '2026-11-30 07:00:00', 'estado' => 'ACTIVO', 'es_apertura' => true]);
    DB::table('lab_compra_detalles')->insert(['lab_compra_id' => $vencido, 'reactivo_id' => 1, 'presentacion' => 'X', 'cantidad_presentaciones' => 5,
        'contenido_por_presentacion' => 1, 'cantidad' => 5, 'lote' => 'V', 'fecha_vencimiento' => '2026-12-01']);
    DB::table('lab_consumo_errores')->insert([
        ['solicitude_id' => 1, 'codigo_solicitud' => 'LAB-1', 'operacion' => 'GUARDAR', 'mensaje' => 'Lock wait timeout', 'resuelto_en' => null, 'created_at' => now()],
        ['solicitude_id' => 1, 'codigo_solicitud' => 'LAB-1', 'operacion' => 'GUARDAR', 'mensaje' => 'Resuelto', 'resuelto_en' => now(), 'created_at' => now()],
    ]);
    // Registrada el 01/12 con fecha 29/11 (antes de la apertura del 30/11): no consumió GLUCOSA.
    DB::table('solicitudes')->insert(['id' => 2, 'codigo_solicitud' => 'LAB-20261129-00002', 'fecha_solicitud' => '2026-11-29', 'hora_solicitud' => '10:00',
        'created_at' => '2026-12-01 08:00:00']);
    DB::table('solicitud_laboratorio_items')->insert(['id' => 3, 'solicitude_id' => 2, 'producto_id' => 10, 'producto_nombre' => 'GLUCOSA EN SANGRE']);
    DB::table('solicitud_laboratorio_resultados')->insert(['solicitud_laboratorio_item_id' => 3, 'nombre' => 'GLUCOSA', 'nombre_variable' => 'glu', 'valor' => '90']);
    DB::table('servicio_laboratorio_reactivos')->insert(['producto_id' => 10, 'reactivo_id' => 1, 'cantidad' => 1]);

    $a = AlertasLaboratorio::todas(30)['secciones'];
    expect(array_column($a['por_vencer'], 'lote'))->toBe(['B'])
        ->and($a['por_vencer'][0])->toMatchArray(['dias' => 8, 'saldo' => 46.0])
        ->and(array_column($a['vencidos'], 'lote'))->toBe(['V'])
        ->and($a['bajo_minimo'])->toBe([['reactivo_id' => 1, 'reactivo' => 'GLUCOSA', 'unidad' => 'ML', 'tipo' => 'REACTIVO', 'stock' => 168.0, 'stock_minimo' => 200.0]])
        ->and($a['faltantes'][0])->toMatchArray(['reactivo' => 'GLUCOSA', 'cantidad' => 3.0, 'consumos' => 1])
        ->and(array_column($a['errores'], 'mensaje'))->toBe(['Lock wait timeout'])
        ->and($a['fuera_de_corte'])->toBe([['solicitude_id' => 2, 'codigo_solicitud' => 'LAB-20261129-00002', 'fecha_solicitud' => '2026-11-29 10:00',
            'registrada' => '2026-12-01 08:00', 'examen' => 'GLUCOSA EN SANGRE', 'reactivo' => 'GLUCOSA', 'apertura' => '2026-11-30 07:00']])
        ->and(AlertasLaboratorio::porVencer(5))->toBe([]);
});

it('los endpoints de reportes y alertas responden 404 con el interruptor apagado y exigen permisos', function () {
    config(['laboratorio.compras_habilitado' => false]);
    expect(($this->llamar)(LabReporteController::class, 'reporte', ['fecha' => '2026-12-02'], ['inventario'])[0])->toBe(404)
        ->and(($this->llamar)(LabReporteController::class, 'alertas')[0])->toBe(404);

    config(['laboratorio.compras_habilitado' => true]);
    $this->permisos = ['Ver Reactivos'];
    expect(($this->llamar)(LabReporteController::class, 'reporte', ['fecha' => '2026-12-02'], ['inventario'])[0])->toBe(403)
        ->and(($this->llamar)(LabReporteController::class, 'reporte', ['reactivo_id' => 1, 'desde' => '2026-12-01', 'hasta' => '2026-12-02'], ['kardex'])[0])->toBe(200)
        ->and(($this->llamar)(LabReporteController::class, 'reporte', [], ['otro'])[0])->toBe(404);
});

it('entrega cada reporte en JSON, Excel y PDF con el mismo contenido', function () {
    [$codigo, $json] = ($this->llamar)(LabReporteController::class, 'reporte', ['reactivo_id' => 1, 'desde' => '2026-11-01', 'hasta' => '2026-12-02'], ['kardex']);
    expect($codigo)->toBe(200)
        ->and($json['datos'])->toBe(['saldo_final' => 163, 'valor_final' => 39.3]);

    Excel::fake();
    ($this->llamar)(LabReporteController::class, 'reporte', ['desde' => '2026-12-01', 'hasta' => '2026-12-01', 'formato' => 'excel'], ['salidas']);
    Excel::assertDownloaded('laboratorio_salidas_2026-12-01_2026-12-01.xlsx', function (LabReporteExport $export) {
        $filas = $export->array();

        return $filas[0] === ['BAJAS Y SALIDAS POR USO DE LABORATORIO'] && in_array(['BAJA', 'DAÑO', 1.0, 1.2], $filas, true);
    });

    [$codigo, $pdf] = ($this->llamar)(LabReporteController::class, 'reporte', ['fecha' => '2026-12-02', 'formato' => 'pdf'], ['inventario']);
    expect($codigo)->toBe(200)
        ->and($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(substr($pdf->getContent(), 0, 4))->toBe('%PDF');
});

it('Reactivos con el interruptor: stock calculado (negativo si corresponde), tipo y stock histórico sin editar', function () {
    // Un faltante grande deja GUANTES en negativo.
    DB::table('lab_consumos')->insert(['reactivo_id' => 2, 'cantidad_por_prueba' => 60, 'cantidad' => 60, 'fecha_hora' => now(), 'estado' => 'ACTIVO']);
    $filas = collect(($this->llamar)(ReactivoController::class, 'index')[1]['data'])->keyBy('nombre');
    expect($filas['GLUCOSA'])->toMatchArray(['stock' => 163, 'estado_stock' => 'BAJO MÍNIMO', 'proximo_vencimiento' => '2026-12-10', 'tiene_inventario' => true])
        ->and($filas['GUANTES'])->toMatchArray(['stock' => -20, 'estado_stock' => 'NEGATIVO'])
        ->and(array_column(($this->llamar)(ReactivoController::class, 'index', ['tipo' => 'INSUMO'])[1]['data'], 'nombre'))->toBe(['GUANTES']);

    $datos = ['nombre' => 'GLUCOSA', 'unidad' => 'ML', 'stock_actual' => 1, 'stock_minimo' => 150, 'estado' => 'ACTIVO', 'tipo' => 'REACTIVO', 'servicios' => []];
    expect(($this->llamar)(ReactivoController::class, 'update', $datos, [Reactivo::find(1)], 'PUT')[0])->toBe(200)
        ->and(Reactivo::find(1))->stock_actual->toEqual('480.000')->stock_minimo->toEqual('150.000')
        ->and(($this->llamar)(ReactivoController::class, 'update', [...$datos, 'tipo' => null], [Reactivo::find(1)], 'PUT')[1])->toHaveKey('tipo')
        ->and(($this->llamar)(ReactivoController::class, 'update', [...$datos, 'nombre' => 'GUANTES', 'unidad' => 'PAR', 'tipo' => 'INSUMO',
            'servicios' => [['producto_id' => 10, 'cantidad' => 1]]], [Reactivo::find(2)], 'PUT')[1])
        ->toBe(['servicios' => ['Un insumo no se vincula a exámenes: quite los servicios o cámbielo a REACTIVO.']])
        ->and(($this->llamar)(ReactivoController::class, 'destroy', [], [Reactivo::find(1)], 'DELETE'))
        ->toBe([422, 'El reactivo tiene inventario (lotes o consumos): no se puede eliminar. Márquelo como INACTIVO.']);
});

it('Reactivos con el interruptor apagado: igual que antes (sin stock calculado; stock_actual obligatorio y editable)', function () {
    config(['laboratorio.compras_habilitado' => false]);
    $fila = collect(($this->llamar)(ReactivoController::class, 'index')[1]['data'])->firstWhere('nombre', 'GLUCOSA');
    expect($fila)->not->toHaveKeys(['stock', 'estado_stock', 'proximo_vencimiento']);

    $datos = ['nombre' => 'GLUCOSA', 'unidad' => 'ML', 'stock_minimo' => 150, 'estado' => 'ACTIVO', 'servicios' => []];
    expect(($this->llamar)(ReactivoController::class, 'update', $datos, [Reactivo::find(1)], 'PUT')[1])->toHaveKey('stock_actual')
        ->and(($this->llamar)(ReactivoController::class, 'update', [...$datos, 'stock_actual' => 300, 'tipo' => 'INSUMO'], [Reactivo::find(1)], 'PUT')[0])->toBe(200)
        ->and(Reactivo::find(1))->stock_actual->toEqual('300.000')->tipo->toBe('REACTIVO');
});

it('el error del consumo queda registrado y se resuelve al volver a guardar sin error', function () {
    DB::table('lab_consumo_errores')->insert(['solicitude_id' => 1, 'codigo_solicitud' => 'LAB-20261201-00001', 'operacion' => 'GUARDAR',
        'mensaje' => 'falla anterior', 'created_at' => now()]);
    ConsumoLaboratorio::sincronizar(Solicitude::find(1), 1);

    expect(DB::table('lab_consumo_errores')->whereNull('resuelto_en')->count())->toBe(0);
});

it('con el interruptor apagado, editar un reactivo como lo hace la pantalla no cambia las cantidades por prueba', function () {
    config(['laboratorio.compras_habilitado' => false]);
    DB::table('productos')->insert([['id' => 11, 'nombre' => 'COLESTEROL'], ['id' => 12, 'nombre' => 'HDL']]);
    DB::table('servicio_laboratorio_reactivos')->insert([['producto_id' => 11, 'reactivo_id' => 1, 'cantidad' => 0.5],
        ['producto_id' => 12, 'reactivo_id' => 1, 'cantidad' => 2.25]]);

    // La pantalla (reactivos/index.vue, abrir + guardar) toma la fila del listado y reenvía cada vínculo con su cantidad.
    $fila = collect(($this->llamar)(ReactivoController::class, 'index')[1]['data'])->firstWhere('id', 1);
    $form = [...$fila, 'stock_minimo' => 150, 'servicios' => array_map(fn ($s) => ['producto_id' => $s['producto_id'],
        'cantidad' => (float) $s['cantidad'] ?: 1], $fila['servicios'])];
    expect(($this->llamar)(ReactivoController::class, 'update', $form, [Reactivo::find(1)], 'PUT')[0])->toBe(200);

    expect(DB::table('servicio_laboratorio_reactivos')->whereNull('deleted_at')->orderBy('producto_id')->pluck('cantidad', 'producto_id')->map(fn ($c) => (float) $c)->all())
        ->toBe([11 => 0.5, 12 => 2.25]);
});
