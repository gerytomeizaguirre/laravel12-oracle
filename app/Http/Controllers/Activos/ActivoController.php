<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarActivo;
use App\Enums\EstadoInfraestructura;
use App\Enums\EstadoTecnico;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\GuardarActivoSolicitud;
use App\Http\Requests\Activos\ListarActivosSolicitud;
use App\Models\Activo;
use App\Models\DocumentoActivo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Queries\Activos\CoberturaPreventiva;
use App\Queries\Activos\ListadoActivos;
use App\Queries\Activos\OpcionesActivo;
use App\Queries\Mantenimiento\HistorialTecnicoActivo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class ActivoController extends Controller
{
    /** Infraestructuras elegibles: las vigentes y, al editar, la actual aunque esté dada de baja. */
    private function infraestructuras(Request $request, ?int $actual = null)
    {
        return InfraestructuraCritica::query()->visiblePara($request->user())->with('area:id,nombre')
            ->where(fn ($q) => $q->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->when($actual, fn ($w) => $w->orWhere('id', $actual)))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id', 'subarea_id', 'ubicacion', 'criticidad']);
    }

    public function index(ListarActivosSolicitud $request, ListadoActivos $listado): View
    {
        $filtros = $request->validated();

        $activos = $listado->consulta($request->user(), $filtros)->paginate(15)->withQueryString();

        return view('activos.index', [
            'activos' => $activos,
            'sinPlan' => CoberturaPreventiva::idsSinPlan($activos->getCollection()->pluck('id')->map(fn ($id) => (int) $id)->all()),
            'contadores' => $listado->contadores($request->user()),
            'filtros' => $filtros,
            ...$listado->opcionesFiltro($request->user()),
        ]);
    }

    public function create(Request $request, OpcionesActivo $opciones): View
    {
        Gate::authorize('create', Activo::class);

        $infraestructuras = $this->infraestructuras($request);
        $preseleccion = $infraestructuras->firstWhere('id', (int) $request->query('infraestructura'));

        return view('activos.formulario', [
            'activo' => (new Activo)->forceFill(['activo' => true, 'estado_tecnico' => EstadoTecnico::Operativo,
                'infraestructura_id' => $preseleccion?->id, 'ubicacion' => $preseleccion?->ubicacion]),
            ...$opciones->consultar($request->user()),
            'infraestructuras' => $infraestructuras,
        ]);
    }

    public function store(GuardarActivoSolicitud $request, GuardarActivo $guardar): RedirectResponse
    {
        $activo = $guardar->ejecutar($request->user(), $request->validated());

        return redirect()->route('activos.show', $activo)->with('status', 'Activo registrado.');
    }

    public function show(Request $request, Activo $activo, ListadoActivos $listado, HistorialTecnicoActivo $tecnico): View
    {
        Gate::authorize('view', $activo);
        $activo->load(['tipo:id,codigo,nombre,activo', 'proceso:id,codigo,nombre,activo,area_id', 'proceso.area:id,nombre', 'subarea:id,proceso_id,codigo,nombre,activo',
            'responsable:id,name,activo', 'infraestructura.area', 'infraestructura.subarea']);

        return view('activos.show', [
            'activo' => $activo,
            'mantenimientos' => Mantenimiento::query()->where('activo_id', $activo->id)->visiblePara($request->user())
                ->with('responsable:id,name')->withCount('tareas')->orderByDesc('fecha_programada')->get(),
            // M6.3: historial técnico con las órdenes, evidencias y planes que la cuenta puede consultar.
            'tecnico' => $tecnico->consultar($activo, $request->user()),
            // Documentos del activo y cobertura preventiva.
            'documentos' => DocumentoActivo::query()->vigentes()->where('activo_id', $activo->id)->with('subidoPor:id,name')->orderBy('tipo')->orderBy('titulo')->get(),
            'puedeGestionarDocumentos' => $request->user()->can('gestionarDocumentos', $activo),
            'sinPlan' => CoberturaPreventiva::idsSinPlan([(int) $activo->id]) !== [],
            'historial' => $request->user()->can('verHistorial', $activo) ? $listado->historial($activo) : null,
            // Fase 2: tickets del activo con el mismo alcance de la bandeja de tickets.
            'tickets' => $request->user()->can('viewAny', Ticket::class)
                ? Ticket::query()->where('activo_id', $activo->id)->visiblePara($request->user())
                    ->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get(['id', 'codigo', 'titulo', 'tipo', 'estado', 'created_at'])
                : collect(),
        ]);
    }

    public function edit(Request $request, Activo $activo, OpcionesActivo $opciones): View
    {
        Gate::authorize('update', $activo);

        return view('activos.formulario', ['activo' => $activo, ...$opciones->consultar($request->user(), $activo),
            'infraestructuras' => $this->infraestructuras($request, $activo->infraestructura_id)]);
    }

    public function update(GuardarActivoSolicitud $request, Activo $activo, GuardarActivo $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $request->validated(), $activo);

        return redirect()->route('activos.show', $activo)->with('status', 'Ficha del activo actualizada.');
    }

    public function activar(Request $request, Activo $activo, CambiarHabilitacion $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $activo, true);

        return back()->with('status', 'Activo habilitado de nuevo en el catálogo.');
    }

    public function desactivar(Request $request, Activo $activo, CambiarHabilitacion $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $activo, false);

        return back()->with('status', 'Activo desactivado. Se conservan su ficha, relaciones e historial.');
    }
}
