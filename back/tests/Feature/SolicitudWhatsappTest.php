<?php

use App\Http\Controllers\SolicitudeController;
use App\Models\Solicitude;
use App\Models\User;
use App\Support\NombreMedico;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Models\Audit;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * «Enviar por WhatsApp» a paciente y a médico: cada envío queda en la auditoría
 * de la solicitud como «envío iniciado» y la ficha del médico no cambia.
 * Esquema mínimo en SQLite: no ejecuta las migraciones ni toca datos reales.
 */
beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
        'audit.console' => true, 'app.frontend_url' => 'https://urme.ejemplo/', 'laboratorio.celular' => '63944238']);
    app('db')->purge('sqlite');

    Schema::create('users', function ($t) {
        $t->id();
        $t->string('name');
        $t->string('username')->nullable();
        $t->string('password')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('pacientes', function ($t) {
        $t->id();
        $t->string('nombre_completo');
        $t->string('telefono')->nullable();
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('doctores', function ($t) {
        $t->id();
        $t->string('nombre');
        $t->string('telefono')->nullable();
        $t->string('estado')->default('ACTIVO');
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('solicitudes', function ($t) {
        $t->id();
        $t->unsignedBigInteger('paciente_id');
        $t->unsignedBigInteger('doctor_id')->nullable();
        $t->unsignedBigInteger('user_id')->nullable();
        $t->string('codigo_solicitud')->nullable();
        $t->string('codigo_verificacion')->nullable();
        $t->string('codigo_laboratorio')->nullable();
        $t->date('fecha_solicitud')->nullable();
        $t->string('estado')->default('CREADO');
        $t->timestamps();
        $t->softDeletes();
    });
    Schema::create('audits', function ($t) {
        $t->id();
        $t->string('user_type')->nullable();
        $t->unsignedBigInteger('user_id')->nullable();
        $t->string('event');
        $t->morphs('auditable');
        $t->text('old_values')->nullable();
        $t->text('new_values')->nullable();
        $t->text('url')->nullable();
        $t->ipAddress('ip_address')->nullable();
        $t->string('user_agent', 1023)->nullable();
        $t->string('tags')->nullable();
        $t->timestamps();
    });
    foreach (['solicitud_laboratorio_items', 'solicitud_laboratorio_resultados', 'solicitud_laboratorio_perfiles'] as $tabla) {
        Schema::create($tabla, fn ($t) => $t->id());
    }

    DB::table('users')->insert(['id' => 7, 'name' => 'LABORATORISTA']);
    DB::table('pacientes')->insert(['id' => 1, 'nombre_completo' => 'PACIENTE PRUEBA', 'telefono' => '7123-4567']);
    DB::table('doctores')->insert([['id' => 1, 'nombre' => 'MÉDICO CON CELULAR', 'telefono' => '+591 71234567'], ['id' => 2, 'nombre' => 'MÉDICO SIN CELULAR', 'telefono' => null]]);
    foreach ([[1, 1], [2, 2], [3, null]] as [$id, $doctor]) {
        DB::table('solicitudes')->insert(['id' => $id, 'paciente_id' => 1, 'doctor_id' => $doctor, 'codigo_solicitud' => "S-$id",
            'codigo_verificacion' => str_repeat((string) $id, 32), 'fecha_solicitud' => '2026-11-18']);
    }

    $usuario = Mockery::mock(User::class)->makePartial();
    $usuario->id = 7;
    $usuario->shouldReceive('hasPermissionTo')->andReturnUsing(fn ($p) => $p === 'Ver Solicitudes Laboratorio');
    auth('sanctum')->setUser($usuario);
    $this->enviar = function (int $solicitud, array $datos) use ($usuario) {
        $request = Request::create('/', 'POST', $datos);
        $request->setUserResolver(fn () => $usuario);

        return (new SolicitudeController)->whatsapp($request, Solicitude::find($solicitud));
    };
    $this->codigo = function (Closure $accion) {
        try {
            $accion();

            return 200;
        } catch (HttpException $e) {
            return $e->getStatusCode();
        } catch (ValidationException $e) {
            return 422;
        }
    };
});

it('registra el envío al médico y devuelve el enlace de verificación y el celular del laboratorio', function () {
    $doctorAntes = DB::table('doctores')->orderBy('id')->get()->toArray();

    $datos = ($this->enviar)(1, ['destinatario' => 'MEDICO', 'telefono' => '59171234567'])->getData(true);
    expect($datos)->toBe(['enlace' => 'https://urme.ejemplo/verificacion/'.str_repeat('1', 32), 'laboratorio_celular' => '63944238',
        'nombre_saludo' => 'MÉDICO CON CELULAR']);

    ($this->enviar)(2, ['destinatario' => 'MEDICO', 'telefono' => '59176543210', 'numero_manual' => true]);
    ($this->enviar)(1, ['destinatario' => 'PACIENTE', 'telefono' => '59171234567']);

    $audits = Audit::orderBy('id')->get();
    expect($audits)->toHaveCount(3)
        ->and($audits->pluck('event')->unique()->all())->toBe(['whatsapp'])
        ->and((int) $audits[0]->user_id)->toBe(7)
        ->and($audits[0]->new_values)->toBe(['destinatario' => 'MÉDICO', 'nombre_destinatario' => 'MÉDICO CON CELULAR',
            'telefono' => '59171234567', 'numero_manual' => false, 'estado' => 'ENVÍO INICIADO'])
        ->and($audits[1]->new_values['numero_manual'])->toBeTrue()
        ->and($audits[1]->new_values['nombre_destinatario'])->toBe('MÉDICO SIN CELULAR')
        ->and($audits[2]->new_values['destinatario'])->toBe('PACIENTE')
        ->and($audits[2]->new_values['nombre_destinatario'])->toBe('PACIENTE PRUEBA');

    // El número ingresado a mano solo queda en la auditoría: la ficha del médico no cambia.
    expect(DB::table('doctores')->orderBy('id')->get()->toArray())->toEqual($doctorAntes);

    // Se ve en la auditoría de la solicitud.
    $request = Request::create('/', 'GET');
    $request->setUserResolver(fn () => auth('sanctum')->user());
    $auditoria = (new SolicitudeController)->auditoria($request, Solicitude::find(2))->getData(true);
    expect($auditoria[0]['entidad'])->toBe('Envío por WhatsApp a médico')
        ->and($auditoria[0]['evento'])->toBe('whatsapp');
});

it('rechaza el envío al médico sin médico asignado o con un número que no es 591 + 8 dígitos', function () {
    expect(($this->codigo)(fn () => ($this->enviar)(3, ['destinatario' => 'MEDICO', 'telefono' => '59171234567'])))->toBe(422)
        ->and(($this->codigo)(fn () => ($this->enviar)(1, ['destinatario' => 'MEDICO', 'telefono' => '5491123456789'])))->toBe(422)
        ->and(($this->codigo)(fn () => ($this->enviar)(1, ['destinatario' => 'MEDICO', 'telefono' => '7123'])))->toBe(422)
        ->and(Audit::count())->toBe(0);
});

it('trata al médico «NO ASIGNADO» igual que una solicitud sin médico', function () {
    DB::table('doctores')->insert(['id' => 3, 'nombre' => ' no asignado ', 'telefono' => '71234567']);
    DB::table('solicitudes')->insert(['id' => 4, 'paciente_id' => 1, 'doctor_id' => 3, 'codigo_solicitud' => 'S-4',
        'codigo_verificacion' => str_repeat('4', 32), 'fecha_solicitud' => '2026-11-18']);

    $mensaje = fn (int $id) => rescue(fn () => ($this->enviar)($id, ['destinatario' => 'MEDICO', 'telefono' => '59171234567']), fn ($e) => $e->getMessage(), false);
    expect($mensaje(4))->toBe($mensaje(3))
        ->and($mensaje(4))->toContain('no tiene médico asignado')
        ->and(Audit::count())->toBe(0);
});

it('quita el título del nombre en el saludo sin cambiar la ficha del médico', function () {
    $casos = [
        'DRA. MARÍA JOSÉ PEÑA' => 'MARÍA JOSÉ PEÑA',
        'Dr. Juan Pérez' => 'Juan Pérez',
        'dr.juan pérez' => 'juan pérez',
        'DRA MARÍA JOSÉ PEÑA' => 'MARÍA JOSÉ PEÑA',
        'DR JUAN PÉREZ' => 'JUAN PÉREZ',
        'Doctor Juan Pérez' => 'Juan Pérez',
        'DOCTORA. MARÍA PEÑA' => 'MARÍA PEÑA',
        ' DR .  JUAN PÉREZ' => 'JUAN PÉREZ',
        'MARÍA JOSÉ PEÑA' => 'MARÍA JOSÉ PEÑA',
        'DRAGO MAMANI' => 'DRAGO MAMANI',
        'DORA DRAPER' => 'DORA DRAPER',
        'DR.' => 'DR.',
    ];
    foreach ($casos as $nombre => $esperado) {
        expect(NombreMedico::paraSaludo($nombre))->toBe($esperado, "Nombre: «{$nombre}»");
    }

    // De punta a punta: el endpoint devuelve el nombre sin título y la ficha queda igual.
    DB::table('doctores')->where('id', 1)->update(['nombre' => 'DRA. MARÍA JOSÉ PEÑA']);
    $antes = DB::table('doctores')->orderBy('id')->get()->toArray();
    $datos = ($this->enviar)(1, ['destinatario' => 'MEDICO', 'telefono' => '59171234567'])->getData(true);
    expect($datos['nombre_saludo'])->toBe('MARÍA JOSÉ PEÑA')
        ->and(DB::table('doctores')->orderBy('id')->get()->toArray())->toEqual($antes)
        ->and(Audit::first()->new_values['nombre_destinatario'])->toBe('DRA. MARÍA JOSÉ PEÑA');

    // Al paciente no se le arma saludo de médico.
    expect(($this->enviar)(1, ['destinatario' => 'PACIENTE', 'telefono' => '59171234567'])->getData(true)['nombre_saludo'])->toBeNull();
});

it('omite el celular del laboratorio si no está configurado', function () {
    config(['laboratorio.celular' => '']);
    expect(($this->enviar)(1, ['destinatario' => 'MEDICO', 'telefono' => '59171234567'])->getData(true)['laboratorio_celular'])->toBeNull();
});
