<?php

namespace App\Models;

use App\Enums\NivelAplicacion;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Regla de aplicabilidad de una plantilla: siempre un proceso y, según el nivel, exactamente una
 * subárea, un tipo de activo o un activo de ese proceso. Retirar desactiva la fila sin borrarla.
 */
class AplicacionCatalogo extends Model
{
    protected $table = 'aplicaciones_catalogo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'nivel' => NivelAplicacion::class];
    }

    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(CatalogoActividad::class, 'catalogo_actividad_id');
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class);
    }

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoActivo::class, 'tipo_activo_id');
    }

    public function activoIndividual(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** Clave única por plantilla, independiente de los NULL (portable entre SQLite y MySQL). */
    public static function clave(NivelAplicacion $nivel, int $procesoId, ?int $destinoId): string
    {
        return match ($nivel) {
            NivelAplicacion::Proceso => 'proceso:'.$procesoId,
            NivelAplicacion::Subarea => 'subarea:'.$destinoId,
            NivelAplicacion::TipoActivo => 'tipo:'.$procesoId.':'.$destinoId,
            NivelAplicacion::Activo => 'activo:'.$destinoId,
        };
    }

    /**
     * Reglas que un lector puede ver: las de procesos con asignación explícita activa. Supervisor y
     * Operador solo ven reglas vigentes; el Auditor también las retiradas (historial).
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if ($actor->tienePermiso('catalogo.administrar')) {
            return;
        }
        $consulta->whereHas('proceso', fn (Builder $q) => $q->visiblePara($actor));
        if ($actor->rolDefinido() !== Rol::Auditor) {
            $consulta->where('aplicaciones_catalogo.activo', true);
        }
    }

    /**
     * Reglas vigentes que alcanzan un contexto. Combinación acumulativa: en un contexto aplican las
     * reglas del proceso, las de su subárea (si la hay) y, cuando hay activo o tipo, las de ese tipo y
     * las de ese activo. Se usa dentro de whereHas/EXISTS, de modo que una plantilla alcanzada por
     * varias reglas aparece una sola vez.
     */
    public function scopeAlcanzan(Builder $consulta, int $procesoId, ?int $subareaId = null, ?int $tipoId = null, ?int $activoId = null): void
    {
        $consulta->where('aplicaciones_catalogo.activo', true)->where('aplicaciones_catalogo.proceso_id', $procesoId)
            ->where(function (Builder $q) use ($subareaId, $tipoId, $activoId) {
                $q->where('aplicaciones_catalogo.nivel', NivelAplicacion::Proceso->value);
                if ($subareaId) {
                    $q->orWhere(fn (Builder $s) => $s->where('aplicaciones_catalogo.nivel', NivelAplicacion::Subarea->value)
                        ->where('aplicaciones_catalogo.subarea_id', $subareaId));
                }
                if ($tipoId) {
                    $q->orWhere(fn (Builder $t) => $t->where('aplicaciones_catalogo.nivel', NivelAplicacion::TipoActivo->value)
                        ->where('aplicaciones_catalogo.tipo_activo_id', $tipoId));
                }
                if ($activoId) {
                    $q->orWhere(fn (Builder $a) => $a->where('aplicaciones_catalogo.nivel', NivelAplicacion::Activo->value)
                        ->where('aplicaciones_catalogo.activo_id', $activoId));
                }
            });
    }

    public function destino(): string
    {
        return match ($this->nivel) {
            NivelAplicacion::Proceso => 'Todo el proceso',
            NivelAplicacion::Subarea => $this->subarea->codigo.' · '.$this->subarea->nombre,
            NivelAplicacion::TipoActivo => $this->tipo->codigo.' · '.$this->tipo->nombre,
            NivelAplicacion::Activo => $this->activoIndividual->codigo.' · '.$this->activoIndividual->nombre,
        };
    }
}
