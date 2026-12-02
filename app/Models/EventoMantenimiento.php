<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historial de ejecución de mantenimientos, proyectos y sus tareas. No se edita ni se elimina. */
class EventoMantenimiento extends Model
{
    protected $table = 'eventos_mantenimiento';

    public $timestamps = false;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial no se elimina.'));
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function registrar(?User $actor, string $accion, ?string $detalle, array $contexto): self
    {
        $evento = new self;
        $evento->forceFill($contexto + ['user_id' => $actor?->id, 'accion' => $accion,
            'detalle' => $detalle === null ? null : mb_substr($detalle, 0, 500), 'created_at' => now()])->save();

        return $evento;
    }
}
