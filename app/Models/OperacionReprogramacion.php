<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoOperacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Registro histórico de un cambio de fechas; no se edita ni se elimina desde la aplicación. */
class OperacionReprogramacion extends Model
{
    protected $table = 'operacion_reprogramaciones';

    public const UPDATED_AT = null;

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoOperacion::class,
            'fecha_inicio_anterior' => FechaCalendario::class,
            'fecha_limite_anterior' => FechaCalendario::class,
            'fecha_inicio_nueva' => FechaCalendario::class,
            'fecha_limite_nueva' => FechaCalendario::class,
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
