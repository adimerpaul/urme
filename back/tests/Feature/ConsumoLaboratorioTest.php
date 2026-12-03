<?php

use App\Http\Controllers\LabCompraController;
use App\Http\Controllers\SolicitudeController;
use App\Models\Paciente;
use App\Models\Producto;
use App\Models\ProductoLaboratorioDato;
use App\Models\ProductoPerfilItem;
use App\Models\Solicitude;
use App\Models\TipoProducto;
use App\Models\TipoProductoPadre;
use App\Models\User;
use App\Services\StockLaboratorio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\EsquemaLaboratorio;

/*
 * Consumo automático de reactivos por las solicitudes (Fase 4 de
 * docs/ANALISIS_COMPRAS_LABORATORIO.md). SolicitudeController real sobre SQLite
 * en memoria con las migraciones de laboratorio reales.
 */
beforeEach(function () {
    EsquemaLaboratorio::crear();
    config(['laboratorio.compras_habilitado' => true, 'laboratorio.perfiles_habilitado' => true]);
    Carbon::setTestNow('2026-12-01 10:00:00');

    $padre = TipoProductoPadre::create(['nombre' => 'LABORATORIO', 'es_laboratorio' => true]);
    $area = TipoProducto::create(['nombre' => 'QUÍMICA', 'tipo_producto_padre_id' => $padre->id]);
    $this->dato = [];
    $examen = function (string $nombre, array $datos = ['valor']) use ($area) {
        $producto = Producto::create(['nombre' => $nombre, 'precio' => 30, 'tipo_producto_id' => $area->id]);
        foreach ($datos as $i => $dato) {
            $this->dato[$nombre][$dato] = ProductoLaboratorioDato::create(['producto_id' => $producto->id, 'nombre' => "$nombre $dato",
                'nombre_variable' => mb_strtolower($nombre).'_'.$dato, 'orden' => $i, 'valor_defecto' => $dato === 'defecto' ? 'NEGATIVO' : null])->id;
        }

        return $producto;
    };
    $this->glucosa = $examen('GLUCOSA');
    $this->colesterol = $examen('COLESTEROL');
    $this->sodio = $examen('SODIO');
    $this->cloro = $examen('CLORO');
    $this->calcio = $examen('CALCIO');
    $this->potasio = $examen('POTASIO');                       // sin reactivo vinculado
    $this->hdl = $examen('HDL', ['medido', 'calculado']);     // «calculado» es fórmula
    $this->orina = $examen('ORINA', ['defecto']);             // valor por defecto NEGATIVO
    DB::table('producto_laboratorio_formulas')->insert(['producto_id' => $this->hdl->id, 'producto_laboratorio_dato_id' => $this->dato['HDL']['calculado'],
        'nombre' => 'HDL CALCULADO', 'nombre_variable' => 'hdl_calc', 'formula' => 'hdl_medido * 2']);
    $perfil = function (string $nombre, array $examenes) use ($area) {
        $perfil = Producto::create(['nombre' => $nombre, 'precio' => 80, 'tipo_producto_id' => $area->id, 'es_perfil' => true]);
        foreach ($examenes as $i => $examen) {
            ProductoPerfilItem::create(['perfil_id' => $perfil->id, 'producto_id' => $examen->id, 'orden' => $i]);
        }

        return $perfil;
    };
    $this->ionograma = $perfil('IONOGRAMA', [$this->sodio, $this->cloro]);
    $this->mineral = $perfil('MINERAL', [$this->cloro, $this->calcio]);
    $this->paciente = Paciente::create(['nombre_completo' => 'PACIENTE PRUEBA']);

    // Reactivos y vínculos examen → reactivo (cantidad por prueba).
    DB::table('reactivos')->insert([
        ['id' => 1, 'nombre' => 'R GLUCOSA', 'unidad' => 'ML'], ['id' => 2, 'nombre' => 'R COLESTEROL', 'unidad' => 'ML'],
        ['id' => 3, 'nombre' => 'R ELECTROLITOS', 'unidad' => 'ML'], ['id' => 4, 'nombre' => 'R HDL', 'unidad' => 'ML'],
        ['id' => 5, 'nombre' => 'TIRAS', 'unidad' => 'TIRA'], ['id' => 6, 'nombre' => 'R SIN CANTIDAD', 'unidad' => 'ML'],
    ]);
    $vinculo = fn (Producto $examen, int $reactivo, float $cantidad) => DB::table('servicio_laboratorio_reactivos')
        ->insertGetId(['producto_id' => $examen->id, 'reactivo_id' => $reactivo, 'cantidad' => $cantidad]);
    $this->vinculoGlucosa = $vinculo($this->glucosa, 1, 3);
    $vinculo($this->colesterol, 2, 15);
    $vinculo($this->sodio, 3, 1);
    $vinculo($this->cloro, 3, 2);
    $vinculo($this->calcio, 3, 1);
    $vinculo($this->hdl, 4, 1);
    $vinculo($this->orina, 5, 1);
    $vinculo($this->glucosa, 6, 0);       // cantidad 0: no consume

    // Apertura del 30/11 07:00 con sus lotes.
    $apertura = DB::table('lab_compras')->insertGetId(['user_id' => 1, 'fecha_hora' => '2026-11-30 07:00:00', 'es_apertura' => true, 'estado' => 'ACTIVO']);
    $this->aperturaId = $apertura;
    $this->lote = [];
    foreach ([['GA', 1, 2, '2027-03-31'], ['GB', 1, 100, '2027-08-31'], ['C', 2, 10, '2027-05-31'], ['E', 3, 100, null],
        ['H', 4, 50, null], ['T', 5, 50, null], ['S', 6, 50, null]] as [$nombre, $reactivo, $cantidad, $vence]) {
        $this->lote[$nombre] = DB::table('lab_compra_detalles')->insertGetId(['lab_compra_id' => $apertura, 'reactivo_id' => $reactivo,
            'presentacion' => 'INVENTARIO INICIAL', 'cantidad_presentaciones' => $cantidad, 'contenido_por_presentacion' => 1,
            'cantidad' => $cantidad, 'lote' => $nombre, 'fecha_vencimiento' => $vence]);
    }

    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->shouldReceive('hasPermissionTo')->andReturnTrue();
    $usuario->id = 1;
    $peticion = function (array $datos, string $metodo) use ($usuario) {
        $request = Request::create('/', $metodo, $datos);
        $request->setUserResolver(fn () => $usuario);

        return $request;
    };
    // Resultados: [examen => valor] usando su primer dato (o el dato indicado con 'EXAMEN.dato').
    $payload = function (array $productos, array $valores, string $fecha, string $hora) {
        $resultados = [];
        foreach ($valores as $clave => $valor) {
            [$examen, $dato] = array_pad(explode('.', $clave), 2, null);
            $resultados[] = ['producto_laboratorio_dato_id' => $dato ? $this->dato[$examen][$dato] : array_values($this->dato[$examen])[0], 'valor' => $valor];
        }

        return ['codigo_laboratorio' => 'F4', 'paciente_id' => $this->paciente->id, 'fecha_solicitud' => $fecha, 'hora_solicitud' => $hora,
            'producto_ids' => array_map(fn ($p) => $p->id, $productos), 'resultados' => $resultados];
    };
    $this->crear = fn (array $productos, array $valores = [], string $fecha = '2026-12-01', string $hora = '09:00') => (new SolicitudeController)
        ->store($peticion($payload($productos, $valores, $fecha, $hora), 'POST'))->getData(true);
    $this->editar = fn (int $id, array $productos, array $valores = [], string $fecha = '2026-12-01', string $hora = '09:00') => (new SolicitudeController)
        ->update($peticion($payload($productos, $valores, $fecha, $hora), 'PUT'), Solicitude::findOrFail($id))->getData(true);
    $this->eliminar = fn (int $id) => (new SolicitudeController)->destroy($peticion([], 'DELETE'), Solicitude::findOrFail($id));
    $this->anularCompra = function (int $id) use ($peticion) {
        try {
            return (new LabCompraController)->destroy($peticion(['motivo' => 'prueba'], 'DELETE'), $id)->getStatusCode();
        } catch (HttpException $e) {
            return $e->getMessage();
        }
    };

    // Consumos activos de la solicitud: [lote o SIN LOTE, cantidad] por examen.
    $this->consumos = fn (int $solicitud, string $estado = 'ACTIVO') => DB::table('lab_consumos as c')
        ->leftJoin('lab_compra_detalles as l', 'l.id', '=', 'c.lab_compra_detalle_id')
        ->join('productos as p', 'p.id', '=', 'c.producto_id')
        ->where('c.solicitude_id', $solicitud)->where('c.estado', $estado)->orderBy('c.id')
        ->get(['p.nombre', 'l.lote', 'c.cantidad', 'c.cantidad_por_prueba', 'c.motivo_reversion'])
        ->map(fn ($c) => [$c->nombre, $c->lote ?? 'SIN LOTE', (float) $c->cantidad] + ($estado === 'REVERTIDO' ? [3 => $c->motivo_reversion] : []))
        ->all();
});

