<?php

namespace App\Models;

use App\Enums\EstadoTareaTrabajo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Tarea de un mantenimiento o de un proyecto (exactamente uno de los dos; nunca independiente). */
class TareaTrabajo extends Model
{
    use SoftDeletes;

    protected $table = 'tareas_trabajo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoTareaTrabajo::class, 'fecha_prevista' => 'date', 'completada_at' => 'datetime'];
    }

    /** Fase 1 (C.3): ninguna escritura deja una tarea sin entidad principal ni con las dos a la vez. */
    protected static function booted(): void
    {
        static::saving(function (TareaTrabajo $tarea): void {
            if (($tarea->mantenimiento_id === null) === ($tarea->proyecto_id === null)) {
                throw new \LogicException('Una tarea pertenece a exactamente un mantenimiento o un proyecto.');
            }
        });
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class);
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function eliminadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'eliminado_por_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function atrasada(): bool
    {
        return $this->estado !== EstadoTareaTrabajo::Completada && $this->fecha_prevista->lt(now(Operacion::ZONA)->startOfDay());
    }

    /** Tareas de mantenimientos o proyectos que el actor puede consultar. */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->where(fn ($q) => $q
            ->whereHas('mantenimiento', fn ($m) => $m->visiblePara($actor))
            ->orWhereHas('proyecto', fn ($p) => $p->visiblePara($actor))
            ->orWhere('responsable_id', $actor->id));
    }

    public function contexto(): string
    {
        return $this->mantenimiento ? 'Mantenimiento '.$this->mantenimiento->codigo : 'Proyecto '.($this->proyecto?->codigo ?? '');
    }
}
