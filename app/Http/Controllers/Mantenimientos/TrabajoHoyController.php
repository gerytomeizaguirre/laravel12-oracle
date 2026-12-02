<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Enums\EstadoMantenimiento;
use App\Enums\EstadoTareaTrabajo;
use App\Http\Controllers\Controller;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\TareaTrabajo;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** «¿Qué vas a trabajar hoy?»: tareas propias de hoy, atrasadas y próximas, con su mantenimiento o proyecto. */
class TrabajoHoyController extends Controller
{
    public function __invoke(Request $request): View
    {
        $actor = $request->user();
        abort_unless($actor->puedeAcceder(), 403);
        $hoy = now(Operacion::ZONA)->toDateString();
        $base = fn () => TareaTrabajo::query()->where('responsable_id', $actor->id)->where('estado', '!=', EstadoTareaTrabajo::Completada->value)
            ->with(['mantenimiento:id,codigo,nombre,activo_id,estado', 'mantenimiento.activo:id,codigo,nombre', 'proyecto:id,codigo,operacion_id', 'proyecto.operacion:id,nombre']);

        return view('trabajo-hoy', [
            'hoy' => $hoy,
            'atrasadas' => $base()->whereDate('fecha_prevista', '<', $hoy)->orderBy('fecha_prevista')->get(),
            'deHoy' => $base()->whereDate('fecha_prevista', $hoy)->orderBy('id')->get(),
            'proximas' => $base()->whereDate('fecha_prevista', '>', $hoy)->whereDate('fecha_prevista', '<=', now(Operacion::ZONA)->addDays(7)->toDateString())->orderBy('fecha_prevista')->get(),
            'mantenimientos' => Mantenimiento::query()->where('responsable_id', $actor->id)
                ->whereIn('estado', [EstadoMantenimiento::Programado->value, EstadoMantenimiento::EnEjecucion->value])
                ->whereDate('fecha_programada', '<=', $hoy)->with('activo:id,codigo,nombre')->orderBy('fecha_programada')->get(),
        ]);
    }
}
