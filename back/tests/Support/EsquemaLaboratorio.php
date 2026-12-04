<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Esquema mínimo en SQLite en memoria para las pruebas de compras e inventario
 * de laboratorio: las tablas previas que necesitan (con las columnas que se
 * usan) y luego las migraciones reales de laboratorio (MIGRACIONES). No ejecuta el
 * resto de las migraciones ni toca datos reales.
 */
class EsquemaLaboratorio
{
    public const MIGRACIONES = [
        '2026_11_30_000100_create_lab_compras_table', '2026_11_30_000200_create_lab_compra_detalles_table',
        '2026_11_30_000300_create_lab_consumos_table', '2026_11_30_000400_create_lab_salidas_tables',
        '2026_11_30_000500_add_tipo_to_reactivos_table', '2026_12_01_000100_add_motivo_anulacion_to_lab_salidas_table',
        '2026_12_02_000100_create_lab_consumo_errores_table',
        // Visibilidad de pruebas y perfiles en el informe.
        '2026_12_04_000100_add_visible_to_solicitud_laboratorio_items_table', '2026_12_04_000200_add_visible_to_solicitud_laboratorio_perfiles_table',
    ];

    /** @param  Closure|null  $antesDeMigrar  se ejecuta con las tablas previas creadas, antes de las migraciones nuevas */
    public static function crear(?Closure $antesDeMigrar = null): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        app('db')->purge('sqlite');

