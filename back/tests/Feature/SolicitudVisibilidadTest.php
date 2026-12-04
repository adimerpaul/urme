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
use Tests\Support\EsquemaLaboratorio;

/*
 * Checks «Visible» de prueba y de perfil en las solicitudes de laboratorio
 * (Fase 1: guardado y edición). SolicitudeController real sobre SQLite en memoria.
 */
beforeEach(function () {
    EsquemaLaboratorio::crear();
    // EsquemaLaboratorio corre las migraciones reales 2026_12_04_000100 y 000200 (columna visible).
    config(['laboratorio.perfiles_habilitado' => true, 'laboratorio.compras_habilitado' => false]);

    $padre = TipoProductoPadre::create(['nombre' => 'LABORATORIO', 'es_laboratorio' => true]);
    $area = TipoProducto::create(['nombre' => 'QUÍMICA', 'tipo_producto_padre_id' => $padre->id]);
    $this->dato = [];
    $examen = function (string $nombre, int $datos = 1) use ($area) {
        $producto = Producto::create(['nombre' => $nombre, 'precio' => 30, 'tipo_producto_id' => $area->id]);
        for ($i = 1; $i <= $datos; $i++) {
            $this->dato[$nombre][] = ProductoLaboratorioDato::create(['producto_id' => $producto->id, 'nombre' => "$nombre $i",
                'nombre_variable' => mb_strtolower($nombre).$i, 'orden' => $i])->id;
        }

        return $producto;
    };
    $this->glucosa = $examen('GLUCOSA');
    $this->hemograma = $examen('HEMOGRAMA', 3);
    $this->sodio = $examen('SODIO');
    $this->cloro = $examen('CLORO');
    $this->ionograma = Producto::create(['nombre' => 'IONOGRAMA', 'precio' => 80, 'tipo_producto_id' => $area->id, 'es_perfil' => true]);
    foreach ([$this->sodio, $this->cloro] as $i => $e) {
        ProductoPerfilItem::create(['perfil_id' => $this->ionograma->id, 'producto_id' => $e->id, 'orden' => $i]);
    }
    $this->paciente = Paciente::create(['nombre_completo' => 'PACIENTE PRUEBA']);

    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->shouldReceive('hasPermissionTo')->andReturnTrue();
    $usuario->id = 1;
    $this->peticion = function (array $datos, string $metodo) use ($usuario) {
        $request = Request::create('/', $metodo, $datos);
        $request->setUserResolver(fn () => $usuario);

        return $request;
    };
    // $extra: pruebas_ocultas / perfiles_ocultos (si no se pasan, el payload no los trae).
    $this->payload = function (array $productos, array $extra = [], array $resultadosOcultos = []) {
        $resultados = [];
        foreach ($productos as $p) {
            foreach ($this->dato[$p->nombre] ?? [] as $datoId) {
                $resultados[] = ['producto_laboratorio_dato_id' => $datoId, 'valor' => '1', 'visible' => ! in_array($datoId, $resultadosOcultos, true)];
            }
        }
        foreach ($productos as $p) {
            if ($p->es_perfil) {
                foreach ([$this->sodio, $this->cloro] as $e) {
                    $resultados[] = ['producto_laboratorio_dato_id' => $this->dato[$e->nombre][0], 'valor' => '1', 'visible' => true];
                }
            }
        }

        return ['codigo_laboratorio' => 'V1', 'paciente_id' => $this->paciente->id, 'fecha_solicitud' => '2026-12-04', 'hora_solicitud' => '09:00',
            'producto_ids' => array_map(fn ($p) => $p->id, $productos), 'resultados' => $resultados, ...$extra];
    };
    $this->crear = fn (array $productos, array $extra = [], array $resultadosOcultos = []) => (new SolicitudeController)
        ->store(($this->peticion)(($this->payload)($productos, $extra, $resultadosOcultos), 'POST'))->getData(true);
    $this->editar = fn (int $id, array $productos, array $extra = [], array $resultadosOcultos = []) => (new SolicitudeController)
        ->update(($this->peticion)(($this->payload)($productos, $extra, $resultadosOcultos), 'PUT'), Solicitude::findOrFail($id))->getData(true);
    $this->pruebas = fn (int $id) => DB::table('solicitud_laboratorio_items')->where('solicitude_id', $id)->whereNull('deleted_at')
        ->orderBy('orden')->pluck('visible', 'producto_nombre')->map(fn ($v) => (bool) $v)->all();
    $this->perfiles = fn (int $id) => DB::table('solicitud_laboratorio_perfiles')->where('solicitude_id', $id)->whereNull('deleted_at')
        ->pluck('visible', 'nombre')->map(fn ($v) => (bool) $v)->all();
    $this->resultados = fn (int $id) => DB::table('solicitud_laboratorio_resultados as r')
        ->join('solicitud_laboratorio_items as i', 'i.id', '=', 'r.solicitud_laboratorio_item_id')
        ->where('i.solicitude_id', $id)->whereNull('r.deleted_at')->orderBy('r.id')->pluck('r.visible', 'r.nombre')->map(fn ($v) => (bool) $v)->all();
});

it('por defecto pruebas y perfiles quedan visibles', function () {
    $datos = ($this->crear)([$this->glucosa, $this->ionograma]);

    expect(($this->pruebas)($datos['id']))->toBe(['GLUCOSA' => true, 'SODIO' => true, 'CLORO' => true])
        ->and(($this->perfiles)($datos['id']))->toBe(['IONOGRAMA' => true])
        ->and(collect($datos['laboratorio_items'])->pluck('visible')->unique()->all())->toBe([true]);
});

