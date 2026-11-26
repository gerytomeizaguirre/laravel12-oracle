<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoPlanificacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** M8.3: hito del cronograma de un proyecto. Se retira sin borrar; su historial vive en historial_cronograma_proyecto. */
class HitoProyecto extends Model
{
    protected $table = 'hitos_proyecto';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $hito): void {
            if ($hito->isDirty(['proyecto_id', 'token_envio', 'secuencia', 'codigo', 'creado_por_id', 'created_at'])) {
                throw new LogicException('El proyecto, la secuencia, el código y el autor de un hito son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los hitos se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return [
            'estado' => EstadoPlanificacion::class, 'version' => 'integer', 'secuencia' => 'integer', 'orden' => 'integer',
            'fecha_inicio' => FechaCalendario::class, 'fecha_fin' => FechaCalendario::class,
        ];
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function entregables(): HasMany
    {
        return $this->hasMany(EntregableProyecto::class, 'hito_id');
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function vigente(): bool
    {
        return $this->estado === EstadoPlanificacion::Planificado;
    }
}
