<?php

namespace App\Http\Controllers\Proyectos;

use App\Actions\Mantenimientos\GestionTareasTrabajo;
use App\Actions\Presupuestos\GestionPresupuestoAnual;
use App\Actions\Proyectos\CrearInfraestructuraDesdeProyecto;
use App\Enums\Criticidad;
use App\Enums\TipoMovimientoPresupuesto;
use App\Http\Controllers\Controller;
use App\Models\EventoMantenimiento;
use App\Models\MovimientoPresupuesto;
use App\Models\ObraProyecto;
use App\Models\PresupuestoAnual;
use App\Models\Proyecto;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Proyectos\EjecucionTareaProyecto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Proyecto como construcción de nueva infraestructura: ubicación prevista, tareas, relación con el presupuesto del área
 * e infraestructura resultante. La ficha M8 del proyecto (modalidad, cronograma, contratos) se conserva intacta.
 */
class ObraProyectoController extends Controller
{
    public function show(Request $request, Proyecto $proyecto, EjecucionTareaProyecto $ejecucion): View
    {
        Gate::authorize('view', $proyecto);
        $proyecto->load(['operacion.area:id,nombre', 'operacion.proceso:id,codigo,nombre', 'operacion.supervisor:id,name', 'coordinador:id,name']);
        $areaId = $proyecto->operacion?->area_id;
        $obra = ObraProyecto::query()->with('infraestructura')->where('proyecto_id', $proyecto->id)->first();
        $fecha = $proyecto->operacion?->fecha_inicio ?? now();
        $presupuesto = PresupuestoAnual::query()->with(['asignaciones', 'movimientos', 'moneda'])->where('anio', (int) date('Y', strtotime((string) $fecha)))->first();

        // Todas son del mismo proyecto (con su orden ya cargada): sin consultas por tarea en Policies, vínculo ni motivos.
        $tareas = TareaTrabajo::withTrashed()->where('proyecto_id', $proyecto->id)->with(['responsable:id,name', ...EjecucionTareaProyecto::relaciones()])
            ->orderBy('fecha_prevista')->get()->each(fn (TareaTrabajo $t) => $t->setRelation('proyecto', $proyecto));

        return view('obra-proyecto.show', [
            'proyecto' => $proyecto,
            'tareas' => $tareas,
            'motivosEjecucion' => $ejecucion->motivos($tareas),
            'movimientos' => MovimientoPresupuesto::query()->where('proyecto_id', $proyecto->id)->with('moneda')->orderBy('fecha')->get(),
            'presupuesto' => $presupuesto,
            'balance' => $presupuesto && $areaId ? $presupuesto->balanceArea((int) $areaId) : null,
            'obra' => $obra,
            'infraestructura' => $obra?->infraestructura,
            'eventos' => EventoMantenimiento::query()->where('proyecto_id', $proyecto->id)->with('usuario:id,name')->orderByDesc('id')->limit(30)->get(),
            'responsables' => User::query()->where('activo', true)
                ->when($proyecto->operacion?->proceso_id, fn ($q, $p) => $q->whereHas('procesos', fn ($w) => $w->where('procesos.id', $p)->where('proceso_usuario.activo', true)))
                ->orderBy('name')->get(['id', 'name', 'rol']),
            'tiposMovimiento' => TipoMovimientoPresupuesto::operativos(),
        ]);
    }

    public function ubicacion(Request $request, Proyecto $proyecto, CrearInfraestructuraDesdeProyecto $accion): RedirectResponse
    {
        $v = $request->validateWithBag('ubicacion', ['ubicacion_prevista' => ['nullable', 'string', 'max:200']]);
        $accion->guardarUbicacion($request->user(), $proyecto, $v['ubicacion_prevista'] ?? null);

        return back()->with('status', 'Ubicación prevista guardada.');
    }

    public function tarea(Request $request, Proyecto $proyecto, GestionTareasTrabajo $tareas): RedirectResponse
    {
        $v = $request->validateWithBag('tarea', [
            'descripcion' => ['required', 'string', 'max:255'], 'responsable_id' => ['required', 'integer', 'min:1'],
            'fecha_prevista' => ['required', 'date_format:Y-m-d'],
        ]);
        $tareas->crearEnProyecto($request->user(), $proyecto, $v);

        return back()->with('status', 'Tarea del proyecto creada.');
    }

    public function movimiento(Request $request, Proyecto $proyecto, GestionPresupuestoAnual $presupuesto): RedirectResponse
    {
        $v = $request->validateWithBag('movimiento', [
            'tipo' => ['required', Rule::in(array_map(fn ($t) => $t->value, TipoMovimientoPresupuesto::operativos()))],
            'descripcion' => ['required', 'string', 'max:255'], 'fecha' => ['required', 'date_format:Y-m-d'],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:9999999999999'], 'compromiso_origen_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $presupuesto->registrarMovimiento($request->user(), $proyecto, $v);

        return back()->with('status', 'Movimiento registrado en el presupuesto del área.');
    }

    public function infraestructura(Request $request, Proyecto $proyecto, CrearInfraestructuraDesdeProyecto $accion): RedirectResponse
    {
        $request->merge(['codigo' => mb_strtoupper(trim((string) $request->input('codigo')))]);
        $v = $request->validateWithBag('infraestructura', [
            'codigo' => ['required', 'string', 'min:2', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/'],
            'nombre' => ['required', 'string', 'max:150'], 'criticidad' => ['required', Rule::enum(Criticidad::class)],
        ]);
        $infra = $accion->ejecutar($request->user(), $proyecto, $v);

        return redirect()->route('infraestructuras.show', $infra)->with('status', 'Infraestructura registrada a partir del proyecto '.$proyecto->codigo.'.');
    }
}
