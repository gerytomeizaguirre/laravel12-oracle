<?php

namespace App\Http\Controllers\Actividades;

use App\Actions\Actividades\ActualizarActividad;
use App\Actions\Actividades\ActualizarAvanceActividad;
use App\Actions\Actividades\CambiarEstadoActividad;
use App\Actions\Actividades\CrearActividad;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Actividades\ActualizarActividadSolicitud;
use App\Http\Requests\Actividades\ActualizarAvanceSolicitud;
use App\Http\Requests\Actividades\CambiarEstadoActividadSolicitud;
use App\Http\Requests\Actividades\GuardarActividadSolicitud;
use App\Http\Requests\Actividades\ListarActividadesSolicitud;
use App\Models\Actividad;
use App\Models\Operacion;
use App\Models\User;
use App\Queries\Actividades\HistorialAuditoriaActividad;
use App\Queries\Actividades\ListadoActividades;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ActividadController extends Controller
{
    public function index(ListarActividadesSolicitud $request, ListadoActividades $listado): View
    {
        $actor = $request->user();
        $filtros = $request->filtros();

        return view('actividades.index', [
            'actividades' => $listado->paginar($actor, $filtros),
            'contadores' => $listado->contadores($actor),
            'filtros' => $filtros,
            'estados' => EstadoActividad::cases(),
            'prioridades' => Prioridad::cases(),
            'operaciones' => $listado->operacionesFiltrables($actor),
            'areas' => $listado->areasFiltrables($actor),
            'responsables' => $listado->responsablesFiltrables($actor),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Actividad::class);
        $operaciones = $this->operacionesGestionables($request->user());
        $elegida = $operaciones->firstWhere('id', (int) $request->query('operacion'));

        return view('actividades.crear', [
            'actividad' => (new Actividad)->forceFill([
                'operacion_id' => $elegida?->id,
                'prioridad' => $elegida?->prioridad ?? Prioridad::Media,
                'fecha_inicio' => $elegida?->fecha_inicio?->format('Y-m-d'),
                'fecha_limite' => $elegida?->fecha_limite?->format('Y-m-d'),
            ]),
            'operaciones' => $operaciones,
            'responsables' => $this->operadores($operaciones->pluck('area_id')->unique()->all()),
            'prioridades' => Prioridad::cases(),
        ]);
    }

    public function store(GuardarActividadSolicitud $request, CrearActividad $crear): RedirectResponse
    {
        $actividad = $crear->ejecutar($request->user(), $request->operacionId(), $request->datos(), $request->tareas());

        return redirect()->route('actividades.show', $actividad)->with('status', "Actividad {$actividad->codigo} registrada y asignada.");
    }

    public function show(Request $request, Actividad $actividad, HistorialAuditoriaActividad $historial, CambiarEstadoActividad $estados): View
    {
        Gate::authorize('view', $actividad);
        $actor = $request->user();
        $actividad->load([
            'operacion:id,codigo,nombre,objetivo,estado,prioridad,area_id,supervisor_id,fecha_inicio,fecha_limite',
            'operacion.area:id,codigo,nombre', 'operacion.supervisor:id,name',
            'responsable:id,name,cargo,activo', 'creadoPor:id,name',
        ]);

        return view('actividades.show', [
            'actividad' => $actividad,
            'tareas' => $actividad->tareas()->with('cerradaPor:id,name')->orderBy('orden')->orderBy('id')->get(),
            'transiciones' => $actividad->transiciones()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            'reprogramaciones' => $actividad->reprogramaciones()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            'notas' => $actividad->notas()->with('usuario:id,name,rol')->latest('created_at')->latest('id')->get(),
            'evidencias' => $actividad->evidencias()->with('usuario:id,name')->latest('created_at')->latest('id')->get(),
            // Explicaciones junto a los botones; las acciones vuelven a comprobarlas con bloqueo.
            'impedimentosInicio' => $actor->can('iniciar', $actividad) ? $estados->impedimentosParaIniciar($actividad) : [],
            'impedimentosCierre' => $actor->can('completar', $actividad) ? $estados->impedimentosParaCompletar($actividad) : [],
            'historial' => $actor->can('verHistorial', $actividad) ? $historial->recientes($actividad) : null,
        ]);
    }

    public function edit(Actividad $actividad): View
    {
        Gate::authorize('update', $actividad);

        return view('actividades.editar', [
            'actividad' => $actividad->load('operacion.area:id,codigo,nombre'),
            'operaciones' => collect([$actividad->operacion]),
            'responsables' => $this->operadores([(int) $actividad->operacion->area_id]),
            'prioridades' => Prioridad::cases(),
        ]);
    }

    public function update(ActualizarActividadSolicitud $request, Actividad $actividad, ActualizarActividad $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $actividad, $request->datos(), $request->motivoReprogramacion());

        return redirect()->route('actividades.show', $actividad)->with('status', 'Actividad actualizada correctamente.');
    }

    public function cambiarEstado(CambiarEstadoActividadSolicitud $request, Actividad $actividad, CambiarEstadoActividad $cambiar): RedirectResponse
    {
        $actividad = $cambiar->ejecutar($request->user(), $actividad, $request->destino(), $request->motivo());

        return redirect()->route('actividades.show', $actividad)
            ->with('status', "La actividad {$actividad->codigo} ahora está «{$actividad->estado->etiqueta()}».");
    }

    public function avance(ActualizarAvanceSolicitud $request, Actividad $actividad, ActualizarAvanceActividad $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $actividad, $request->avance());

        return redirect()->route('actividades.show', $actividad)->with('status', 'Avance registrado: '.$request->avance().' %.');
    }

    /** Operaciones en las que la cuenta puede registrar actividades (no terminales ni en revisión). */
    private function operacionesGestionables(User $actor): Collection
    {
        return Operacion::query()
            ->whereIn('estado', [EstadoOperacion::Borrador->value, EstadoOperacion::Planificada->value, EstadoOperacion::EnEjecucion->value])
            ->when($actor->rolDefinido() !== Rol::Administrador, fn ($q) => $q->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0]))
            ->with('area:id,codigo,nombre')
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id', 'estado', 'prioridad', 'fecha_inicio', 'fecha_limite']);
    }

    /** Operadores activos de las áreas indicadas (el formulario los filtra por el área de la operación). */
    private function operadores(array $areas): Collection
    {
        return User::query()->where('rol', Rol::Operador->value)->where('activo', true)
            ->whereIn('area_id', $areas ?: [0])->orderBy('name')->get(['id', 'name', 'cargo', 'area_id']);
    }
}
