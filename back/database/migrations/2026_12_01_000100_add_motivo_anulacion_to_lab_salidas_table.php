<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Motivo de anulación de las salidas manuales de laboratorio (Fase 3).
 * Columna nueva y nullable en una tabla de la Fase 1: ninguna fila cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_salidas', function (Blueprint $table) {
            $table->string('motivo_anulacion', 255)->nullable()->after('anulado_por_id');
        });
    }

    public function down(): void
    {
        Schema::table('lab_salidas', function (Blueprint $table) {
            $table->dropColumn('motivo_anulacion');
        });
    }
};