afterEach(fn () => Carbon::setTestNow());

it('con el interruptor apagado no registra nada y la respuesta no cambia', function () {
    config(['laboratorio.compras_habilitado' => false]);
    $datos = ($this->crear)([$this->glucosa, $this->colesterol], ['GLUCOSA' => '90', 'COLESTEROL' => '180']);
    ($this->editar)($datos['id'], [$this->glucosa], ['GLUCOSA' => '95']);

    expect($datos)->not->toHaveKey('avisos_inventario')
        ->and(DB::table('lab_consumos')->count())->toBe(0)
        ->and(($this->eliminar)($datos['id'])->getData(true))->toBe(['message' => 'Solicitud eliminada'])
        ->and(Solicitude::withTrashed()->find($datos['id'])->trashed())->toBeTrue();
});

it('consume por FEFO la cantidad configurada al guardar un examen con resultado', function () {
    $datos = ($this->crear)([$this->glucosa, $this->potasio], ['GLUCOSA' => '90', 'POTASIO' => '4.1']);

    expect(($this->consumos)($datos['id']))->toBe([['GLUCOSA', 'GA', 2.0], ['GLUCOSA', 'GB', 1.0]])
        ->and(DB::table('lab_consumos')->value('cantidad_por_prueba'))->toEqual('3.0000')
        ->and(StockLaboratorio::saldoLote($this->lote['GA']))->toBe(0.0)
        ->and(StockLaboratorio::saldoLote($this->lote['GB']))->toBe(99.0)
        ->and($datos)->not->toHaveKey('avisos_inventario')
        // Reactivo con cantidad 0 y examen sin reactivo: no consumen.
        ->and(DB::table('lab_consumos')->where('reactivo_id', 6)->count())->toBe(0);
});

