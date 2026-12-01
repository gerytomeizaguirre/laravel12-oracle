<?php

namespace App\Http\Controllers\Recursos;

use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CrearRecurso;
use App\Actions\Recursos\CrearReserva;
use App\Actions\Recursos\InactivarRecurso;
use App\Enums\CategoriaRecurso;
use App\Enums\EstadoActividad;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\Rol;
use App\Enums\TipoRecurso;
use App\Http\Controllers\Controller;
use App\Http\Requests\Recursos\ActualizarRecursoSolicitud;
use App\Http\Requests\Recursos\GuardarRecursoSolicitud;
use App\Http\Requests\Recursos\InactivarRecursoSolicitud;
use App\Http\Requests\Recursos\ListarRecursosSolicitud;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Recursos\DisponibilidadRecurso;
use App\Queries\Recursos\HistorialAuditoriaRecurso;
use App\Queries\Recursos\ListadoRecursos;
use App\Queries\Recursos\OcupacionRecurso;
use App\Queries\Recursos\ResponsablesReserva;
use App\Queries\Recursos\SeguimientoReservas;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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
            'procesos' => $listado->procesosFiltrables($actor),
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

    public function show(Request $request, Recurso $recurso, OcupacionRecurso $ocupacion, HistorialAuditoriaRecurso $historial,
        DisponibilidadRecurso $disponibilidad, SeguimientoReservas $seguimiento, ResponsablesReserva $responsables): View
    {
        Gate::authorize('view', $recurso);
        $actor = $request->user();
        $recurso->load(['area:id,codigo,nombre,activo', 'creadoPor:id,name', 'inactivadoPor:id,name', 'proceso:id,codigo,nombre,activo',
            'subarea:id,proceso_id,codigo,nombre,activo', 'activo:id,codigo,nombre,proceso_id,subarea_id,estado_tecnico,activo']);

        $reservas = $recurso->reservas()->visiblePara($actor)
            ->with(['operacion:id,codigo,nombre,estado,supervisor_id,proceso_id', 'actividad:id,codigo,nombre', 'creadoPor:id,name', 'activadaPor:id,name', 'liberadaPor:id,name', 'canceladaPor:id,name',
                // M9.3: historial físico (solo de reservas visibles para la cuenta).
                'movimientos.actor:id,name', 'movimientos.responsable:id,name'])
            ->orderBy('inicio')->orderBy('id')->get();
        $puedeReservar = $actor->can('reservar', $recurso);
        // M5.2: quien custodia el recurso sin acceso a la orden (p. ej., proceso no asignado) ve solo el código
        // de la orden, sin nombre, actividad ni enlace. Una consulta para todas las reservas.
        $ordenesVisibles = Operacion::query()->visiblePara($actor)->whereKey($reservas->pluck('operacion_id')->unique())->pluck('id')->flip();

        $consultaDisponibilidad = null;
        $errorDisponibilidad = null;
        $valoresConsulta = ['desde' => '', 'hasta' => '', 'cantidad_consulta' => 1];
        if ($actor->rolDefinido() !== Rol::Auditor && $request->hasAny(['desde', 'hasta', 'cantidad_consulta'])) {
            $validador = Validator::make($request->query(), [
                'desde' => ['required', 'date_format:Y-m-d\\TH:i'],
                'hasta' => ['required', 'date_format:Y-m-d\\TH:i', 'after:desde'],
                'cantidad_consulta' => ['required', 'integer', 'min:1', 'max:1000000'],
            ]);
            if ($validador->fails()) {
                $errorDisponibilidad = 'Indica un período válido y una cantidad entera positiva.';
            } else {
                $valores = $validador->validated();
                $valoresConsulta = $valores;
                $desde = CarbonImmutable::createFromFormat('!Y-m-d\\TH:i', $valores['desde'], Operacion::ZONA)->utc();
                $hasta = CarbonImmutable::createFromFormat('!Y-m-d\\TH:i', $valores['hasta'], Operacion::ZONA)->utc();
                $consultaDisponibilidad = $disponibilidad->consultar($recurso, $desde, $hasta, (int) $valores['cantidad_consulta']);
            }
        }

        // M9.3: personas seleccionables en los formularios de entrega y devolución (la acción las revalida).
        $gestionaRecurso = $actor->can('gestiona', $recurso);
        $receptores = $gestionaRecurso ? $reservas->filter(fn ($r) => $r->estado === EstadoReserva::Reservada)
            ->mapWithKeys(fn ($r) => [$r->id => $responsables->receptores($r)]) : collect();
        $devolutores = $gestionaRecurso ? $reservas->filter(fn ($r) => $r->estado === EstadoReserva::EnUso)
            ->mapWithKeys(fn ($r) => [$r->id => $responsables->quienesDevuelven($r)]) : collect();

        return view('recursos.show', [
            'recurso' => $recurso,
            'seguimiento' => $seguimiento->resumen($reservas),
            'receptores' => $receptores,
            'devolutores' => $devolutores,
            'tokenMovimiento' => fn () => (string) Str::uuid(),
            'consultaDisponibilidad' => $consultaDisponibilidad,
            'errorDisponibilidad' => $errorDisponibilidad,
            'valoresConsulta' => $valoresConsulta,
            'tokenReserva' => (string) Str::uuid(),
            'ordenesVisibles' => $ordenesVisibles,
            'ocupadaAhora' => $actor->rolDefinido() === Rol::Auditor ? null : ($ocupacion->actualPorRecurso([$recurso->id])[$recurso->id] ?? 0),
            'enUso' => $actor->rolDefinido() === Rol::Auditor ? null : $ocupacion->enUso($recurso->id),
            'vigentes' => $reservas->filter(fn ($r) => ! $r->estado->terminal())->values(),
            'historicas' => $reservas->filter(fn ($r) => $r->estado->terminal())->sortByDesc('updated_at')->values(),
            // Total de reservas pendientes del recurso (aunque no todas sean visibles para la cuenta).
            'pendientesTotales' => $actor->rolDefinido() === Rol::Auditor ? null : $recurso->reservas()->where('estado', EstadoReserva::Reservada->value)->count(),
            'operaciones' => $puedeReservar ? $this->operacionesReservables($recurso, $actor) : collect(),
            'puedeReservar' => $puedeReservar,
            // M9.1: el enlace a la ficha M3 se muestra solo a quien puede consultar el activo.
            'activoVisible' => $recurso->activo !== null && $actor->can('view', $recurso->activo),
            'historial' => $actor->can('verHistorial', $recurso) ? $historial->recientes($recurso, 20, $actor) : null,
        ]);
    }

    public function edit(Request $request, Recurso $recurso): View
    {
        Gate::authorize('update', $recurso);

        return view('recursos.editar', $this->datosFormulario($request->user(), $recurso->load(['area:id,codigo,nombre', 'activo:id,codigo,nombre'])));
    }

    public function update(ActualizarRecursoSolicitud $request, Recurso $recurso, ActualizarRecurso $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $recurso, $request->datos());

        return redirect()->route('recursos.show', $recurso)->with('status', 'Recurso actualizado correctamente.');
    }

    public function inactivar(InactivarRecursoSolicitud $request, Recurso $recurso, InactivarRecurso $inactivar): RedirectResponse
    {
        $inactivar->ejecutar($request->user(), $recurso, (int) $request->validated('version'), $request->validated('motivo'));

        return redirect()->route('recursos.show', $recurso)->with('status', "Recurso {$recurso->codigo} inactivado. Conserva su historial y no admite reservas nuevas.");
    }

    /**
     * M9.1 (UX-43): opciones dinámicas filtradas por permisos. Procesos seleccionables con área entre las
     * custodiables; subáreas y activos habilitados de esos procesos (activos aún no representados por otro
     * recurso). Al editar se conservan los valores actuales aunque se hayan inactivado después.
     */
    private function datosFormulario(User $actor, Recurso $recurso): array
    {
        $areas = Area::query()->where('activo', true)
            ->when($actor->rolDefinido() !== Rol::Administrador, fn ($q) => $q->whereIn('id', $actor->idsAreasSupervisadas() ?: [0]))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
        $procesos = Proceso::query()->where(fn ($q) => $q->seleccionablesPara($actor)->whereIn('area_id', $areas->pluck('id')))
            ->when($recurso->proceso_id, fn ($q, $id) => $q->orWhere('id', $id))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id', 'activo']);
        $idsProcesos = $procesos->pluck('id');

        return [
            'recurso' => $recurso,
            'areas' => $areas,
            'procesos' => $procesos,
            'subareas' => Subarea::query()->whereIn('proceso_id', $idsProcesos)
                ->where(fn ($q) => $q->where('activo', true)->when($recurso->subarea_id, fn ($q, $id) => $q->orWhere('id', $id)))
                ->orderBy('codigo')->get(['id', 'proceso_id', 'codigo', 'nombre', 'activo']),
            'activos' => Activo::query()->whereIn('proceso_id', $idsProcesos)
                ->where(fn ($q) => $q->where('activo', true)
                    ->whereNotIn('id', Recurso::query()->whereNotNull('activo_id')->select('activo_id'))
                    ->when($recurso->activo_id, fn ($q, $id) => $q->orWhere('id', $id)))
                ->orderBy('codigo')->get(['id', 'proceso_id', 'subarea_id', 'codigo', 'nombre', 'activo']),
            'categorias' => CategoriaRecurso::cases(),
            'tipos' => TipoRecurso::cases(),
            'estados' => EstadoRecurso::editables(),
            'tokenEnvio' => (string) Str::uuid(),
        ];
    }

    /** Operaciones del área custodio que admiten reservas, con sus actividades no terminales. */
    private function operacionesReservables(Recurso $recurso, User $actor): Collection
    {
        return Operacion::query()->where('area_id', $recurso->area_id)->conProcesoAlAlcance($actor)
            ->when($recurso->proceso_id !== null, fn ($q) => $q->where('proceso_id', $recurso->proceso_id))
            ->whereIn('estado', array_map(fn ($e) => $e->value, CrearReserva::ESTADOS_OPERACION))
            ->with(['actividades' => fn ($q) => $q->whereIn('estado', EstadoActividad::valoresNoTerminales())
                ->orderBy('codigo')->select(['id', 'codigo', 'nombre', 'operacion_id', 'fecha_inicio', 'fecha_limite'])])
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'estado', 'fecha_inicio', 'fecha_limite']);
    }
}
