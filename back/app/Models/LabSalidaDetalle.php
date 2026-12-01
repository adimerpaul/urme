<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** Línea de una salida de laboratorio: un lote y la cantidad (en la unidad del reactivo). */
class LabSalidaDetalle extends Model implements AuditableContract
{
    use AuditableTrait;

    protected $table = 'lab_salida_detalles';

    protected $fillable = ['lab_salida_id', 'lab_compra_detalle_id', 'reactivo_id', 'cantidad', 'costo_unitario'];

    protected $hidden = ['created_at', 'updated_at'];

    protected $casts = ['cantidad' => 'decimal:4', 'costo_unitario' => 'decimal:6'];

    public function salida()
    {
        return $this->belongsTo(LabSalida::class, 'lab_salida_id');
    }

    public function lote()
    {
        return $this->belongsTo(LabCompraDetalle::class, 'lab_compra_detalle_id');
    }

    public function reactivo()
    {
        return $this->belongsTo(Reactivo::class)->withTrashed();
    }
}
