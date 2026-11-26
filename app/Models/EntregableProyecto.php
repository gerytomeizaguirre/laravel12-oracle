<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoPlanificacion;
use App\Enums\TipoEjecucion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * M8.3: resultado verificable de un hito. No es una actividad M5: la actividad vinculada (opcional, de la misma orden
 * central) conserva la ejecución operativa. Presentación, verificación, aceptación o rechazo son de M8.4.
 */
class EntregableProyecto extends Model
{
    protected $table = 'entregables_proyecto';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $entregable): void {
            if ($entregable->isDirty(['proyecto_id', 'hito_id', 'token_envio', 'secuencia', 'codigo', 'creado_por_id', 'created_at'])) {
                throw new LogicException('El proyecto, el hito, la secuencia, el código y el autor de un entregable son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los entregables se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return [
            'estado' => EstadoPlanificacion::class, 'tipo_ejecucion' => TipoEjecucion::class,
            'version' => 'integer', 'secuencia' => 'integer', 'fecha_comprometida' => FechaCalendario::class,
        ];
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function hito(): BelongsTo
    {
        return $this->belongsTo(HitoProyecto::class, 'hito_id');
    }

    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class);
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionEjecutor::class, 'entregable_id');
    }

    public function presentaciones(): HasMany
    {
        return $this->hasMany(PresentacionEntregable::class, 'entregable_id');
    }

    protected function childRouteBindingRelationshipName($childType): string
    {
        return $childType === 'presentacion' ? 'presentaciones' : parent::childRouteBindingRelationshipName($childType);
    }

    public function vigente(): bool
    {
        return $this->estado === EstadoPlanificacion::Planificado;
    }
}
