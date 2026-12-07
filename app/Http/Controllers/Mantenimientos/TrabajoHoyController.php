<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Support\Zona;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * «Tareas por ejecutar» (antes «¿Qué vas a trabajar hoy?»): tareas propias de hoy, atrasadas y próximas, con su mantenimiento o proyecto.
 * El Supervisor ve además, aparte y con su responsable, las tareas pendientes de los mantenimientos que supervisa (las
 * mismas por las que recibe avisos de atraso). Nunca se muestran tareas ajenas solo para no dejar la pantalla vacía.
 * Las tareas eliminadas lógicamente quedan fuera por el alcance de SoftDeletes.
 */
class TrabajoHoyController extends Controller
{
    public function __invoke(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->puedeAcceder(), 403);
        $hoy = now(Zona::ZONA)->toDateString();
        // Ajuste del asesor: el operador ve las tareas de todo el mes (al menos 7 días): la fecha de un preventivo es
        // sugerida y puede ejecutarse antes.
        $limite = max(now(Zona::ZONA)->addDays(7)->toDateString(), now(Zona::ZONA)->endOfMonth()->toDateString());
        $relaciones = ['responsable:id,name', 'mantenimiento:id,codigo,nombre,activo_id,estado', 'mantenimiento.activo:id,codigo,nombre',
            'proyectoInfraestructura:id,codigo,nombre,estado,supervisor_id,infraestructura_id'];
        $esSupervisor = $actor->rolDefinido() === Rol::Supervisor;
        // Administrador no ejecutan trabajo: en lugar de una página siempre vacía consultan, sin acciones, el
        // trabajo del día de su alcance (mismo visiblePara que Tareas y Mantenimientos; no se amplía ningún acceso).
        $consulta = $actor->rolDefinido() === Rol::Administrador;
        $base = fn () => TareaTrabajo::query()
            ->when($consulta, fn ($q) => $q->visiblePara($actor), fn ($q) => $q->asignadaA($actor->id))
            ->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->with($relaciones);

        return view('trabajo-hoy', [
            'hoy' => $hoy,
            'atrasadas' => $base()->whereDate('fecha_prevista', '<', $hoy)->orderBy('fecha_prevista')->get(),
            'deHoy' => $base()->whereDate('fecha_prevista', $hoy)->orderBy('id')->get(),
            'proximas' => $base()->whereDate('fecha_prevista', '>', $hoy)->whereDate('fecha_prevista', '<=', $limite)->orderBy('fecha_prevista')->get(),
            'supervisadas' => $esSupervisor
                ? TareaTrabajo::query()->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
                    ->where('responsable_id', '!=', $actor->id)
                    ->whereHas('mantenimiento', fn ($m) => $m->where('supervisor_id', $actor->id))
                    ->whereDate('fecha_prevista', '<=', $limite)->with($relaciones)->orderBy('fecha_prevista')->orderBy('id')->get()
                : collect(),
            'mantenimientos' => Mantenimiento::query()
                ->when($consulta, fn ($q) => $q->visiblePara($actor),
                    fn ($q) => $q->where(fn ($q) => $q->where('responsable_id', $actor->id)->when($esSupervisor, fn ($q) => $q->orWhere('supervisor_id', $actor->id))))
                ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::Aprobado->value, EstadoMantenimiento::EnEjecucion->value])
                ->whereDate('fecha_programada', '<=', $hoy)->with('activo:id,codigo,nombre')->orderBy('fecha_programada')->get(),
            'esSupervisor' => $esSupervisor,
            'consulta' => $consulta,
        ]);
    }
}
