<?php

use App\Http\Controllers\SolicitudeController;
use App\Models\Paciente;
use App\Models\Producto;
use App\Models\ProductoLaboratorioDato;
use App\Models\ProductoPerfilItem;
use App\Models\Solicitude;
use App\Models\TipoProducto;
use App\Models\TipoProductoPadre;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\EsquemaLaboratorio;

/*
 * Visibilidad en el informe (Fase 3): reglas en cadena perfil → prueba → resultado,
 * aplicadas al informe (PDF e impresión HTML) y a la verificación pública.
 * SolicitudeController real sobre SQLite en memoria.
 */
beforeEach(function () {
    EsquemaLaboratorio::crear();
    // Lo que carga el informe además de las tablas del esquema.
    Schema::create('seguros', fn ($t) => [$t->id(), $t->string('nombre')->nullable(), $t->timestamps(), $t->softDeletes()]);
    Schema::create('doctores', fn ($t) => [$t->id(), $t->string('nombre')->nullable(), $t->string('telefono')->nullable(), $t->timestamps(), $t->softDeletes()]);
    Schema::create('especialidades', fn ($t) => [$t->id(), $t->string('nombre')->nullable(), $t->timestamps(), $t->softDeletes()]);
    Schema::create('doctor_especialidad', fn ($t) => [$t->id(), $t->unsignedBigInteger('doctor_id'), $t->unsignedBigInteger('especialidad_id'), $t->timestamps(), $t->softDeletes()]);
    config(['laboratorio.perfiles_habilitado' => true, 'laboratorio.compras_habilitado' => false]);

    $padre = TipoProductoPadre::create(['nombre' => 'LABORATORIO', 'es_laboratorio' => true]);
    $area = fn (string $nombre) => TipoProducto::create(['nombre' => $nombre, 'tipo_producto_padre_id' => $padre->id]);
    $bioquimica = $area('BIOQUIMICA');
    $hematologia = $area('HEMATOLOGIA');
    $coprologia = $area('COPROLOGIA');
    $this->dato = [];
    $examen = function (string $nombre, $area, array $datos = ['RESULTADO'], array $extra = []) {
        $producto = Producto::create(['nombre' => $nombre, 'precio' => 30, 'tipo_producto_id' => $area->id, ...$extra]);
        foreach ($datos as $i => $dato) {
            $this->dato[$nombre][$dato] = ProductoLaboratorioDato::create(['producto_id' => $producto->id, 'nombre' => $dato,
                'nombre_variable' => mb_strtolower(preg_replace('/\W/', '', $nombre.$dato)), 'orden' => $i])->id;
        }

        return $producto;
    };
    $this->glucosa = $examen('GLUCOSA', $bioquimica);
    $this->creatinina = $examen('CREATININA', $bioquimica, ['RESULTADO'], ['descripcion' => 'ENTREGA EN EL DÍA']);
    $this->colesterol = $examen('COLESTEROL', $bioquimica, ['RESULTADO'], ['grupo_reporte' => 'PERFIL LIPÍDICO']);
    $this->trigliceridos = $examen('TRIGLICÉRIDOS', $bioquimica, ['RESULTADO'], ['grupo_reporte' => 'PERFIL LIPÍDICO']);
    $this->hemograma = $examen('HEMOGRAMA', $hematologia, ['HEMOGLOBINA', 'HEMATOCRITO', 'LEUCOCITOS'], ['descripcion' => 'SANGRE CON EDTA']);
    $this->copro = $examen('COPROPARASITOLÓGICO', $coprologia, ['ASPECTO', 'PARÁSITOS']);
    $this->sodio = $examen('SODIO', $bioquimica, ['RESULTADO'], ['descripcion' => 'SUERO']);
    $this->cloro = $examen('CLORO', $bioquimica, ['RESULTADO'], ['descripcion' => 'ORINA']);
    $this->ionograma = Producto::create(['nombre' => 'IONOGRAMA', 'precio' => 80, 'tipo_producto_id' => $bioquimica->id, 'es_perfil' => true]);
    foreach ([$this->sodio, $this->cloro] as $i => $e) {
        ProductoPerfilItem::create(['perfil_id' => $this->ionograma->id, 'producto_id' => $e->id, 'orden' => $i]);
    }
    $this->paciente = Paciente::create(['nombre_completo' => 'PACIENTE PRUEBA']);
    DB::table('users')->where('id', 1)->update(['name' => 'BIOQUÍMICO']);

    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->shouldReceive('hasPermissionTo')->andReturnTrue();
    $usuario->id = 1;
    $usuario->name = 'BIOQUÍMICO';
    $this->peticion = function (array $datos, string $metodo) use ($usuario) {
        $request = Request::create('/', $metodo, $datos);
        $request->setUserResolver(fn () => $usuario);

        return $request;
    };
    // $ocultos: ['pruebas' => [...], 'perfiles' => [...], 'resultados' => ['EXAMEN.DATO', ...]]
    $this->payload = function (array $productos, array $ocultos = []) {
        $resultados = [];
        foreach ($this->dato as $examen => $datos) {
            foreach ($datos as $nombre => $id) {
                $resultados[] = ['producto_laboratorio_dato_id' => $id, 'valor' => '1', 'visible' => ! in_array("$examen.$nombre", $ocultos['resultados'] ?? [], true)];
            }
        }

        return ['codigo_laboratorio' => 'V1', 'paciente_id' => $this->paciente->id, 'fecha_solicitud' => '2026-12-04', 'hora_solicitud' => '09:00',
            'producto_ids' => array_map(fn ($p) => $p->id, $productos), 'resultados' => $resultados,
            'pruebas_ocultas' => array_map(fn ($p) => $p->id, $ocultos['pruebas'] ?? []),
            'perfiles_ocultos' => array_map(fn ($p) => $p->id, $ocultos['perfiles'] ?? [])];
    };
    $this->crear = fn (array $productos, array $ocultos = []) => (new SolicitudeController)
        ->store(($this->peticion)(($this->payload)($productos, $ocultos), 'POST'))->getData(true)['id'];
    $this->editar = fn (int $id, array $productos, array $ocultos = []) => (new SolicitudeController)
        ->update(($this->peticion)(($this->payload)($productos, $ocultos), 'PUT'), Solicitude::findOrFail($id));
    // Informe simplificado: [área o perfil, filas] con [GRUPO], DESCRIPCIÓN y nombres de fila.
    $this->informe = function (int $id) {
        $solicitud = Solicitude::with(['laboratorioItems.producto.tipoProducto', 'laboratorioItems.resultados', 'laboratorioItems.perfil'])->find($id);
        $bloques = (new ReflectionMethod(SolicitudeController::class, 'bloquesInforme'))->invoke(new SolicitudeController, $solicitud);
        $filas = fn (array $pruebas) => collect($pruebas)->flatMap(fn ($p) => array_map(fn ($f) => match ($f['tipo']) {
            'subtitulo' => '['.$f['nombre'].']', 'descripcion' => 'DESCRIPCIÓN', default => $f['nombre'],
        }, $p['filas']))->all();

        return array_map(fn ($b) => $b['tipo'] === 'perfil'
            ? ['PERFIL '.$b['titulo'] => [...collect($b['areas'])->flatMap(fn ($a) => ['ÁREA '.$a['nombre'], ...$filas($a['pruebas'])])->all(), ...array_map(fn () => 'DESCRIPCIÓN', $b['descripciones'])]]
            : [$b['nombre'] => $filas($b['pruebas'])], $bloques);
    };
    $this->html = fn (int $id) => (new SolicitudeController)->impresion(($this->peticion)([], 'GET'), Solicitude::find($id))->getContent();
    $this->verificacion = fn (int $id) => (new SolicitudeController)->verificacion(Solicitude::find($id)->codigo_verificacion)->getData(true);
    $this->codigo = function (Closure $accion) {
        try {
            $accion();

            return 200;
        } catch (HttpException $e) {
            return $e->getStatusCode().' '.$e->getMessage();
        }
    };
    $this->todas = [$this->glucosa, $this->creatinina, $this->colesterol, $this->trigliceridos, $this->hemograma, $this->copro];
});

