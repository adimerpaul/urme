<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lote de laboratorio. `cantidad` está en la unidad del reactivo
 * (presentaciones × contenido). El saldo lo da App\Services\StockLaboratorio.
 */
class LabCompraDetalle extends Model implements AuditableContract
{
    use AuditableTrait, SoftDeletes;

    protected $table = 'lab_compra_detalles';

    protected $fillable = [
        'lab_compra_id', 'reactivo_id', 'presentacion', 'cantidad_presentaciones', 'contenido_por_presentacion',
        'cantidad', 'precio', 'total', 'costo_unitario', 'lote', 'fecha_vencimiento',
    ];

    protected $hidden = ['created_at', 'updated_at', 'deleted_at'];

    protected $casts = [
        'cantidad_presentaciones' => 'decimal:4',
        'contenido_por_presentacion' => 'decimal:4',
        'cantidad' => 'decimal:4',
        'precio' => 'decimal:2',
        'total' => 'decimal:2',
        'costo_unitario' => 'decimal:6',
        'fecha_vencimiento' => 'date:Y-m-d',
    ];

    public function compra()
    {
        return $this->belongsTo(LabCompra::class, 'lab_compra_id');
    }

    public function reactivo()
    {
        return $this->belongsTo(Reactivo::class)->withTrashed();
    }

    /** Bajas y salidas por uso de este lote (activas y anuladas). */
    public function salidaDetalles()
    {
        return $this->hasMany(LabSalidaDetalle::class);
    }
}
