<?php

namespace App\Http\Controllers;

use App\Enums\EstadoTareaTrabajo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Plan de ejecución (versión reducida): mantenimientos, proyectos y tareas en el tiempo, con responsables, fechas,
 * avance y atrasos, dentro del alcance de cada usuario. Lo pendiente y lo atrasado también llega a la campanita.
 */
class PlanEjecucionController extends Controller
{
    public function __invoke(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->puedeAcceder() && $actor->rolDefinido() !== null, 403);
        $f = $request->validate(['desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'infraestructura' => ['nullable', 'integer']]);
        $hoy = CarbonImmutable::parse(Operacion::hoy());
        $desde = isset($f['desde']) ? CarbonImmutable::parse($f['desde']) : $hoy->subDays(7);
        $hasta = isset($f['hasta']) ? CarbonImmutable::parse($f['hasta']) : $hoy->addDays(30);
        $infra = isset($f['infraestructura']) ? (int) $f['infraestructura'] : null;

        $mantenimientos = Mantenimiento::query()->visiblePara($actor)
            ->whereDate('fecha_programada', '>=', $desde->toDateString())->whereDate('fecha_programada', '<=', $hasta->toDateString())
            ->when($infra, fn ($q) => $q->whereHas('activo', fn ($a) => $a->where('infraestructura_id', $infra)))
            ->with(['activo:id,codigo,nombre,infraestructura_id', 'activo.infraestructura:id,codigo', 'responsable:id,name'])
            ->withCount(['tareas', 'tareas as completadas_count' => fn ($t) => $t->where('estado', EstadoTareaTrabajo::Completada->value)])
            ->orderBy('fecha_programada')->get();
        $tareas = TareaTrabajo::query()->visiblePara($actor)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->whereDate('fecha_prevista', '<=', $hasta->toDateString())
            ->when($infra, fn ($q) => $q->where(fn ($w) => $w->whereHas('mantenimiento.activo', fn ($a) => $a->where('infraestructura_id', $infra))
                ->orWhereHas('proyectoInfraestructura', fn ($p) => $p->where('infraestructura_id', $infra))))
            ->with(['responsable:id,name', 'mantenimiento:id,codigo', 'proyectoInfraestructura:id,codigo', 'proyecto:id,codigo'])
            ->orderBy('fecha_prevista')->limit(300)->get();
        $proyectos = ProyectoInfraestructura::query()->visiblePara($actor)->whereNotIn('estado', ['cerrado', 'cancelado'])
            ->when($infra, fn ($q) => $q->where('infraestructura_id', $infra))->with(['supervisor:id,name', 'infraestructura:id,codigo'])
            ->withCount(['tareas', 'tareas as completadas_count' => fn ($t) => $t->where('estado', EstadoTareaTrabajo::Completada->value)])->orderBy('id')->get();

        return view('plan-ejecucion', [
            'desde' => $desde, 'hasta' => $hasta, 'hoy' => $hoy, 'filtros' => $f,
            'mantenimientos' => $mantenimientos, 'tareas' => $tareas, 'proyectos' => $proyectos,
            'infraestructuras' => InfraestructuraCritica::query()->visiblePara($actor)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }
}