it('sin ocultos imprime todo como siempre', function () {
    $id = ($this->crear)($this->todas);

    expect(($this->informe)($id))->toBe([
        ['BIOQUIMICA' => ['GLUCOSA', 'CREATININA', 'DESCRIPCIÓN', '[PERFIL LIPÍDICO]', 'COLESTEROL', 'TRIGLICÉRIDOS']],
        ['HEMATOLOGIA' => ['[HEMOGRAMA]', 'HEMOGLOBINA', 'HEMATOCRITO', 'LEUCOCITOS', 'DESCRIPCIÓN']],
        ['COPROLOGIA' => ['[COPROPARASITOLÓGICO]', 'ASPECTO', 'PARÁSITOS']],
    ])->and(($this->verificacion)($id))->not->toHaveKey('mensaje');
});

it('1. prueba de un solo resultado, oculto: no imprime título ni descripción', function () {
    $id = ($this->crear)([$this->glucosa, $this->creatinina], ['resultados' => ['CREATININA.RESULTADO']]);

    expect(($this->informe)($id))->toBe([['BIOQUIMICA' => ['GLUCOSA']]])
        ->and(($this->html)($id))->not->toContain('CREATININA')->not->toContain('ENTREGA EN EL DÍA')
        ->and(array_column(($this->verificacion)($id)['laboratorios'], 'nombre'))->toBe(['GLUCOSA']);
});

