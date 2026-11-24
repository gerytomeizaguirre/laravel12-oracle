<?php

namespace App\Models;

use App\Enums\EstadoActividad;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro histórico de un cambio de estado de actividad; no se edita ni se elimina desde la aplicación. */
class ActividadTransicion extends Model
{
    protected $table = 'actividad_transiciones';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado_anterior' => EstadoActividad::class,
            'estado_nuevo' => EstadoActividad::class,
        ];
    }

    /** @return BelongsTo<Actividad, $this> */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class, 'actividad_id');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
