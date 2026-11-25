<?php

namespace App\Queries\Mantenimiento;

use App\Enums\Rol;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\User;
use App\Policies\PlanMantenimientoPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * M6.1: opciones del formulario de planes. Solo procesos que la cuenta administra y elementos vigentes; al editar
 * se añaden las referencias que el plan ya tiene aunque se hayan desactivado (para no perderlas en silencio).
 * Es una ayuda: GuardarPlanMantenimiento vuelve a validar todo en el servidor con filas bloqueadas.
 */
class OpcionesPlan
{
    public function __construct(private PlanMantenimientoPolicy $politica) {}

    /** @return array<string, Collection> */
    public function para(User $actor, ?PlanMantenimiento $plan = null): array
    {
        $procesos = Proceso::query()->where(fn (Builder $q) => $q->where('activo', true)->when($plan, fn ($w) => $w->orWhere('id', $plan->proceso_id)))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id', 'activo'])
            ->filter(fn (Proceso $p) => $this->politica->gestionaProceso($actor, $p))->values();
        $ids = $procesos->pluck('id')->all() ?: [0];
        $conserva = fn (string $columna) => fn (Builder $q) => $q->where('activo', true)->when($plan?->{$columna}, fn ($w) => $w->orWhere('id', $plan->{$columna}));

        return [
            'procesos' => $procesos,
            'subareas' => Subarea::query()->whereIn('proceso_id', $ids)->where($conserva('subarea_id'))->orderBy('codigo')
                ->get(['id', 'proceso_id', 'codigo', 'nombre', 'activo']),
            'activos' => Activo::query()->whereIn('proceso_id', $ids)->where($conserva('activo_id'))->orderBy('codigo')
                ->get(['id', 'proceso_id', 'subarea_id', 'codigo', 'nombre', 'activo']),
            // Plantillas con alguna regla vigente en los procesos ofrecidos; la aplicabilidad exacta al alcance
            // (subárea, tipo o activo) la comprueba el servidor.
            'plantillas' => CatalogoActividad::query()->where($conserva('catalogo_actividad_id'))
                ->where(fn (Builder $q) => $q->whereHas('aplicaciones', fn ($a) => $a->where('activo', true)->whereIn('proceso_id', $ids))
                    ->when($plan, fn ($w) => $w->orWhere('id', $plan->catalogo_actividad_id)))
                ->with(['versionActual', 'aplicaciones' => fn ($a) => $a->where('activo', true)->select(['id', 'catalogo_actividad_id', 'proceso_id'])])
                ->orderBy('codigo')->get(['id', 'codigo', 'activo']),
            // Responsables: Supervisores y Operadores activos con asignación vigente a alguno de los procesos.
            'responsables' => User::query()->where('activo', true)->whereIn('rol', [Rol::Supervisor->value, Rol::Operador->value])
                ->whereHas('procesos', fn ($q) => $q->whereIn('procesos.id', $ids)->where('proceso_usuario.activo', true))
                ->with(['procesos' => fn ($q) => $q->where('proceso_usuario.activo', true)->select('procesos.id')])
                ->orderBy('name')->get(['id', 'name', 'rol', 'cargo']),
        ];
    }
}