it('con faltante guarda igual, registra el consumo sin lote y avisa', function () {
    $datos = ($this->crear)([$this->colesterol], ['COLESTEROL' => '180']);

    expect($datos['laboratorio_items'][0]['resultados'][0]['valor'])->toBe('180')
        ->and(($this->consumos)($datos['id']))->toBe([['COLESTEROL', 'C', 10.0], ['COLESTEROL', 'SIN LOTE', 5.0]])
        ->and($datos['avisos_inventario'])->toBe(['Stock insuficiente de R COLESTEROL: faltan 5 ML (registrado como consumo sin lote).'])
        ->and(StockLaboratorio::stockReactivo(2))->toBe(-5.0);
});

it('sin resultado no consume; las fórmulas no cuentan y los valores por defecto sí', function () {
    $sinValor = ($this->crear)([$this->glucosa, $this->hdl], ['GLUCOSA' => '  ', 'HDL.calculado' => '50']);
    $porDefecto = ($this->crear)([$this->orina], ['ORINA' => 'NEGATIVO']);

    expect(($this->consumos)($sinValor['id']))->toBe([])
        ->and(($this->consumos)($porDefecto['id']))->toBe([['ORINA', 'T', 1.0]]);

    // Al cargar el dato medido de HDL, consume.
    ($this->editar)($sinValor['id'], [$this->glucosa, $this->hdl], ['HDL.medido' => '25', 'HDL.calculado' => '50']);
    expect(($this->consumos)($sinValor['id']))->toBe([['HDL', 'H', 1.0]]);
});

