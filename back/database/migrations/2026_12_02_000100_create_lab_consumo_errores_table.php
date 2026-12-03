<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Errores del consumo automático de reactivos (Fase 4), para mostrarlos como
 * alerta (Fase 5). Tabla nueva y vacía. Un error queda resuelto cuando la
 * solicitud se vuelve a guardar y el consumo se registra sin error.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_consumo_errores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('solicitude_id')->nullable()->constrained('solicitudes')->nullOnDelete();
            $table->string('codigo_solicitud', 60)->nullable();
            $table->string('operacion', 30);
            $table->text('mensaje');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resuelto_en')->nullable();
            $table->timestamps();

            $table->index('resuelto_en');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_consumo_errores');
    }
};
