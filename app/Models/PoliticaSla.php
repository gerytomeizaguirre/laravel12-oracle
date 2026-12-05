<?php

namespace App\Models;

use App\Enums\Prioridad;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Versión de la política de plazos (SLA) de una prioridad. Inmutable: un cambio registra otra versión desde ahora, y
 * cada ticket conserva la versión vigente cuando se fijó su prioridad.
 */
class PoliticaSla extends Model
{
    protected $table = 'politicas_sla';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['prioridad' => Prioridad::class, 'horas_respuesta' => 'integer', 'horas_resolucion' => 'integer',
            'vigente_desde' => 'datetime', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las políticas de SLA no se modifican: registra una versión nueva.'));
        static::deleting(fn () => throw new LogicException('Las políticas de SLA se conservan para su historial.'));
    }

    /** @return BelongsTo<User, $this> */
    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }
}
