<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SolicitudPago extends Model
{
    protected $table = 'solicitudes_pago';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['pago_id' => 'integer', 'abierta_pago_id' => 'integer', 'version_pago' => 'integer',
            'solicitado_por_id' => 'integer', 'autorizado_por_id' => 'integer',
            'solicitado_at' => 'datetime', 'autorizado_at' => 'datetime', 'desactualizado_at' => 'datetime'];
    }

    public function pago(): BelongsTo
    {
        return $this->belongsTo(Pago::class);
    }
}
