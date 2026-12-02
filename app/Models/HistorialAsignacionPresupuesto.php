<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class HistorialAsignacionPresupuesto extends Model
{
    protected $table = 'historial_asignaciones_presupuesto';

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

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }
}
