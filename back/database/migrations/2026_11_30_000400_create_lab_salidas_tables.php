<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Salidas manuales de laboratorio, por lote: bajas (VENCIMIENTO, DAÑO, OTRO) y
 * salidas por uso (INSUMOS, REPETICIÓN, CONTROL DE CALIDAD, CALIBRACIÓN, OTRO).
 * Anulables: una salida ANULADO devuelve el saldo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_salidas', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 20);
            $table->string('motivo', 40);
            $table->text('observacion')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('fecha_hora');
            $table->string('estado', 20)->default('ACTIVO');
            $table->dateTime('anulado_en')->nullable();
            $table->foreignId('anulado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tipo', 'fecha_hora']);
        });

        Schema::create('lab_salida_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_salida_id')->constrained('lab_salidas');
            $table->foreignId('lab_compra_detalle_id')->constrained('lab_compra_detalles');
            $table->foreignId('reactivo_id')->constrained('reactivos');
            $table->decimal('cantidad', 14, 4);
            $table->decimal('costo_unitario', 14, 6)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_salida_detalles');
        Schema::dropIfExists('lab_salidas');
    }
};
