<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoTarea;
use Database\Factories\TareaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tarea simple: hereda responsable y alcance de su actividad. */
class Tarea extends Model
{
    /** @use HasFactory<TareaFactory> */
    use HasFactory;

    protected $table = 'tareas';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoTarea::class,
            'orden' => 'integer',
            'fecha_inicio' => FechaCalendario::class,
            'fecha_limite' => FechaCalendario::class,
            'cerrada_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Actividad, $this> */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class, 'actividad_id');
    }

    /** @return BelongsTo<User, $this> */
    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por_id');
    }

    /** Vencida: fecha límite pasada y todavía pendiente (condición calculada, no un estado). */
    public function vencida(): bool
    {
        return $this->estado === EstadoTarea::Pendiente && $this->fecha_limite->format('Y-m-d') < Operacion::hoy();
    }
}
