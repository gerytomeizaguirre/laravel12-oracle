<?php

namespace App\Http\Controllers\Activos;

use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\GuardarInfraestructuraSolicitud;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Subarea;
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

    public function create(): View
    {
        Gate::authorize('create', InfraestructuraCritica::class);

        return view('infraestructuras.formulario', ['infraestructura' => (new InfraestructuraCritica)->forceFill(['estado' => EstadoInfraestructura::Operativa]), ...$this->opciones()]);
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
        $infraestructura->load(['area:id,nombre', 'subarea:id,nombre']);
        $activos = $infraestructura->activos()->visiblePara($actor)->with(['tipo:id,nombre', 'proceso:id,codigo,nombre'])->orderBy('codigo')->get();

        return view('infraestructuras.show', [
            'infraestructura' => $infraestructura,
            'activos' => $activos,
            'mantenimientos' => Mantenimiento::query()->whereIn('activo_id', $activos->pluck('id'))->visiblePara($actor)
                ->with(['activo:id,codigo,nombre', 'responsable:id,name'])->orderByDesc('fecha_programada')->limit(15)->get(),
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
