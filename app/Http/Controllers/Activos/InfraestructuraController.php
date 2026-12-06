<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\GestionInfraestructuras;
use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\GuardarInfraestructuraSolicitud;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Subarea;
use App\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Infraestructura crítica: Área → Subárea → Infraestructura → Activos. Integrada en la opción «Activos». */
class InfraestructuraController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', InfraestructuraCritica::class);
        $buscar = trim((string) $request->query('buscar', ''));

        return view('infraestructuras.index', [
            'infraestructuras' => InfraestructuraCritica::query()->visiblePara($request->user())
                ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w->where('codigo', 'like', '%'.$buscar.'%')->orWhere('nombre', 'like', '%'.$buscar.'%')))
                ->with(['area:id,nombre', 'subarea:id,nombre'])->withCount('activos')->orderBy('codigo')->paginate(20)->withQueryString(),
            'buscar' => $buscar,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', InfraestructuraCritica::class);
        // Desde la ficha de un área se precarga esa área (solo si está activa).
        $opciones = $this->opciones();
        $area = $opciones['areas']->firstWhere('id', (int) $request->query('area'));

        return view('infraestructuras.formulario', ['infraestructura' => (new InfraestructuraCritica)->forceFill([
            'estado' => EstadoInfraestructura::Operativa, 'area_id' => $area?->id]), ...$opciones]);
    }

    public function store(GuardarInfraestructuraSolicitud $request): RedirectResponse
    {
        Gate::authorize('create', InfraestructuraCritica::class);
        $infra = DB::transaction(function () use ($request) {
            $infra = new InfraestructuraCritica;
            $this->llenar($infra, $request->validated())->forceFill(['codigo' => $request->validated('codigo'), 'creado_por_id' => $request->user()->id])->save();

            return $infra;
        });

        return redirect()->route('infraestructuras.show', $infra)->with('status', 'Infraestructura registrada. Ahora puedes registrar sus activos.');
    }

    public function show(Request $request, InfraestructuraCritica $infraestructura): View
    {
        Gate::authorize('view', $infraestructura);
        $actor = $request->user();
        $infraestructura->load(['area:id,nombre', 'subarea:id,nombre', 'supervisor:id,name', 'operadores:id,name,infraestructura_base_id']);
        $activos = $infraestructura->activos()->visiblePara($actor)->with(['tipo:id,nombre', 'proceso:id,codigo,nombre'])->orderBy('codigo')->get();

        return view('infraestructuras.show', [
            'infraestructura' => $infraestructura,
            'activos' => $activos,
            'mantenimientos' => Mantenimiento::query()->whereIn('activo_id', $activos->pluck('id'))->visiblePara($actor)
                ->with(['activo:id,codigo,nombre', 'responsable:id,name'])->orderByDesc('fecha_programada')->limit(15)->get(),
            'fallas' => Ticket::query()->where('infraestructura_id', $infraestructura->id)->visiblePara($actor)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(15)->get(['id', 'codigo', 'titulo', 'estado', 'created_at']),
        ]);
    }

    public function edit(InfraestructuraCritica $infraestructura): View
    {
        Gate::authorize('update', $infraestructura);

        return view('infraestructuras.formulario', ['infraestructura' => $infraestructura, ...$this->opciones()]);
    }

    public function update(GuardarInfraestructuraSolicitud $request, InfraestructuraCritica $infraestructura): RedirectResponse
    {
        Gate::authorize('update', $infraestructura);
        DB::transaction(function () use ($request, $infraestructura) {
            $actual = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructura->id);
            $v = $request->validated();
            // El área no cambia si ya contiene activos (rompería la coherencia Área → Infraestructura → Activo).
            if ((int) $v['area_id'] !== (int) $actual->area_id && $actual->activos()->exists()) {
                throw ValidationException::withMessages(['area_id' => 'No se cambia el área de una infraestructura que ya contiene activos.']);
            }
            if (($v['subarea_id'] ?? null) !== null ? (int) $v['subarea_id'] !== (int) $actual->subarea_id : $actual->subarea_id !== null) {
                if ($actual->activos()->exists()) {
                    throw ValidationException::withMessages(['subarea_id' => 'No se cambia la subárea de una infraestructura que ya contiene activos.']);
                }
            }
            $this->llenar($actual, $v)->save();
        });

        return redirect()->route('infraestructuras.show', $infraestructura)->with('status', 'Infraestructura actualizada.');
    }

    public function darDeBaja(Request $request, InfraestructuraCritica $infraestructura, GestionInfraestructuras $gestion): RedirectResponse
    {
        Gate::authorize('darDeBaja', $infraestructura);
        $v = $request->validateWithBag('baja', ['motivo' => ['required', 'string', 'min:10', 'max:500'], 'confirmacion' => ['accepted']],
            ['motivo.min' => 'Explica el motivo de la baja con al menos 10 caracteres.', 'confirmacion.accepted' => 'Confirma que deseas dar de baja la infraestructura.']);
        try {
            $gestion->darDeBaja($request->user(), $infraestructura, trim($v['motivo']));
        } catch (ValidationException $error) {
            throw $error->errorBag('baja');
        }

        return redirect()->route('infraestructuras.show', $infraestructura)->with('status', 'Infraestructura dada de baja. Se conserva con su historial y puede reactivarse.');
    }

    public function reactivar(Request $request, InfraestructuraCritica $infraestructura, GestionInfraestructuras $gestion): RedirectResponse
    {
        Gate::authorize('reactivar', $infraestructura);
        $v = $request->validateWithBag('reactivacion', ['motivo' => ['required', 'string', 'min:10', 'max:500']],
            ['motivo.min' => 'Explica el motivo de la reactivación con al menos 10 caracteres.']);
        try {
            $gestion->reactivar($request->user(), $infraestructura, trim($v['motivo']));
        } catch (ValidationException $error) {
            throw $error->errorBag('reactivacion');
        }

        return redirect()->route('infraestructuras.show', $infraestructura)->with('status', 'Infraestructura reactivada como «Operativa».');
    }

    private function llenar(InfraestructuraCritica $infra, array $v): InfraestructuraCritica
    {
        $subareaId = $v['subarea_id'] ?? null;
        if ($subareaId !== null) {
            $subarea = Subarea::query()->with('proceso:id,area_id')->find($subareaId);
            if (! $subarea || (int) $subarea->proceso?->area_id !== (int) $v['area_id']) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea no pertenece al área seleccionada.']);
            }
        }

        return $infra->forceFill(['nombre' => $v['nombre'], 'area_id' => $v['area_id'], 'subarea_id' => $subareaId,
            'ubicacion' => $v['ubicacion'] ?? null, 'descripcion' => $v['descripcion'] ?? null,
            'criticidad' => Criticidad::from($v['criticidad']), 'estado' => EstadoInfraestructura::from($v['estado'])]);
    }

    private function opciones(): array
    {
        return [
            'areas' => Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'subareas' => Subarea::query()->where('subareas.activo', true)->with('proceso:id,area_id,nombre')->orderBy('nombre')->get(['id', 'proceso_id', 'codigo', 'nombre']),
        ];
    }
}
