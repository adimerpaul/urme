<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/** Compra de reactivos e insumos de laboratorio (independiente de `compras` de farmacia). */
class LabCompra extends Model implements AuditableContract
{
    use AuditableTrait, SoftDeletes;

    protected $table = 'lab_compras';

    protected $fillable = [
        'user_id', 'proveedor_id', 'fecha_hora', 'nro_factura', 'tipo_pago', 'es_apertura',
        'comentario', 'estado', 'total', 'anulado_en', 'anulado_por_id', 'motivo_anulacion',
    ];

    protected $hidden = ['updated_at', 'deleted_at'];

    protected $casts = [
        'fecha_hora' => 'datetime',
        'anulado_en' => 'datetime',
        'es_apertura' => 'boolean',
        'total' => 'decimal:2',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function anuladoPor()
    {
        return $this->belongsTo(User::class, 'anulado_por_id');
    }

    /** Con los proveedores borrados: la compra conserva a quién se compró. */
    public function proveedor()
    {
        return $this->belongsTo(Proveedor::class)->withTrashed();
    }

    public function detalles()
    {
        return $this->hasMany(LabCompraDetalle::class);
    }
}