it('2. hemograma con algunos resultados ocultos: solo los visibles', function () {
    $id = ($this->crear)([$this->hemograma], ['resultados' => ['HEMOGRAMA.HEMATOCRITO']]);

    expect(($this->informe)($id))->toBe([['HEMATOLOGIA' => ['[HEMOGRAMA]', 'HEMOGLOBINA', 'LEUCOCITOS', 'DESCRIPCIÓN']]]);
});

it('3. hemograma oculto con el check de prueba; bioquímica y coprología visibles', function () {
    $id = ($this->crear)($this->todas, ['pruebas' => [$this->hemograma]]);

    expect(($this->informe)($id))->toBe([
        ['BIOQUIMICA' => ['GLUCOSA', 'CREATININA', 'DESCRIPCIÓN', '[PERFIL LIPÍDICO]', 'COLESTEROL', 'TRIGLICÉRIDOS']],
        ['COPROLOGIA' => ['[COPROPARASITOLÓGICO]', 'ASPECTO', 'PARÁSITOS']],
    ])->and(($this->html)($id))->not->toContain('HEMATOLOGIA')->not->toContain('SANGRE CON EDTA')->not->toContain('HEMOGLOBINA')
        ->and(collect(($this->verificacion)($id)['bloques'])->pluck('nombre')->all())->toBe(['BIOQUIMICA', 'COPROLOGIA']);
});

it('4. lo inverso: hemograma visible; bioquímica y coprología ocultas', function () {
    $id = ($this->crear)($this->todas, ['pruebas' => [$this->glucosa, $this->creatinina, $this->colesterol, $this->trigliceridos, $this->copro]]);

    expect(($this->informe)($id))->toBe([['HEMATOLOGIA' => ['[HEMOGRAMA]', 'HEMOGLOBINA', 'HEMATOCRITO', 'LEUCOCITOS', 'DESCRIPCIÓN']]])
        ->and(array_column(($this->verificacion)($id)['laboratorios'], 'nombre'))->toBe(['HEMOGRAMA']);
});

it('5. ocultar y volver a mostrar una prueba: sus resultados conservan su check', function () {
    $id = ($this->crear)([$this->hemograma], ['resultados' => ['HEMOGRAMA.HEMATOCRITO']]);
    ($this->editar)($id, [$this->hemograma], ['pruebas' => [$this->hemograma], 'resultados' => ['HEMOGRAMA.HEMATOCRITO']]);
    expect(($this->codigo)(fn () => ($this->html)($id)))->toBe('422 No hay pruebas visibles para imprimir');

    ($this->editar)($id, [$this->hemograma], ['resultados' => ['HEMOGRAMA.HEMATOCRITO']]);
    expect(($this->informe)($id))->toBe([['HEMATOLOGIA' => ['[HEMOGRAMA]', 'HEMOGLOBINA', 'LEUCOCITOS', 'DESCRIPCIÓN']]]);
});

it('6. perfil oculto, y perfil visible con todas sus pruebas ocultas: no se imprimen', function () {
    $visible = ($this->crear)([$this->glucosa, $this->ionograma]);
    expect(($this->informe)($visible))->toBe([['BIOQUIMICA' => ['GLUCOSA']], ['PERFIL IONOGRAMA' => ['ÁREA BIOQUIMICA', 'SODIO', 'CLORO', 'DESCRIPCIÓN', 'DESCRIPCIÓN']]]);

    $perfilOculto = ($this->crear)([$this->glucosa, $this->ionograma], ['perfiles' => [$this->ionograma]]);
    $pruebasOcultas = ($this->crear)([$this->glucosa, $this->ionograma], ['pruebas' => [$this->sodio, $this->cloro]]);
    expect(($this->informe)($perfilOculto))->toBe([['BIOQUIMICA' => ['GLUCOSA']]])
        ->and(($this->informe)($pruebasOcultas))->toBe([['BIOQUIMICA' => ['GLUCOSA']]])
        ->and(($this->html)($perfilOculto))->not->toContain('IONOGRAMA')->not->toContain('SODIO')
        ->and(collect(($this->verificacion)($perfilOculto)['bloques'])->pluck('tipo')->all())->toBe(['area']);

    // Descripciones del pie del perfil: solo de las pruebas impresas.
    $soloCloro = ($this->crear)([$this->ionograma], ['pruebas' => [$this->sodio]]);
    $html = ($this->html)($soloCloro);
    expect(($this->informe)($soloCloro))->toBe([['PERFIL IONOGRAMA' => ['ÁREA BIOQUIMICA', 'CLORO', 'DESCRIPCIÓN']]])
        ->and($html)->toContain('ORINA')->not->toContain('SUERO')->not->toContain('SODIO');
});