it('editar es idempotente: sin cambios no duplica; agregar consume solo lo nuevo; quitar o vaciar revierte al mismo lote', function () {
    $datos = ($this->crear)([$this->glucosa, $this->colesterol], ['GLUCOSA' => '90', 'COLESTEROL' => '180']);
    $id = $datos['id'];
    ($this->editar)($id, [$this->glucosa, $this->colesterol], ['GLUCOSA' => '90', 'COLESTEROL' => '180']);
    ($this->editar)($id, [$this->glucosa, $this->colesterol], ['GLUCOSA' => '91', 'COLESTEROL' => '180']);
    expect(DB::table('lab_consumos')->count())->toBe(4);

    ($this->editar)($id, [$this->glucosa, $this->colesterol, $this->calcio], ['GLUCOSA' => '91', 'COLESTEROL' => '180', 'CALCIO' => '9']);
    expect(DB::table('lab_consumos')->count())->toBe(5)
        ->and(collect(($this->consumos)($id))->last())->toBe(['CALCIO', 'E', 1.0]);

    // Quitar GLUCOSA y vaciar COLESTEROL: sus consumos se revierten y el saldo vuelve a los mismos lotes.
    ($this->editar)($id, [$this->colesterol, $this->calcio], ['COLESTEROL' => '', 'CALCIO' => '9']);
    expect(($this->consumos)($id))->toBe([['CALCIO', 'E', 1.0]])
        ->and(($this->consumos)($id, 'REVERTIDO'))->toBe([
            ['GLUCOSA', 'GA', 2.0, 'EXAMEN QUITADO'], ['GLUCOSA', 'GB', 1.0, 'EXAMEN QUITADO'],
            ['COLESTEROL', 'C', 10.0, 'RESULTADOS BORRADOS'], ['COLESTEROL', 'SIN LOTE', 5.0, 'RESULTADOS BORRADOS'],
        ])
        ->and(StockLaboratorio::saldoLote($this->lote['GA']))->toBe(2.0)
        ->and(StockLaboratorio::saldoLote($this->lote['C']))->toBe(10.0)
        ->and(StockLaboratorio::stockReactivo(2))->toBe(10.0);

    // Volver a cargar el resultado consume de nuevo.
    ($this->editar)($id, [$this->colesterol, $this->calcio], ['COLESTEROL' => '170', 'CALCIO' => '9']);
    expect(DB::table('lab_consumos')->where('estado', 'ACTIVO')->where('reactivo_id', 2)->sum('cantidad'))->toEqual(15);
});

it('copia la cantidad del momento: cambiar la configuración no cambia los consumos anteriores', function () {
    $datos = ($this->crear)([$this->glucosa], ['GLUCOSA' => '90']);
    DB::table('servicio_laboratorio_reactivos')->where('id', $this->vinculoGlucosa)->update(['cantidad' => 5]);
    ($this->editar)($datos['id'], [$this->glucosa], ['GLUCOSA' => '90']);

    expect(DB::table('lab_consumos')->where('estado', 'ACTIVO')->pluck('cantidad_por_prueba')->unique()->values()->all())->toEqual(['3.0000'])
        ->and(DB::table('lab_consumos')->sum('cantidad'))->toEqual(3);

    // Otra solicitud ya usa la cantidad nueva.
    $otra = ($this->crear)([$this->glucosa], ['GLUCOSA' => '88']);
    expect(collect(($this->consumos)($otra['id']))->sum(2))->toBe(5.0);
});

