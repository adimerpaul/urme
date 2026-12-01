<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Consumo de reactivos por los exámenes de las solicitudes, asignado por lote
 * (FEFO). Guarda la cantidad por prueba del momento: cambiar la configuración
 * no reescribe el pasado. Sin lote (lab_compra_detalle_id null) = faltante.
 * No se borra: se revierte (estado REVERTIDO).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_consumos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reactivo_id')->constrained('reactivos');
            $table->foreignId('lab_compra_detalle_id')->nullable()->constrained('lab_compra_detalles');
            $table->foreignId('solicitude_id')->nullable()->constrained('solicitudes');
            $table->foreignId('solicitud_laboratorio_item_id')->nullable()->constrained('solicitud_laboratorio_items');
            $table->foreignId('producto_id')->nullable()->constrained('productos');
            $table->decimal('cantidad_por_prueba', 14, 4);
            $table->decimal('cantidad', 14, 4);
            $table->dateTime('fecha_hora');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 20)->default('ACTIVO');
            $table->dateTime('revertido_en')->nullable();
            $table->foreignId('revertido_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_reversion', 40)->nullable();
            $table->timestamps();

            $table->index(['lab_compra_detalle_id', 'estado']);
            $table->index(['solicitud_laboratorio_item_id', 'estado']);
            $table->index(['reactivo_id', 'fecha_hora']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_consumos');
    }
};