it('guarda pruebas y perfiles ocultos sin tocar los checks de sus resultados', function () {
    $datos = ($this->crear)([$this->glucosa, $this->hemograma, $this->ionograma],
        ['pruebas_ocultas' => [$this->hemograma->id, $this->sodio->id], 'perfiles_ocultos' => [$this->ionograma->id]],
        [$this->dato['HEMOGRAMA'][1]]);

    expect(($this->pruebas)($datos['id']))->toBe(['GLUCOSA' => true, 'HEMOGRAMA' => false, 'SODIO' => false, 'CLORO' => true])
        ->and(($this->perfiles)($datos['id']))->toBe(['IONOGRAMA' => false])
        // Los resultados conservan su propio check: solo HEMOGRAMA 2 estaba oculto.
        ->and(($this->resultados)($datos['id']))->toBe(['GLUCOSA 1' => true, 'HEMOGRAMA 1' => true, 'HEMOGRAMA 2' => false, 'HEMOGRAMA 3' => true,
            'SODIO 1' => true, 'CLORO 1' => true]);

    // El show devuelve los checks para la pantalla.
    $show = (new SolicitudeController)->show(($this->peticion)([], 'GET'), Solicitude::find($datos['id']))->getData(true);
    expect(collect($show['laboratorio_items'])->pluck('visible', 'producto_nombre')->all())->toBe(['GLUCOSA' => true, 'HEMOGRAMA' => false, 'SODIO' => false, 'CLORO' => true])
        ->and($show['laboratorio_perfiles'][0]['visible'])->toBeFalse();
});

it('ocultar y volver a mostrar no cambia los niveles de abajo', function () {
    $datos = ($this->crear)([$this->hemograma, $this->ionograma], ['pruebas_ocultas' => [$this->sodio->id]], [$this->dato['HEMOGRAMA'][0]]);
    $id = $datos['id'];

    // Se oculta HEMOGRAMA y el perfil; luego se vuelven a mostrar.
    ($this->editar)($id, [$this->hemograma, $this->ionograma], ['pruebas_ocultas' => [$this->hemograma->id, $this->sodio->id], 'perfiles_ocultos' => [$this->ionograma->id]], [$this->dato['HEMOGRAMA'][0]]);
    ($this->editar)($id, [$this->hemograma, $this->ionograma], ['pruebas_ocultas' => [$this->sodio->id], 'perfiles_ocultos' => []], [$this->dato['HEMOGRAMA'][0]]);

    expect(($this->pruebas)($id))->toBe(['HEMOGRAMA' => true, 'SODIO' => false, 'CLORO' => true])
        ->and(($this->perfiles)($id))->toBe(['IONOGRAMA' => true])
        ->and(($this->resultados)($id)['HEMOGRAMA 1'])->toBeFalse();
});

it('si el payload no trae los campos (pantalla anterior), los checks guardados no se tocan', function () {
    $datos = ($this->crear)([$this->glucosa, $this->ionograma], ['pruebas_ocultas' => [$this->glucosa->id], 'perfiles_ocultos' => [$this->ionograma->id]]);
    ($this->editar)($datos['id'], [$this->glucosa, $this->ionograma, $this->hemograma]);

    expect(($this->pruebas)($datos['id']))->toBe(['GLUCOSA' => false, 'SODIO' => true, 'CLORO' => true, 'HEMOGRAMA' => true])
        ->and(($this->perfiles)($datos['id']))->toBe(['IONOGRAMA' => false]);
});

it('una prueba conserva su check al pasar de suelta a un perfil; ids ajenos se ignoran', function () {
    $datos = ($this->crear)([$this->sodio], ['pruebas_ocultas' => [$this->sodio->id, 99999]]);
    ($this->editar)($datos['id'], [$this->ionograma], ['pruebas_ocultas' => [$this->sodio->id], 'perfiles_ocultos' => [88888]]);

    expect(($this->pruebas)($datos['id']))->toBe(['SODIO' => false, 'CLORO' => true])
        ->and(($this->perfiles)($datos['id']))->toBe(['IONOGRAMA' => true])
        ->and(DB::table('solicitud_laboratorio_items')->where('solicitude_id', $datos['id'])->whereNull('deleted_at')->count())->toBe(2);
});

it('los checks no son columnas de la solicitud ni cambian su total', function () {
    $visible = ($this->crear)([$this->glucosa, $this->ionograma]);
    $oculto = ($this->crear)([$this->glucosa, $this->ionograma], ['pruebas_ocultas' => [$this->glucosa->id], 'perfiles_ocultos' => [$this->ionograma->id]]);

    expect((float) $oculto['total'])->toBe((float) $visible['total'])->toBe(110.0)
        ->and($oculto)->not->toHaveKeys(['pruebas_ocultas', 'perfiles_ocultos']);
});

it('el listado trae el check de pruebas y perfiles para la marca «Parcial»', function () {
    ($this->crear)([$this->glucosa, $this->ionograma], ['pruebas_ocultas' => [$this->cloro->id]]);
    $fila = (new SolicitudeController)->index(($this->peticion)([], 'GET'))->getData(true)['data'][0];

    expect(collect($fila['laboratorio_items'])->pluck('visible', 'producto_nombre')->all())->toBe(['GLUCOSA' => true, 'SODIO' => true, 'CLORO' => false])
        ->and($fila['laboratorio_perfiles'][0]['visible'])->toBeTrue();
});