it('7. área y grupo que quedan vacíos no imprimen su título ni sus columnas', function () {
    $id = ($this->crear)([$this->colesterol, $this->trigliceridos, $this->copro], ['pruebas' => [$this->colesterol], 'resultados' => ['TRIGLICÉRIDOS.RESULTADO']]);

    expect(($this->informe)($id))->toBe([['COPROLOGIA' => ['[COPROPARASITOLÓGICO]', 'ASPECTO', 'PARÁSITOS']]])
        ->and(($this->html)($id))->not->toContain('PERFIL LIPÍDICO')->not->toContain('BIOQUIMICA')
        ->and(substr_count(($this->html)($id), 'VALORES DE REFERENCIA'))->toBe(1);
});

it('8. todo oculto: 422 en PDF e impresión; la verificación muestra el mensaje', function () {
    $id = ($this->crear)([$this->glucosa, $this->ionograma], ['pruebas' => [$this->glucosa], 'perfiles' => [$this->ionograma]]);
    $solicitud = Solicitude::find($id);

    expect(($this->codigo)(fn () => ($this->html)($id)))->toBe('422 No hay pruebas visibles para imprimir')
        ->and(($this->codigo)(fn () => (new SolicitudeController)->pdf(($this->peticion)([], 'GET'), $solicitud)))->toBe('422 No hay pruebas visibles para imprimir')
        ->and(($this->verificacion)($id))->toMatchArray(['bloques' => [], 'laboratorios' => [],
            'mensaje' => 'Los resultados de esta solicitud todavía no están disponibles.']);

    // También si todos los resultados están ocultos.
    $resultados = ($this->crear)([$this->glucosa], ['resultados' => ['GLUCOSA.RESULTADO']]);
    expect(($this->codigo)(fn () => ($this->html)($resultados)))->toBe('422 No hay pruebas visibles para imprimir');
});

it('un resultado visible pero vacío se imprime como siempre', function () {
    $datos = ($this->payload)([$this->glucosa, $this->creatinina]);
    $datos['resultados'] = array_map(fn ($r) => $r['producto_laboratorio_dato_id'] === $this->dato['CREATININA']['RESULTADO'] ? [...$r, 'valor' => null] : $r, $datos['resultados']);
    $id = (new SolicitudeController)->store(($this->peticion)($datos, 'POST'))->getData(true)['id'];

    expect(($this->informe)($id))->toBe([['BIOQUIMICA' => ['GLUCOSA', 'CREATININA', 'DESCRIPCIÓN']]]);
});

it('ocultar no cambia el total ni el consumo de reactivos', function () {
    config(['laboratorio.compras_habilitado' => true]);
    DB::table('reactivos')->insert(['id' => 1, 'nombre' => 'R HEMOGRAMA', 'unidad' => 'ML']);
    DB::table('servicio_laboratorio_reactivos')->insert(['producto_id' => $this->hemograma->id, 'reactivo_id' => 1, 'cantidad' => 2]);
    $compra = DB::table('lab_compras')->insertGetId(['user_id' => 1, 'fecha_hora' => '2026-12-01 08:00:00', 'es_apertura' => true, 'estado' => 'ACTIVO']);
    DB::table('lab_compra_detalles')->insert(['lab_compra_id' => $compra, 'reactivo_id' => 1, 'presentacion' => 'X', 'cantidad_presentaciones' => 100,
        'contenido_por_presentacion' => 1, 'cantidad' => 100, 'lote' => 'L1']);

    $visible = ($this->crear)([$this->hemograma, $this->glucosa]);
    $oculto = ($this->crear)([$this->hemograma, $this->glucosa], ['pruebas' => [$this->hemograma]]);
    $consumo = fn ($id) => (float) DB::table('lab_consumos')->where('solicitude_id', $id)->where('estado', 'ACTIVO')->sum('cantidad');

    expect((float) Solicitude::find($oculto)->total)->toBe((float) Solicitude::find($visible)->total)
        ->and($consumo($oculto))->toBe($consumo($visible))->toBe(2.0);
});
