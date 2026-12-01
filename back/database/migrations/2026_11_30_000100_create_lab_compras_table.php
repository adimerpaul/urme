<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Compras de laboratorio (docs/ANALISIS_COMPRAS_LABORATORIO.md §8, Fase 1).
 * Tabla nueva: no modifica `compras` de farmacia. Comparte solo `proveedores`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_compras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('proveedor_id')->nullable()->constrained('proveedores')->nullOnDelete();
            $table->dateTime('fecha_hora');
            $table->string('nro_factura', 50)->nullable();
            // Informativo, como en farmacia: la compra no genera egreso de caja.
            $table->string('tipo_pago', 20)->default('EFECTIVO');
            // Compra de apertura: el inventario inicial de los reactivos.
            $table->boolean('es_apertura')->default(false);
            $table->text('comentario')->nullable();
            $table->string('estado', 20)->default('ACTIVO');
            $table->decimal('total', 12, 2)->default(0);
            $table->dateTime('anulado_en')->nullable();
            $table->foreignId('anulado_por_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_anulacion', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('fecha_hora');
            $table->index('estado');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_compras');
    }
};
