<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoOperacion;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * M5.2: opciones del contexto de una orden (proceso → subárea opcional → activo opcional) para el
 * formulario de operaciones. Mismos contratos que el despacho F1.4: procesos con asignación explícita
 * vigente (Administrador: todos los activos), subáreas activas y activos habilitados (averiados incluidos).
 *
 * El filtrado por proceso y subárea en el navegador es solo una ayuda: ResolverContextoOperacion vuelve a
 * validar todo con filas bloqueadas. En edición se añade lo que la orden ya tiene, aunque se haya
 * desactivado, porque conservarlo es válido (historia).
 */
class OpcionesContextoOrden
{
    /** @return array{procesos: Collection<int, Proceso>, subareas: Collection<int, Subarea>, activos: Collection<int, Activo>} */
    public function para(User $actor, ?Operacion $actual = null): array
    {
        $procesos = Proceso::query()->seleccionablesPara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id', 'activo']);
        if ($actual?->proceso && ! $procesos->contains('id', $actual->proceso_id)) {
            $procesos->push($actual->proceso);
        }
        $ids = $procesos->pluck('id')->all() ?: [0];

        $subareas = Subarea::query()->whereIn('proceso_id', $ids)->where('activo', true)
            ->orderBy('codigo')->get(['id', 'proceso_id', 'codigo', 'nombre', 'activo']);
        if ($actual?->subarea && ! $subareas->contains('id', $actual->subarea_id)) {
            $subareas->push($actual->subarea);
        }

        $activos = Activo::query()->whereIn('proceso_id', $ids)->where('activos.activo', true)
            ->where(fn (Builder $q) => $q->whereNull('activos.subarea_id')
                ->orWhereHas('subarea', fn (Builder $s) => $s->where('subareas.activo', true)))
            ->orderBy('codigo')->get(['id', 'proceso_id', 'subarea_id', 'codigo', 'nombre', 'estado_tecnico', 'activo']);
        if ($actual?->activo && ! $activos->contains('id', $actual->activo_id)) {
            $activos->push($actual->activo);
        }

        return ['procesos' => $procesos->values(), 'subareas' => $subareas->values(), 'activos' => $activos->values()];
    }

    /**
     * Mismas condiciones que ResolverContextoOperacion: una orden sin contexto puede recibirlo mientras no
     * esté terminada; un contexto fijado cambia solo en borrador y sin actividades del catálogo.
     */
    public function editable(Operacion $operacion): bool
    {
        if ($operacion->estado->terminal()) {
            return false;
        }

        return $operacion->proceso_id === null
            || ($operacion->estado === EstadoOperacion::Borrador && ! $operacion->actividades()->whereNotNull('catalogo_actividad_id')->exists());
    }
}
