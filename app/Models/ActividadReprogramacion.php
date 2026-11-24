<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoActividad;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro histórico de un cambio de fechas de una actividad; no se edita ni se elimina desde la aplicación. */
class ActividadReprogramacion extends Model
{
    protected $table = 'actividad_reprogramaciones';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoActividad::class,
            'fecha_inicio_anterior' => FechaCalendario::class,
            'fecha_limite_anterior' => FechaCalendario::class,
            'fecha_inicio_nueva' => FechaCalendario::class,
            'fecha_limite_nueva' => FechaCalendario::class,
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
