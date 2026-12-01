<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cada fila es un lote de reactivo o insumo. La cantidad está en la unidad del
 * reactivo: cantidad = cantidad_presentaciones × contenido_por_presentacion;
 * costo_unitario = precio (por presentación) ÷ contenido_por_presentacion.
 * El saldo lo calcula solo App\Services\StockLaboratorio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_compra_detalles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_compra_id')->constrained('lab_compras');
            $table->foreignId('reactivo_id')->constrained('reactivos');
            $table->string('presentacion', 100);
            $table->decimal('cantidad_presentaciones', 12, 4);
            $table->decimal('contenido_por_presentacion', 14, 4);
            $table->decimal('cantidad', 14, 4);
            $table->decimal('precio', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('costo_unitario', 14, 6)->default(0);
            $table->string('lote', 100)->nullable();
            $table->date('fecha_vencimiento')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['reactivo_id', 'fecha_vencimiento']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_compra_detalles');
    }
};
