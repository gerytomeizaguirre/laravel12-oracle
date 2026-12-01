<?php

namespace App\Models;

use App\Enums\EstadoRecepcion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M5.4: solicitud de recepción técnica de una orden y su única decisión. Sin asignación masiva. */
class RecepcionOrden extends Model
{
    protected $table = 'recepciones_orden';

    protected $guarded = ['*'];

    /** B-11: una recepción decidida es historia; una corrección posterior exige una recepción nueva (también lo impide un trigger). */
    protected static function booted(): void
    {
        static::updating(function (self $recepcion): void {
            if ($recepcion->getRawOriginal('decidida_por_id') !== null) {
                throw new LogicException('Una recepción decidida no puede modificarse.');
            }
        });
        static::deleting(function (self $recepcion): void {
            if ($recepcion->getRawOriginal('decidida_por_id') !== null) {
                throw new LogicException('Una recepción decidida se conserva en el historial.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'estado' => EstadoRecepcion::class,
            'numero' => 'integer',
            'resumen' => 'array',
            'independencia' => 'array',
            'decidida_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    /** @return BelongsTo<User, $this> */
    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitada_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidida_por_id');
    }

    /** @return BelongsTo<SolicitudAutorizacion, $this> */
    public function autorizacion(): BelongsTo
    {
        return $this->belongsTo(SolicitudAutorizacion::class, 'solicitud_autorizacion_id');
    }
}
