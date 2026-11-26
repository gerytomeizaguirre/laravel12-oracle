<?php

namespace App\Models;

use App\Enums\ResultadoVerificacionEntregable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M8.4: decisión de verificación independiente sobre una presentación (una sola por presentación; inmutable). */
class DecisionEntregable extends Model
{
    public $timestamps = false;

    protected $table = 'decisiones_entregable';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las decisiones son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las decisiones no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['decision' => ResultadoVerificacionEntregable::class, 'entregable_version' => 'integer', 'condiciones' => 'array', 'created_at' => 'datetime'];
    }

    public function presentacion(): BelongsTo
    {
        return $this->belongsTo(PresentacionEntregable::class, 'presentacion_id');
    }

    public function verificador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verificada_por_id');
    }
}
