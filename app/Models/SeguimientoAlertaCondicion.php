<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historial inmutable de seguimiento de una alerta de condición. */
class SeguimientoAlertaCondicion extends Model
{
    protected $table = 'seguimientos_alerta_condicion';

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El seguimiento de una alerta es inmutable.'));
        static::deleting(fn () => throw new LogicException('El seguimiento de una alerta no se elimina.'));
    }

    /** @return BelongsTo<User, $this> */
    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autor_id');
    }
}
