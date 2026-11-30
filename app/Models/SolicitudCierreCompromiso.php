<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * D-14: solicitud de liberación o cancelación de un compromiso; la autoriza un aprobador independiente.
 * Estados: solicitada → autorizada | retirada. Contenido inmutable; sin borrado (restricciones en la base).
 */
class SolicitudCierreCompromiso extends Model
{
    public const SOLICITADA = 'solicitada';

    public const AUTORIZADA = 'autorizada';

    public const RETIRADA = 'retirada';

    protected $table = 'solicitudes_cierre_compromiso';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['compromiso_presupuestario_id' => 'integer', 'abierta_compromiso_presupuestario_id' => 'integer', 'solicitado_por_id' => 'integer',
            'autorizado_por_id' => 'integer', 'retirado_por_id' => 'integer',
            'solicitado_at' => 'datetime', 'autorizado_at' => 'datetime', 'retirado_at' => 'datetime'];
    }

    public function compromiso(): BelongsTo
    {
        return $this->belongsTo(CompromisoPresupuestario::class, 'compromiso_presupuestario_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por_id');
    }

    public function abierta(): bool
    {
        return $this->estado === self::SOLICITADA;
    }
}
