<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Visibilidad de la prueba en el informe (check «Visible» de la prueba): una
 * prueba oculta no se imprime aunque sus resultados estén visibles. Columna
 * nueva con valor por defecto true: las pruebas existentes quedan visibles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('solicitud_laboratorio_items', function (Blueprint $table) {
            $table->boolean('visible')->default(true)->after('orden');
        });
    }

    public function down(): void
    {
        Schema::table('solicitud_laboratorio_items', function (Blueprint $table) {
            $table->dropColumn('visible');
        });
    }
};
