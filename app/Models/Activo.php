<?php

namespace App\Models;

use App\Enums\EstadoTecnico;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Equipo individual de una infraestructura crítica. `activo` es la habilitación
 * administrativa; `estado_tecnico` describe su condición operativa.
 */
class Activo extends Model
{
    protected $table = 'activos';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'estado_tecnico' => EstadoTecnico::class, 'fecha_puesta_servicio' => 'date',
            'token_publico_revocado_at' => 'datetime'];
    }

    public function periodosIndisponibilidad(): HasMany
    {
        return $this->hasMany(PeriodoIndisponibilidad::class);
    }

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoActivo::class, 'tipo_activo_id');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** Infraestructura crítica que contiene el activo. */
    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    /** Historial de mantenimiento del activo (incluye eliminados lógicamente solo cuando se pide withTrashed). */
    public function mantenimientos(): HasMany
    {
        return $this->hasMany(Mantenimiento::class);
    }

    /** QR público: token no enumerable y revocable; null si no existe o se revocó. */
    public function tokenPublicoVigente(): ?string
    {
        return $this->token_publico !== null && $this->token_publico_revocado_at === null ? $this->token_publico : null;
    }

    /** Alcance de consulta: los activos de las infraestructuras visibles. El responsable no concede acceso. */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if (! $actor->tienePermiso('activos.consultar')) {
            $consulta->whereRaw('1 = 0');

            return;
        }
        $visibles = app(AlcanceInfraestructura::class)->visibles($actor);
        if ($visibles === null) {
            return;
        }
        $consulta->whereIn($consulta->qualifyColumn('infraestructura_id'), $visibles ?: [0]);
    }

    /**
     * Activos habilitados de una infraestructura visible. El estado técnico no excluye
     * equipos averiados: pueden necesitar un mantenimiento correctivo.
     */
    public function scopeSeleccionablesPara(Builder $consulta, User $actor, ?InfraestructuraCritica $infraestructura = null): void
    {
        $consulta->where('activos.activo', true)->visiblePara($actor)
            ->whereHas('infraestructura', fn (Builder $q) => $q->where('estado', '!=', 'dada_de_baja'));
        if ($infraestructura) {
            $consulta->where('activos.infraestructura_id', $infraestructura->id);
        }
    }
}
