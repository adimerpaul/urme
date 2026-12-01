<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reactivos e insumos en la misma tabla. Columna nueva: las filas existentes
 * toman el valor por defecto REACTIVO; ninguna otra columna cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reactivos', function (Blueprint $table) {
            $table->string('tipo', 20)->default('REACTIVO')->after('unidad');
            $table->index('tipo');
        });
    }

    public function down(): void
    {
        Schema::table('reactivos', function (Blueprint $table) {
            $table->dropIndex(['tipo']);
            $table->dropColumn('tipo');
        });
    }
};
