<?php

namespace App\Http\Controllers\Mantenimiento;

use App\Actions\Mantenimiento\CambiarEstadoPlan;
use App\Actions\Mantenimiento\GuardarPlanMantenimiento;
use App\Actions\Mantenimiento\OmitirOcurrencia;
use App\Enums\EstadoOcurrencia;
use App\Enums\Periodicidad;
use App\Enums\UnidadTiempo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Mantenimiento\GuardarPlanSolicitud;
use App\Http\Requests\Mantenimiento\ListarPlanesSolicitud;
use App\Http\Requests\Mantenimiento\OmitirOcurrenciaSolicitud;
use App\Models\OcurrenciaMantenimiento;
use App\Models\PlanMantenimiento;
use App\Queries\Mantenimiento\HistorialPlan;
use App\Queries\Mantenimiento\ListadoPlanes;
use App\Queries\Mantenimiento\OpcionesPlan;
use App\Queries\Mantenimiento\VigenciaPlan;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** M6.1: administración de planes de mantenimiento preventivo. La lógica vive en acciones y consultas. */
class PlanMantenimientoController extends Controller
{
    public function index(ListarPlanesSolicitud $request, ListadoPlanes $listado): View
    {
        $filtros = $request->validated();

        return view('mantenimiento.planes.index', [
            'planes' => $listado->consulta($request->user(), $filtros)->paginate(15)->withQueryString(),
            'contadores' => $listado->contadores($request->user()),
            'filtros' => $filtros,
            ...$listado->opcionesFiltro($request->user()),
        ]);
    }

    public function create(Request $request, OpcionesPlan $opciones): View
    {
        Gate::authorize('create', PlanMantenimiento::class);
        $plan = (new PlanMantenimiento)->forceFill(['activo' => false, 'periodicidad' => Periodicidad::Tiempo, 'tiempo_unidad' => UnidadTiempo::Meses]);

        return view('mantenimiento.planes.formulario', ['plan' => $plan, ...$opciones->para($request->user())]);
    }

    public function store(GuardarPlanSolicitud $request, GuardarPlanMantenimiento $guardar): RedirectResponse
    {
        $plan = $guardar->ejecutar($request->user(), $request->validated());

        return redirect()->route('planes.show', $plan)->with('status', $plan->activo
            ? "Plan {$plan->codigo} registrado y activo. El programador generará sus órdenes en borrador cuando su configuración esté completa."
            : "Plan {$plan->codigo} registrado como inactivo.");
    }

    public function show(Request $request, PlanMantenimiento $plan, VigenciaPlan $vigencia, CalendarioPreventivo $calendario, HistorialPlan $historial): View
    {
        Gate::authorize('view', $plan);
        $plan->load(['proceso:id,codigo,nombre,area_id,activo', 'subarea:id,proceso_id,codigo,nombre,activo', 'activoIndividual:id,codigo,nombre,proceso_id,subarea_id,activo,estado_tecnico',
            'plantilla:id,codigo,activo', 'plantilla.versionActual', 'version.criterios', 'responsable:id,name,cargo,activo,rol', 'creadoPor:id,name', 'supervisor:id,name,cargo', 'ejecutor:id,name,cargo']);

        $impedimentos = $vigencia->impedimentos($plan);

        // M6.2: ocurrencias con su orden; el enlace a la orden solo se muestra si OperacionPolicy permite verla.
        $ocurrencias = $plan->ocurrencias()->with(['operacion:id,codigo,estado,area_id,proceso_id,supervisor_id', 'version:id,numero', 'revisadaPor:id,name'])
            ->orderByDesc('fecha_programada')->paginate(10, ['*'], 'ocurrencias');

        return view('mantenimiento.planes.show', [
            'plan' => $plan,
            'impedimentos' => $impedimentos,
            'faltantes' => $vigencia->faltantesGeneracion($plan),
            'ocurrencias' => $ocurrencias,
            'pendientes' => $plan->ocurrencias()->where('estado', EstadoOcurrencia::Vencida->value)->count(),
            // Con la próxima fecha ya vencida no se muestran fechas: serían mantenimientos retroactivos (D-08).
            'fechas' => isset($impedimentos['fecha_inicio']) ? [] : $calendario->fechasPrevistas($plan),
            'historial' => $request->user()->can('verHistorial', $plan) ? $historial->eventos($plan) : null,
        ]);
    }

    public function edit(Request $request, PlanMantenimiento $plan, OpcionesPlan $opciones): View
    {
        Gate::authorize('update', $plan);
        $plan->load(['plantilla.versionActual', 'version', 'supervisor:id,name', 'ejecutor:id,name']);

        return view('mantenimiento.planes.formulario', ['plan' => $plan, ...$opciones->para($request->user(), $plan)]);
    }

    public function update(GuardarPlanSolicitud $request, PlanMantenimiento $plan, GuardarPlanMantenimiento $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $request->validated(), $plan);

        return redirect()->route('planes.show', $plan)->with('status', 'Plan actualizado. Las órdenes existentes no se modifican.');
    }

    public function activar(Request $request, PlanMantenimiento $plan, CambiarEstadoPlan $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $plan, true);

        return redirect()->route('planes.show', $plan)->with('status', 'Plan activado. El programador generará sus órdenes en borrador dentro de la ventana de anticipación.');
    }

    /** M6.2: omitir con motivo una ocurrencia pendiente (vencida, bloqueada o fallida). */
    public function omitir(OmitirOcurrenciaSolicitud $request, PlanMantenimiento $plan, OcurrenciaMantenimiento $ocurrencia, OmitirOcurrencia $omitir): RedirectResponse
    {
        $omitir->ejecutar($request->user(), $plan, $ocurrencia, $request->validated('motivo'));

        return redirect()->route('planes.show', $plan)->with('status', 'Ocurrencia omitida con motivo. No se generó ninguna orden para esa fecha.');
    }

    public function desactivar(Request $request, PlanMantenimiento $plan, CambiarEstadoPlan $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $plan, false);

        return redirect()->route('planes.show', $plan)->with('status', 'Plan desactivado. Se conservan su configuración e historial.');
    }
}
