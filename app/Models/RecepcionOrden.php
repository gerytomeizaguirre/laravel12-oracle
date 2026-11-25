<?php

namespace App\Models;

use App\Enums\EstadoRecepcion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** M5.4: solicitud de recepción técnica de una orden y su única decisión. Sin asignación masiva. */
class RecepcionOrden extends Model
{
    protected $table = 'recepciones_orden';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoRecepcion::class,
            'numero' => 'integer',
            'resumen' => 'array',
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
