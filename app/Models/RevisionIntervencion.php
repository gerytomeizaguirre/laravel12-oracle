<?php

namespace App\Models;

use App\Enums\ResultadoIntervencion;
use App\Enums\TipoIntervencion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * M6.3: versión inmutable de una intervención (n.º 1 = registro inicial; las siguientes, correcciones con motivo).
 * No se actualiza ni se elimina desde la aplicación.
 */
class RevisionIntervencion extends Model
{
    protected $table = 'revisiones_intervencion';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las revisiones de una intervención son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las revisiones de una intervención no se eliminan.'));
    }

    protected function casts(): array
    {
        return [
            'tipo' => TipoIntervencion::class,
            'resultado' => ResultadoIntervencion::class,
            'inicio_real' => 'datetime',
            'fin_real' => 'datetime',
            'indisponibilidad_minutos' => 'integer',
            'numero' => 'integer',
            'campos' => 'array',
        ];
    }

    /** @return BelongsTo<IntervencionMantenimiento, $this> */
    public function intervencion(): BelongsTo
    {
        return $this->belongsTo(IntervencionMantenimiento::class, 'intervencion_mantenimiento_id');
    }

    /** @return BelongsTo<User, $this> */
    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function ejecutor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ejecutor_id');
    }
}