        Schema::create('users', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('username')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('proveedores', function ($t) {
            $t->id();
            $t->string('nombre');
            $t->string('nit')->nullable();
            $t->string('razon_social')->nullable();
            $t->string('contacto')->nullable();
            $t->string('telefono')->nullable();
            $t->string('email')->nullable();
            $t->string('direccion')->nullable();
            $t->string('estado')->default('ACTIVO');
            $t->text('observacion')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // Catálogo y solicitudes con las columnas que usa SolicitudeController (como en PerfilSolicitudTest).
        $tabla = function (string $nombre, Closure $columnas, bool $soft = true) {
            Schema::create($nombre, function (Blueprint $table) use ($columnas, $soft) {
                $table->id();
                $columnas($table);
                $table->timestamps();
                $soft && $table->softDeletes();
            });
        };
        $textos = fn (array $campos) => fn (Blueprint $t) => array_map(fn ($campo) => $t->string($campo)->nullable(), $campos);
        $tabla('tipo_producto_padres', fn ($t) => [$t->string('nombre'), $t->string('color')->nullable(), $t->string('icono')->nullable(),
            $t->boolean('es_laboratorio')->default(false), $t->integer('orden')->default(0)]);
        $tabla('tipo_productos', fn ($t) => [$t->unsignedBigInteger('tipo_producto_padre_id')->nullable(), $t->string('nombre'),
            $t->string('color')->nullable(), $t->boolean('es_laboratorio')->default(false), $t->integer('orden')->default(0)]);
        $tabla('productos', fn ($t) => [$t->string('codigo')->nullable(), $t->string('nombre'), $t->string('nombre_comercial')->nullable(),
            $t->text('descripcion')->nullable(), $t->string('marca')->nullable(), $t->unsignedBigInteger('fabricante_id')->nullable(),
            $t->unsignedBigInteger('unidad_id')->nullable(), $t->unsignedBigInteger('tipo_producto_id')->nullable(),
            $t->string('grupo_reporte')->nullable(), $t->integer('orden_reporte')->nullable(), $t->decimal('precio', 10, 2)->default(0),
            $t->decimal('precio_seguro', 12, 2)->nullable(), $t->boolean('es_perfil')->default(false)]);
        $tabla('producto_perfil_items', fn ($t) => [$t->unsignedBigInteger('perfil_id'), $t->unsignedBigInteger('producto_id'),
            $t->integer('orden')->default(0)], false);
        $tabla('producto_laboratorio_datos', fn ($t) => [$t->unsignedBigInteger('producto_id'), $t->string('nombre'),
            $t->string('nombre_variable'), $t->string('unidad')->nullable(), $t->string('metodo')->nullable(), $t->string('muestra')->nullable(),
            $t->text('rango_referencia')->nullable(), $t->string('valor_defecto')->nullable(), $t->integer('orden')->default(0),
            $t->boolean('visible')->default(true)]);
        $tabla('producto_laboratorio_formulas', $textos(['producto_id', 'producto_laboratorio_dato_id', 'nombre', 'nombre_variable', 'formula', 'unidad', 'orden', 'visible']));
        $tabla('producto_laboratorio_dato_opciones', $textos(['producto_laboratorio_dato_id', 'valor', 'orden']));
        $tabla('producto_laboratorio_validaciones', $textos(['producto_id', 'expresion', 'operador', 'valor', 'valor_hasta', 'mensaje', 'activo', 'orden']));
        $tabla('pacientes', $textos(['seguro_id', 'nombre_completo', 'sexo', 'fecha_nacimiento', 'ci', 'estado', 'direccion', 'telefono']));
        $tabla('internaciones', $textos(['paciente_id', 'fecha_ingreso', 'fecha_alta']));
        $tabla('solicitudes', fn ($t) => [$t->unsignedBigInteger('paciente_id')->nullable(), $t->unsignedBigInteger('doctor_id')->nullable(),
            $t->unsignedBigInteger('user_id')->nullable(), $t->string('codigo_solicitud')->nullable(), $t->string('codigo_verificacion')->nullable(),
            $t->string('codigo_laboratorio')->nullable(), $t->date('fecha_solicitud')->nullable(), $t->string('hora_solicitud')->nullable(),
            $t->string('diagnostico_clinico')->nullable(), $t->text('observaciones')->nullable(), $t->string('estado')->default('CREADO'),
            $t->decimal('total', 12, 2)->default(0)]);
        $tabla('solicitud_laboratorio_perfiles', fn ($t) => [$t->unsignedBigInteger('solicitude_id'),
            $t->unsignedBigInteger('perfil_producto_id')->nullable(), $t->string('nombre'), $t->decimal('precio', 10, 2)->default(0),
            $t->integer('orden')->default(0)]);
        $tabla('solicitud_laboratorio_items', fn ($t) => [$t->foreignId('solicitude_id')->constrained('solicitudes'),
            $t->unsignedBigInteger('producto_id')->nullable(), $t->unsignedBigInteger('solicitud_laboratorio_perfil_id')->nullable(),
            $t->string('producto_nombre')->nullable(), $t->decimal('precio', 10, 2)->default(0), $t->integer('orden')->default(0)]);
        $tabla('solicitud_laboratorio_resultados', fn ($t) => [$t->unsignedBigInteger('solicitud_laboratorio_item_id'),
            $t->unsignedBigInteger('producto_laboratorio_dato_id')->nullable(), $t->string('nombre'), $t->string('nombre_variable'),
            $t->string('unidad')->nullable(), $t->string('metodo')->nullable(), $t->string('muestra')->nullable(),
            $t->text('rango_referencia')->nullable(), $t->text('formula')->nullable(), $t->text('valor')->nullable(),
            $t->integer('orden')->default(0), $t->boolean('visible')->default(true)]);
        // `reactivos` como la crea 2026_09_02_000800 (sin `tipo`).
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
        $tabla('servicio_laboratorio_reactivos', fn ($t) => [$t->unsignedBigInteger('producto_id'), $t->unsignedBigInteger('reactivo_id'),
            $t->decimal('cantidad', 12, 4)]);
        DB::table('users')->insert(['id' => 1, 'name' => 'LABORATORISTA', 'username' => 'lab']);

        if ($antesDeMigrar) {
            $antesDeMigrar();
        }
        foreach (self::MIGRACIONES as $migracion) {
            (require database_path("migrations/{$migracion}.php"))->up();
        }
    }
}
