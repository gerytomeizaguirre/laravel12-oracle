<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M8.3: instantánea inmutable de cada alta, edición o retiro de un hito, entregable o asignación. */
class HistorialCronograma extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'historial_cronograma_proyecto';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial del cronograma no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial del cronograma no se elimina.'));
    }

    protected function casts(): array
    {
        return ['datos' => 'array', 'version' => 'integer'];
    }

    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }
}
