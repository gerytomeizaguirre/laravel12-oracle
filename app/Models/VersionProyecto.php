<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\ModalidadProyecto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M8.1: instantánea inmutable del proyecto (versión 1 al registrarlo, N+1 por cada edición). */
class VersionProyecto extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'versiones_proyecto';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las versiones del proyecto son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las versiones del proyecto son inmutables.'));
    }

    protected function casts(): array
    {
        return ['modalidad' => ModalidadProyecto::class, 'version' => 'integer',
            'fecha_inicio' => FechaCalendario::class, 'fecha_limite' => FechaCalendario::class];
    }

    /** @return BelongsTo<Proyecto, $this> */
    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    /** @return BelongsTo<User, $this> */
    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function coordinador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinador_id');
    }
}
