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

    /** Mismo alcance que el mantenimiento al que pertenece. */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        return $consulta->whereHas('mantenimiento', fn (Builder $m) => $m->visiblePara($actor));
    }
}
