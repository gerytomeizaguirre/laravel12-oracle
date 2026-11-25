<?php

namespace App\Models;

use App\Enums\OrigenCorrectivo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * M6.4: necesidad de mantenimiento correctivo que originó una orden M5 (como máximo una por orden). Conserva el
 * reporte tal como se recibió: no se edita ni se elimina. El diagnóstico y la reparación se documentan en la
 * intervención técnica (M6.3), que sí se corrige con revisiones.
 */
class OrdenCorrectiva extends Model
{
    protected $table = 'ordenes_correctivas';

    /** Solo se escribe mediante RegistrarMantenimientoCorrectivo con forceFill. */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'origen' => OrigenCorrectivo::class,
            'fecha_reporte' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El reporte de la falla es inmutable.'));
        static::deleting(fn () => throw new LogicException('El reporte de la falla no se elimina.'));
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reportadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reportado_por_id');
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
