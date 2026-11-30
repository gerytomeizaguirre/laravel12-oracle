<?php

namespace App\Models;

use App\Enums\Prioridad;
use App\Models\Concerns\RegistroInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fase 5 (mejora 2): hallazgo registrado en una inspección. Informativo: no crea órdenes correctivas, tickets ni
 * sanciones; el flujo de seguimiento queda pendiente de definición.
 */
class HallazgoInspeccion extends Model
{
    use RegistroInmutable;

    protected $table = 'hallazgos_inspeccion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['prioridad' => Prioridad::class];
    }

    /** @return BelongsTo<Inspeccion, $this> */
    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(Inspeccion::class);
    }

    /** @return BelongsTo<RespuestaInspeccion, $this> */
    public function respuesta(): BelongsTo
    {
        return $this->belongsTo(RespuestaInspeccion::class, 'respuesta_inspeccion_id');
    }
}