it('eliminar la solicitud revierte todos sus consumos', function () {
    $datos = ($this->crear)([$this->glucosa, $this->colesterol], ['GLUCOSA' => '90', 'COLESTEROL' => '180']);
    ($this->eliminar)($datos['id']);

    expect(DB::table('lab_consumos')->where('estado', 'ACTIVO')->count())->toBe(0)
        ->and(DB::table('lab_consumos')->where('motivo_reversion', 'SOLICITUD ELIMINADA')->count())->toBe(4)
        ->and(StockLaboratorio::stockReactivo(1))->toBe(102.0)
        ->and(StockLaboratorio::stockReactivo(2))->toBe(10.0);
});

it('una solicitud con fecha anterior a la apertura no consume, ni al crearse ni al editarse', function () {
    $datos = ($this->crear)([$this->glucosa], ['GLUCOSA' => '90'], '2026-11-30', '06:59');
    ($this->editar)($datos['id'], [$this->glucosa, $this->calcio], ['GLUCOSA' => '90', 'CALCIO' => '9'], '2026-11-30', '06:59');
    expect(DB::table('lab_consumos')->count())->toBe(0);

    // A la hora de la apertura ya consume.
    $enElCorte = ($this->crear)([$this->glucosa], ['GLUCOSA' => '90'], '2026-11-30', '07:00');
    expect(($this->consumos)($enElCorte['id']))->toHaveCount(2);
});

it('perfiles: cada examen expandido consume y un examen compartido una sola vez', function () {
    $datos = ($this->crear)([$this->ionograma, $this->mineral], ['SODIO' => '140', 'CLORO' => '100', 'CALCIO' => '9']);

    expect($datos['avisos'])->toHaveCount(1)
        ->and(($this->consumos)($datos['id']))->toBe([['SODIO', 'E', 1.0], ['CLORO', 'E', 2.0], ['CALCIO', 'E', 1.0]])
        ->and(StockLaboratorio::saldoLote($this->lote['E']))->toBe(96.0);
});

it('una solicitud anterior al interruptor no se procesa hasta que se guarda con el interruptor encendido', function () {
    config(['laboratorio.compras_habilitado' => false]);
    $datos = ($this->crear)([$this->glucosa], ['GLUCOSA' => '90']);
    config(['laboratorio.compras_habilitado' => true]);
    expect(DB::table('lab_consumos')->count())->toBe(0);

    ($this->editar)($datos['id'], [$this->glucosa], ['GLUCOSA' => '90']);
    expect(($this->consumos)($datos['id']))->toHaveCount(2);
});

it('un error del consumo no impide guardar la solicitud: se deshace solo el consumo y avisa', function () {
    Schema::drop('lab_consumos');
    $datos = ($this->crear)([$this->glucosa], ['GLUCOSA' => '90']);

    expect(Solicitude::find($datos['id']))->not->toBeNull()
        ->and($datos['laboratorio_items'][0]['resultados'][0]['valor'])->toBe('90')
        ->and($datos['avisos_inventario'][0])->toStartWith('No se pudo registrar el consumo de reactivos de la solicitud LAB-20261201-')
        // El error queda registrado para las alertas (Fase 5).
        ->and(DB::table('lab_consumo_errores')->whereNull('resuelto_en')->get(['solicitude_id', 'operacion'])->map(fn ($e) => (array) $e)->all())
        ->toEqual([['solicitude_id' => $datos['id'], 'operacion' => 'GUARDAR']]);
});

it('no se puede anular la compra cuyos lotes tienen consumos', function () {
    ($this->crear)([$this->glucosa], ['GLUCOSA' => '90']);

    expect(($this->anularCompra)($this->aperturaId))->toContain('No se puede anular: hay lotes con consumos')
        ->and(($this->anularCompra)($this->aperturaId))->toContain('R GLUCOSA (lote GA): consumido 2');
});
