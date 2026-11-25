<?php

namespace App\Models;

use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\TipoAutorizacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M5.3: solicitud de autorización de una orden (una revisión). Conserva la huella y la copia del alcance
 * solicitado y, como máximo, una decisión. Historial: no se edita ni se elimina desde la aplicación.
 */
class SolicitudAutorizacion extends Model
{
    protected $table = 'solicitudes_autorizacion';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados explícitos. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'tipo' => TipoAutorizacion::class,
            'estado' => EstadoSolicitudAutorizacion::class,
            'alcance' => 'array',
            'numero' => 'integer',
            'decidida_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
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
    public function reenvioDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reenvio_de_id');
    }
}
