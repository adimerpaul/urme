<?php

namespace Tests\Support;

use Closure;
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
        DB::table('users')->insert(['id' => 1, 'name' => 'LABORATORISTA', 'username' => 'lab']);

        if ($antesDeMigrar) {
            $antesDeMigrar();
        }
        foreach (self::MIGRACIONES as $migracion) {
            (require database_path("migrations/{$migracion}.php"))->up();
        }
    }
}
