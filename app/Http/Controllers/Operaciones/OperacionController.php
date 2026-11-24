<?php

namespace App\Http\Controllers\Operaciones;

use App\Actions\Operaciones\ActualizarOperacion;
use App\Actions\Operaciones\CambiarEstadoOperacion;
use App\Actions\Operaciones\CrearOperacion;
use App\Actions\Operaciones\VerificarCierreOperacion;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Operaciones\ActualizarOperacionSolicitud;
use App\Http\Requests\Operaciones\CambiarEstadoOperacionSolicitud;
use App\Http\Requests\Operaciones\GuardarOperacionSolicitud;
use App\Http\Requests\Operaciones\ListarOperacionesSolicitud;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Operaciones\HistorialAuditoriaOperacion;
use App\Queries\Operaciones\ListadoOperaciones;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class OperacionController extends Controller
{
    public function index(ListarOperacionesSolicitud $request, ListadoOperaciones $listado): View
    {
        $actor = $request->user();
        $filtros = $request->filtros();

        return view('operaciones.index', [
            'operaciones' => $listado->paginar($actor, $filtros),
            'contadores' => $listado->contadores($actor),
            'filtros' => $filtros,
            'estados' => EstadoOperacion::cases(),
            'prioridades' => Prioridad::cases(),
            'areas' => $listado->areasFiltrables($actor),
            'supervisores' => $listado->supervisoresFiltrables($actor),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Operacion::class);
        $actor = $request->user();

        return view('operaciones.crear', [
            'operacion' => (new Operacion)->forceFill([
                'prioridad' => Prioridad::Media,
                'supervisor_id' => $actor->rolDefinido() === Rol::Supervisor ? $actor->id : null,
            ]),
            'areas' => $this->areasGestionables($actor),
            'supervisores' => $this->supervisoresConAreas(),
            'prioridades' => Prioridad::cases(),
        ]);
    }

    public function store(GuardarOperacionSolicitud $request, CrearOperacion $crear): RedirectResponse
    {
        $operacion = $crear->ejecutar($request->user(), $request->datos(), $request->planificar());

        return redirect()->route('operaciones.show', $operacion)->with('status', $request->planificar()
            ? "Operación {$operacion->codigo} registrada y planificada."
            : "Operación {$operacion->codigo} guardada como borrador.");
    }

    public function show(Request $request, Operacion $operacion, HistorialAuditoriaOperacion $historial, VerificarCierreOperacion $cierre): View
    {
        Gate::authorize('view', $operacion);
        $actor = $request->user();
        $operacion->load(['area:id,codigo,nombre,activo', 'supervisor:id,name,cargo,activo', 'creadoPor:id,name']);

        return view('operaciones.show', [
            'operacion' => $operacion,
            // Avance sobre todas las actividades; la lista muestra solo las que la cuenta puede consultar.
            'avance' => $operacion->avance(),
            'actividadesVigentes' => $operacion->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)->count(),
            'actividades' => $operacion->actividades()->visiblePara($actor)->conAvance()
                ->with('responsable:id,name')->orderBy('fecha_inicio')->orderBy('id')
                ->get(['id', 'codigo', 'operacion_id', 'nombre', 'responsable_id', 'prioridad', 'estado', 'avance_manual', 'fecha_inicio', 'fecha_limite']),
            // Motivos que impiden finalizar, para explicarlos junto al botón (la acción vuelve a comprobarlos).
            // Reservas de recursos visibles para la cuenta (M5); se gestionan desde el detalle del recurso.
            'reservas' => $operacion->reservas()->visiblePara($actor)
                ->with(['recurso:id,codigo,nombre,tipo,unidad,area_id', 'actividad:id,codigo'])
                ->orderByRaw('case when estado in (?, ?) then 0 else 1 end', [EstadoReserva::EnUso->value, EstadoReserva::Reservada->value])
                ->orderBy('inicio')->orderBy('id')->get(),
            'bloqueosCierre' => $operacion->estado === EstadoOperacion::EnRevision ? $cierre->incumplimientos($operacion) : [],
            'transiciones' => $operacion->transiciones()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            'reprogramaciones' => $operacion->reprogramaciones()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            'historial' => $actor->can('verHistorial', $operacion) ? $historial->recientes($operacion) : null,
        ]);
    }

    public function edit(Request $request, Operacion $operacion): View
    {
        Gate::authorize('update', $operacion);
        $actor = $request->user();
        $borrador = $operacion->estado === EstadoOperacion::Borrador;

        return view('operaciones.editar', [
            'operacion' => $operacion,
            // Fuera de borrador el área es fija: solo se ofrecen supervisores de esa área.
            'areas' => $borrador ? $this->areasGestionables($actor) : collect([$operacion->area]),
            'supervisores' => $this->supervisoresConAreas($borrador ? null : (int) $operacion->area_id),
            'prioridades' => Prioridad::cases(),
        ]);
    }

    public function update(ActualizarOperacionSolicitud $request, Operacion $operacion, ActualizarOperacion $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $operacion, $request->datos(), $request->motivoReprogramacion());

        return redirect()->route('operaciones.show', $operacion)->with('status', 'Operación actualizada correctamente.');
    }

    public function cambiarEstado(CambiarEstadoOperacionSolicitud $request, Operacion $operacion, CambiarEstadoOperacion $cambiar): RedirectResponse
    {
        $operacion = $cambiar->ejecutar($request->user(), $operacion, $request->destino(), $request->motivo());

        return redirect()->route('operaciones.show', $operacion)
            ->with('status', "La operación {$operacion->codigo} ahora está «{$operacion->estado->etiqueta()}».");
    }

    /** Áreas activas en las que la cuenta puede crear o mover operaciones. */
    private function areasGestionables(User $actor): Collection
    {
        return Area::query()->where('activo', true)
            ->when($actor->rolDefinido() !== Rol::Administrador, fn ($q) => $q->whereIn('id', $actor->idsAreasSupervisadas() ?: [0]))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }

    /** Supervisores activos con las áreas activas que tienen a cargo (para filtrar en el formulario). */
    private function supervisoresConAreas(?int $area = null): Collection
    {
        return User::query()->where('rol', Rol::Supervisor->value)->where('activo', true)
            ->whereHas('areasSupervisadas', fn ($q) => $q->where('areas.activo', true)->when($area, fn ($q) => $q->whereKey($area)))
            ->with(['areasSupervisadas' => fn ($q) => $q->where('areas.activo', true)->select('areas.id')])
            ->orderBy('name')->get(['id', 'name', 'cargo']);
    }
}
