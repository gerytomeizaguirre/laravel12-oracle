<?php

namespace App\Models;

use App\Enums\EstadoSolicitudMaterial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Solicitud de materiales de un operador desde su tarea de mantenimiento. */
class SolicitudMaterial extends Model
{
    protected $table = 'solicitudes_material';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoSolicitudMaterial::class, 'decidido_at' => 'datetime', 'entregado_at' => 'datetime', 'cerrado_at' => 'datetime'];
    }

    /** Autor del envío (RegistrarEnvioUnico compara con creado_por_id). */
    public function getCreadoPorIdAttribute(): ?int
    {
        return $this->solicitado_por_id === null ? null : (int) $this->solicitado_por_id;
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(TareaTrabajo::class, 'tarea_trabajo_id')->withTrashed();
    }

    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class)->withTrashed();
    }

    /** Plan v4: una solicitud pertenece a un mantenimiento o a un proyecto de infraestructura. */
    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(ProyectoInfraestructura::class, 'proyecto_infraestructura_id');
    }

    /** Inventario de origen elegido en proyectos de infraestructura nueva (una infraestructura que gestiona su Supervisor). */
    public function infraestructuraOrigen(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_origen_id');
    }

    /** Mantenimiento o proyecto al que pertenece la solicitud. */
    public function contexto(): Mantenimiento|ProyectoInfraestructura|null
    {
        return $this->mantenimiento_id !== null ? $this->mantenimiento : $this->proyecto;
    }

    public function solicitadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(LineaSolicitudMaterial::class)->orderBy('id');
    }

    /** Mismo alcance que el mantenimiento o el proyecto al que pertenece. */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->where(fn (Builder $q) => $q->whereHas('mantenimiento', fn (Builder $m) => $m->visiblePara($actor))
            ->orWhereHas('proyecto', fn (Builder $p) => $p->visiblePara($actor)));
    }
}
