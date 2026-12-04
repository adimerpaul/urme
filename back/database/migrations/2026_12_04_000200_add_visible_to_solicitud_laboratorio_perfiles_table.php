<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Visibilidad del perfil en el informe (check «Visible» del perfil): un perfil
 * oculto no se imprime, ni sus pruebas. Columna nueva con valor por defecto
 * true: los perfiles existentes quedan visibles.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('solicitud_laboratorio_perfiles', function (Blueprint $table) {
            $table->boolean('visible')->default(true)->after('orden');
        });
    }

    public function down(): void
    {
        Schema::table('solicitud_laboratorio_perfiles', function (Blueprint $table) {
            $table->dropColumn('visible');
        });
    }
};
