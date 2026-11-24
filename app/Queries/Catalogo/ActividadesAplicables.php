<?php

namespace App\Queries\Catalogo;

use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Plantillas aplicables a un contexto proceso → subárea opcional → activo opcional (contrato para el
 * recorrido de F1.4; F1.3 no lo integra en formularios de trabajo).
 *
 * Combinación (acumulativa, sin duplicados):
 *  - solo proceso: reglas de nivel proceso;
 *  - proceso + subárea: además, las de esa subárea;
 *  - con activo: además, las de su tipo (con aplicabilidad tipo–proceso vigente) y las del propio activo;
 *    su subárea se toma del activo.
 * Cada plantilla aparece una vez aunque la alcancen varias reglas (EXISTS). Una regla más específica
 * no sustituye ni oculta a la general; tampoco concede permisos.
 */
class ActividadesAplicables
{
    /**
     * Plantillas activas seleccionables para un trabajo nuevo. Contexto incoherente, inactivo o fuera
     * del alcance del actor ⇒ consulta vacía (el servidor nunca confía en IDs del formulario).
     */
    public function seleccionables(User $actor, Proceso $proceso, ?Subarea $subarea = null, ?Activo $activo = null): Builder
    {
        $consulta = CatalogoActividad::query()->where('catalogo_actividades.activo', true)->with('versionActual');
        $procesoValido = Proceso::query()->seleccionablesPara($actor)->whereKey($proceso->id)->exists();
        $subareaValida = ! $subarea || Subarea::query()->seleccionablesPara($actor, $proceso)->whereKey($subarea->id)->exists();
        $activoValido = ! $activo || (Activo::query()->seleccionablesPara($actor, $proceso)->whereKey($activo->id)->exists()
            && (! $subarea || (int) $activo->subarea_id === (int) $subarea->id));
        // Activo::seleccionablesPara ya exige activo habilitado y su subárea (si la tiene) activa.
        if (! $procesoValido || ! $subareaValida || ! $activoValido) {
            return $consulta->whereRaw('1 = 0');
        }

        $reglas = fn (Builder $q) => self::reglasVigentes($q, $proceso, $subarea, $activo);

        return $consulta->whereHas('aplicaciones', $reglas);
    }

    /**
     * Reglas vigentes que alcanzan el contexto (misma condición que usa seleccionables). Permite mostrar
     * por qué aplica cada plantilla sin duplicarla: p. ej. ->with(['aplicaciones' => fn ($q) => ...]).
     */
    public static function reglasVigentes(Builder|Relation $q, Proceso $proceso, ?Subarea $subarea = null, ?Activo $activo = null): Builder|Relation
    {
        $subareaId = $activo ? $activo->subarea_id : $subarea?->id;

        return $q->alcanzan($proceso->id, $subareaId, $activo?->tipo_activo_id, $activo?->id)
            ->where(fn (Builder $r) => $r->where('aplicaciones_catalogo.nivel', '!=', 'tipo_activo')
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('proceso_tipo_activo')
                    ->whereColumn('proceso_tipo_activo.proceso_id', 'aplicaciones_catalogo.proceso_id')
                    ->whereColumn('proceso_tipo_activo.tipo_activo_id', 'aplicaciones_catalogo.tipo_activo_id')
                    ->where('proceso_tipo_activo.activo', true)));
    }

    /**
     * Filtro de consulta del listado (incluye historia: procesos o activos inactivos, plantillas inactivas
     * según el filtro de estado). Devuelve null sin contexto o false si es incoherente o ajeno al alcance.
     *
     * @return array{proceso: int, subarea: ?int, tipo: ?int, activo: ?int}|false|null
     */
    public function contextoDeFiltro(User $actor, array $filtros): array|false|null
    {
        if (empty($filtros['proceso_id'])) {
            // Subárea, tipo o activo sin proceso: el recorrido empieza siempre por el proceso.
            return empty($filtros['subarea_id']) && empty($filtros['tipo_activo_id']) && empty($filtros['activo_id']) ? null : false;
        }
        $proceso = Proceso::query()->visiblePara($actor)->find($filtros['proceso_id']);
        if (! $proceso) {
            return false;
        }
        $subareaId = $filtros['subarea_id'] ?? null;
        if ($subareaId && ! Subarea::query()->where('proceso_id', $proceso->id)->whereKey($subareaId)->exists()) {
            return false;
        }
        $tipoId = $filtros['tipo_activo_id'] ?? null;
        // El tipo debe estar o haber estado relacionado con el proceso (consulta histórica incluida).
        if ($tipoId && ! TipoActivo::query()->whereKey($tipoId)->whereHas('procesos', fn (Builder $q) => $q->whereKey($proceso->id))->exists()) {
            return false;
        }
        $activoId = $filtros['activo_id'] ?? null;
        if ($activoId) {
            $activo = Activo::query()->where('proceso_id', $proceso->id)->find($activoId);
            if (! $activo || ($subareaId && (int) $activo->subarea_id !== (int) $subareaId)
                || ($tipoId && (int) $activo->tipo_activo_id !== (int) $tipoId)) {
                return false;
            }
            $subareaId = $activo->subarea_id;
            $tipoId = $activo->tipo_activo_id;
        }

        return ['proceso' => (int) $proceso->id, 'subarea' => $subareaId ? (int) $subareaId : null,
            'tipo' => $tipoId ? (int) $tipoId : null, 'activo' => $activoId ? (int) $activoId : null];
    }

    /** Reglas vigentes del contexto, restringidas además a las visibles para el actor. */
    public static function filtrar(Builder $consulta, User $actor, array $contexto): void
    {
        $consulta->whereHas('aplicaciones', fn (Builder $q) => $q
            ->alcanzan($contexto['proceso'], $contexto['subarea'], $contexto['tipo'], $contexto['activo'])
            ->visiblePara($actor));
    }
}
