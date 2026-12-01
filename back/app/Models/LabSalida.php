<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Salida manual de laboratorio, por lote: BAJA (vencimiento, daño, pérdida) o
 * USO (salida por uso: insumos, repetición, control de calidad, calibración).
 * Anulada (estado ANULADO) devuelve el saldo a sus lotes.
 */
class LabSalida extends Model implements AuditableContract
{
    use AuditableTrait, SoftDeletes;

    public const TIPOS = ['BAJA', 'USO'];

    public const MOTIVOS = [
        'BAJA' => ['VENCIMIENTO', 'DAÑO', 'PÉRDIDA'],
        'USO' => ['INSUMOS', 'REPETICIÓN', 'CONTROL DE CALIDAD', 'CALIBRACIÓN'],
    ];

    public const ETIQUETAS = ['BAJA' => 'BAJA', 'USO' => 'SALIDA POR USO'];

    protected $table = 'lab_salidas';

    protected $fillable = [
        'tipo', 'motivo', 'observacion', 'user_id', 'fecha_hora', 'estado', 'anulado_en', 'anulado_por_id', 'motivo_anulacion',
    ];

    protected $hidden = ['updated_at', 'deleted_at'];

    protected $casts = ['fecha_hora' => 'datetime', 'anulado_en' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function anuladoPor()
    {
        return $this->belongsTo(User::class, 'anulado_por_id');
    }

    public function detalles()
    {
        return $this->hasMany(LabSalidaDetalle::class);
    }
}
