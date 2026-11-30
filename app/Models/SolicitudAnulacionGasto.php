<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * D-08: solicitud de anulación de un gasto confirmado; la autoriza un revisor independiente.
 * Estados: solicitada → autorizada | retirada. Contenido inmutable; sin borrado (restricciones en la base).
 */
class SolicitudAnulacionGasto extends Model
{
    public const SOLICITADA = 'solicitada';

    public const AUTORIZADA = 'autorizada';

    public const RETIRADA = 'retirada';

    protected $table = 'solicitudes_anulacion_gasto';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['gasto_id' => 'integer', 'abierta_gasto_id' => 'integer', 'solicitado_por_id' => 'integer',
            'autorizado_por_id' => 'integer', 'retirado_por_id' => 'integer',
            'solicitado_at' => 'datetime', 'autorizado_at' => 'datetime', 'retirado_at' => 'datetime'];
    }

    public function gasto(): BelongsTo
    {
        return $this->belongsTo(Gasto::class, 'gasto_id');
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
