<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M10.4: evidencia privada del desembolso (no la factura del gasto). Inmutable y sin borrado. */
class ComprobantePago extends Model
{
    protected $table = 'comprobantes_pago';

    public $timestamps = false;

    protected $fillable = [];

    public const TIPOS = ['transferencia' => 'Constancia de transferencia', 'cheque' => 'Copia del cheque entregado',
        'recibo' => 'Recibo firmado por el beneficiario', 'otro' => 'Otra evidencia del desembolso'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'tamano' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El comprobante de pago no se modifica.'));
        static::deleting(fn () => throw new LogicException('El comprobante de pago no se elimina.'));
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }
}
