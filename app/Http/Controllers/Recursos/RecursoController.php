<?php

namespace App\Http\Controllers\Recursos;

use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CrearRecurso;
use App\Actions\Recursos\CrearReserva;
use App\Enums\CategoriaRecurso;
use App\Enums\EstadoActividad;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\Rol;
use App\Enums\TipoRecurso;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recursos\ActualizarRecursoSolicitud;
use App\Http\Requests\Recursos\GuardarRecursoSolicitud;
use App\Http\Requests\Recursos\ListarRecursosSolicitud;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\User;
use App\Queries\Recursos\HistorialAuditoriaRecurso;
use App\Queries\Recursos\ListadoRecursos;
use App\Queries\Recursos\OcupacionRecurso;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class RecursoController extends Controller
{
    public function index(ListarRecursosSolicitud $request, ListadoRecursos $listado): View
    {
        $actor = $request->user();
        $filtros = $request->filtros();

        return view('recursos.index', [
            'recursos' => $listado->paginar($actor, $filtros),
            'contadores' => $listado->contadores($actor),
            'filtros' => $filtros,
            'categorias' => CategoriaRecurso::cases(),
            'tipos' => TipoRecurso::cases(),
            'estados' => EstadoRecurso::cases(),
            'areas' => $listado->areasFiltrables($actor),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Recurso::class);

        return view('recursos.crear', $this->datosFormulario($request->user(), (new Recurso)->forceFill([
            'categoria' => CategoriaRecurso::Equipos,
            'tipo' => TipoRecurso::Individual,
            'estado' => EstadoRecurso::Disponible,
            'cantidad_total' => 1,
        ])));
    }

    public function store(GuardarRecursoSolicitud $request, CrearRecurso $crear): RedirectResponse
    {
        $recurso = $crear->ejecutar($request->user(), $request->datos());

        return redirect()->route('recursos.show', $recurso)->with('status', "Recurso {$recurso->codigo} registrado.");
    }

    public function show(Request $request, Recurso $recurso, OcupacionRecurso $ocupacion, HistorialAuditoriaRecurso $historial): View
    {
        Gate::authorize('view', $recurso);
        $actor = $request->user();
        $recurso->load(['area:id,codigo,nombre,activo', 'creadoPor:id,name']);

        $reservas = $recurso->reservas()->visiblePara($actor)
            ->with(['operacion:id,codigo,nombre,estado', 'actividad:id,codigo,nombre', 'creadoPor:id,name', 'activadaPor:id,name', 'liberadaPor:id,name', 'canceladaPor:id,name'])
            ->orderBy('inicio')->orderBy('id')->get();
        $puedeReservar = $actor->can('reservar', $recurso);
        // M5.2: quien custodia el recurso sin acceso a la orden (p. ej., proceso no asignado) ve solo el código
        // de la orden, sin nombre, actividad ni enlace. Una consulta para todas las reservas.
        $ordenesVisibles = Operacion::query()->visiblePara($actor)->whereKey($reservas->pluck('operacion_id')->unique())->pluck('id')->flip();

        return view('recursos.show', [
            'recurso' => $recurso,
            'ordenesVisibles' => $ordenesVisibles,
            'ocupadaAhora' => $ocupacion->actualPorRecurso([$recurso->id])[$recurso->id] ?? 0,
            'enUso' => $ocupacion->enUso($recurso->id),
            'vigentes' => $reservas->filter(fn ($r) => ! $r->estado->terminal())->values(),
            'historicas' => $reservas->filter(fn ($r) => $r->estado->terminal())->sortByDesc('updated_at')->values(),
            // Total de reservas pendientes del recurso (aunque no todas sean visibles para la cuenta).
            'pendientesTotales' => $recurso->reservas()->where('estado', EstadoReserva::Reservada->value)->count(),
            'operaciones' => $puedeReservar ? $this->operacionesReservables($recurso, $actor) : collect(),
            'puedeReservar' => $puedeReservar,
            'historial' => $actor->can('verHistorial', $recurso) ? $historial->recientes($recurso) : null,
        ]);
    }

    public function edit(Request $request, Recurso $recurso): View
    {
        Gate::authorize('update', $recurso);

        return view('recursos.editar', $this->datosFormulario($request->user(), $recurso->load('area:id,codigo,nombre')));
    }

    public function update(ActualizarRecursoSolicitud $request, Recurso $recurso, ActualizarRecurso $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $recurso, $request->datos());

        return redirect()->route('recursos.show', $recurso)->with('status', 'Recurso actualizado correctamente.');
    }

    private function datosFormulario(User $actor, Recurso $recurso): array
    {
        return [
            'recurso' => $recurso,
            'areas' => Area::query()->where('activo', true)
                ->when($actor->rolDefinido() !== Rol::Administrador, fn ($q) => $q->whereIn('id', $actor->idsAreasSupervisadas() ?: [0]))
                ->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'categorias' => CategoriaRecurso::cases(),
            'tipos' => TipoRecurso::cases(),
            'estados' => EstadoRecurso::cases(),
        ];
    }

    /** Operaciones del área custodio que admiten reservas, con sus actividades no terminales. */
    private function operacionesReservables(Recurso $recurso, User $actor): Collection
    {
        return Operacion::query()->where('area_id', $recurso->area_id)->conProcesoAlAlcance($actor)
            ->whereIn('estado', array_map(fn ($e) => $e->value, CrearReserva::ESTADOS_OPERACION))
            ->with(['actividades' => fn ($q) => $q->whereIn('estado', EstadoActividad::valoresNoTerminales())
                ->orderBy('codigo')->select(['id', 'codigo', 'nombre', 'operacion_id', 'fecha_inicio', 'fecha_limite'])])
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'estado', 'fecha_inicio', 'fecha_limite']);
    }
}
