<?php

namespace App\Models;

use App\Enums\EstadoTareaTrabajo;
use App\Support\Zona;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Tarea de un mantenimiento o de un proyecto (exactamente uno de los dos; nunca independiente). */
class TareaTrabajo extends Model
{
    use SoftDeletes;

    protected $table = 'tareas_trabajo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoTareaTrabajo::class, 'fecha_prevista' => 'date', 'completada_at' => 'datetime', 'costo_contratacion' => 'decimal:2'];
    }

    /** Fase 1 (C.3): ninguna escritura deja una tarea sin entidad principal ni con las dos a la vez. */
    protected static function booted(): void
    {
        static::saving(function (TareaTrabajo $tarea): void {
            // Versión reducida: también un proyecto de infraestructura (proyecto_infraestructura_id).
            if (count(array_filter([$tarea->mantenimiento_id, $tarea->proyecto_infraestructura_id], fn ($v) => $v !== null)) !== 1) {
                throw new \LogicException('Una tarea pertenece a exactamente un mantenimiento o un proyecto.');
            }
        });
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class);
    }

    public function proyectoInfraestructura(): BelongsTo
    {
        return $this->belongsTo(ProyectoInfraestructura::class, 'proyecto_infraestructura_id');
    }

    public function contratista(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'contratista_id');
    }

    /** C-1: solicitudes de materiales pedidas desde la tarea. */
    public function solicitudesMaterial(): HasMany
    {
        return $this->hasMany(SolicitudMaterial::class, 'tarea_trabajo_id');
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
        // Fecha civil contra fecha civil de Honduras: comparar instantes marcaba «atrasada» toda tarea de hoy (00:00 UTC < 06:00 UTC).
        return $this->estado !== EstadoTareaTrabajo::Completada && $this->fecha_prevista->toDateString() < Zona::hoy();
    }

    /** Operadores adicionales de la tarea (el responsable es el principal). */
    public function operadores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tarea_trabajo_operador')->withTimestamps();
    }

    /** Tareas que ejecuta el usuario: como responsable o como operador adicional. */
    public function scopeAsignadaA(Builder $consulta, int $usuarioId): Builder
    {
        return $consulta->where(fn ($q) => $q->where($this->qualifyColumn('responsable_id'), $usuarioId)
            ->orWhereHas('operadores', fn ($o) => $o->whereKey($usuarioId)));
    }

    public function asignadaA(User $usuario): bool
    {
        return (int) $this->responsable_id === $usuario->id || $this->operadores()->whereKey($usuario->id)->exists();
    }

    /** Tareas de mantenimientos o proyectos que el actor puede consultar. */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->where(fn ($q) => $q
            ->whereHas('mantenimiento', fn ($m) => $m->visiblePara($actor))
            ->orWhereHas('proyectoInfraestructura', fn ($p) => $p->visiblePara($actor))
            ->orWhere('responsable_id', $actor->id)
            ->orWhereHas('operadores', fn ($o) => $o->whereKey($actor->id)));
    }

    /** Plan v4: quién ejecuta la tarea, como lo muestra la matriz («Externo: Empresa», nombre del operador o vacío). */
    public function quienEjecuta(): string
    {
        if ($this->ejecutor === 'contratista') {
            return 'Externo: '.($this->contratista?->nombre ?? 'empresa sin nombre');
        }

        return $this->responsable?->name ?? '';
    }

    public function esExterna(): bool
    {
        return $this->ejecutor === 'contratista';
    }

    public function contexto(): string
    {
        return $this->mantenimiento ? 'Mantenimiento '.$this->mantenimiento->codigo
            : 'Proyecto '.($this->proyectoInfraestructura?->codigo ?? '');
    }
}
