<?php

namespace App\Http\Controllers\Mantenimientos;

use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Enums\EstadoTareaTrabajo;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Operacion;
use App\Models\TareaTrabajo;
use App\Support\ArchivosPrivados;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Tareas de mantenimientos y proyectos (nunca independientes). */
class TareaTrabajoController extends Controller
{
    public function __construct(private GestionTareasTrabajo $gestion) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', TareaTrabajo::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoTareaTrabajo::class)],
            'alcance' => ['nullable', Rule::in(['mias', 'todas', 'atrasadas'])],
            'eliminadas' => ['nullable', 'boolean'],
        ]);
        // Administrador y Auditor nunca son responsables de tareas: su vista inicial es todo su alcance (visiblePara).
        $alcance = $filtros['alcance'] ?? (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true) ? 'todas' : 'mias');
        $hoy = now(Operacion::ZONA)->toDateString();
        $tareas = TareaTrabajo::query()->visiblePara($actor)
            ->when($filtros['eliminadas'] ?? false, fn ($q) => $q->onlyTrashed())
            ->when($alcance === 'mias', fn ($q) => $q->where('responsable_id', $actor->id))
            ->when($alcance === 'atrasadas', fn ($q) => $q->where('estado', '!=', EstadoTareaTrabajo::Completada->value)->whereDate('fecha_prevista', '<', $hoy))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->with(['responsable:id,name', 'mantenimiento' => fn ($q) => $q->withTrashed()->select('id', 'codigo', 'nombre', 'activo_id', 'estado', 'deleted_at'),
                'mantenimiento.activo:id,codigo,nombre', 'proyecto:id,codigo,operacion_id', 'proyecto.operacion:id,nombre'])
            ->orderByRaw("case estado when 'completada' then 1 else 0 end")->orderBy('fecha_prevista')->paginate(25)->withQueryString();

        return view('tareas-trabajo.index', ['tareas' => $tareas, 'filtros' => $filtros + ['alcance' => $alcance], 'hoy' => $hoy]);
    }

    public function avanzar(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('avance'.$tarea->id, [
            'estado' => ['required', Rule::enum(EstadoTareaTrabajo::class)],
            'comentario' => ['nullable', 'string', 'max:1000'],
            'evidencia' => ['nullable', ...ArchivosPrivados::reglas()],
        ], ArchivosPrivados::mensajes('evidencia'));
        $this->gestion->avanzar($request->user(), $tarea, $v['estado'], $v['comentario'] ?? null, $request->file('evidencia'));

        return back()->with('status', 'Avance registrado.');
    }

    public function reasignar(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('reasignar'.$tarea->id, ['responsable_id' => ['required', 'integer', 'min:1']]);
        $this->gestion->reasignar($request->user(), $tarea, (int) $v['responsable_id']);

        return back()->with('status', 'Tarea reasignada.');
    }

    public function destroy(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $v = $request->validateWithBag('eliminar'.$tarea->id, ['motivo' => ['required', 'string', 'min:5', 'max:500'], 'confirmacion' => ['accepted']]);
        $this->gestion->eliminar($request->user(), $tarea, $v['motivo']);

        return back()->with('status', 'Tarea eliminada (se conserva en el historial y puede restaurarse).');
    }

    public function restore(Request $request, TareaTrabajo $tarea): RedirectResponse
    {
        $this->gestion->restaurar($request->user(), $tarea);

        return back()->with('status', 'Tarea restaurada.');
    }

    public function evidencia(TareaTrabajo $tarea): StreamedResponse
    {
        Gate::authorize('view', $tarea);
        abort_if($tarea->evidencia_ruta === null, 404);
        $extension = strtolower(pathinfo($tarea->evidencia_ruta, PATHINFO_EXTENSION));
        $mime = array_search($extension, ArchivosPrivados::EXTENSION_POR_MIME, true) ?: 'application/octet-stream';

        return ArchivosPrivados::descargar($tarea->evidencia_ruta, $tarea->evidencia_nombre ?? basename($tarea->evidencia_ruta), $mime);
    }
}
