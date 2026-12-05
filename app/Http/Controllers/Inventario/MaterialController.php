<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GuardarMaterial;
use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Material;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Inventario de consumo (etapa 1): catálogo de materiales, existencias y libro de movimientos. Toda consulta parte de
 * Material::visiblePara; las escrituras se autorizan de nuevo en las acciones, con la fila bloqueada.
 */
class MaterialController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Material::class);
        $actor = $request->user();
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'area_id' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(['activos', 'inactivos', 'todos'])],
            'alerta' => ['nullable', Rule::in(['reorden', 'minimo'])],
        ]);
        $estado = $filtros['estado'] ?? 'activos';
        $base = fn () => Material::query()->visiblePara($actor);
        $materiales = $base()->with(['area:id,codigo,nombre', 'proceso:id,codigo,nombre'])
            ->when($filtros['q'] ?? null, fn (Builder $q, string $texto) => $q->where(fn (Builder $b) => $b
                ->where('codigo', 'like', '%'.addcslashes(mb_strtoupper($texto), '%_\\').'%')
                ->orWhere('nombre', 'like', '%'.addcslashes($texto, '%_\\').'%')))
            ->when($filtros['area_id'] ?? null, fn (Builder $q, $area) => $q->where('area_id', (int) $area))
            ->when($estado !== 'todos', fn (Builder $q) => $q->where('activo', $estado === 'activos'))
            ->when(($filtros['alerta'] ?? null) === 'reorden', fn (Builder $q) => $q->whereNotNull('punto_reorden')->whereColumn('existencia', '<=', 'punto_reorden'))
            ->when(($filtros['alerta'] ?? null) === 'minimo', fn (Builder $q) => $q->whereNotNull('stock_minimo')->whereColumn('existencia', '<', 'stock_minimo'))
            ->orderBy('codigo')->paginate(20)->withQueryString();

        return view('materiales.index', [
            'materiales' => $materiales,
            'filtros' => $filtros + ['estado' => $estado],
            'areas' => Area::query()->whereIn('id', $base()->select('area_id'))->orderBy('nombre')->get(['id', 'nombre']),
            'enReorden' => $base()->where('activo', true)->whereNotNull('punto_reorden')->whereColumn('existencia', '<=', 'punto_reorden')->count(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Material::class);

        return view('materiales.formulario', $this->datosFormulario($request->user(), new Material));
    }

    public function store(Request $request, GuardarMaterial $guardar): RedirectResponse
    {
        $material = $guardar->crear($request->user(), $request->only(['codigo', 'nombre', 'unidad', 'area_id', 'proceso_id', 'ubicacion',
            'descripcion', 'stock_minimo', 'punto_reorden', 'token_envio']));

        return redirect()->route('materiales.show', $material)->with('status', "Material {$material->codigo} registrado.");
    }

    public function show(Request $request, Material $material): View
    {
        Gate::authorize('view', $material);
        $material->load(['area:id,codigo,nombre', 'proceso:id,codigo,nombre', 'moneda:id,codigo', 'creadoPor:id,name']);

        return view('materiales.show', [
            'material' => $material,
            'movimientos' => $material->movimientos()->with(['actor:id,name', 'actividad:id,codigo,nombre', 'mantenimiento:id,codigo,nombre'])
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'verCostos' => $request->user()->can('verCostos', $material),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function edit(Request $request, Material $material): View
    {
        Gate::authorize('update', $material);

        return view('materiales.formulario', $this->datosFormulario($request->user(), $material));
    }

    public function update(Request $request, Material $material, GuardarMaterial $guardar): RedirectResponse
    {
        $guardar->actualizar($request->user(), $material, $request->only(['nombre', 'unidad', 'area_id', 'proceso_id', 'ubicacion',
            'descripcion', 'stock_minimo', 'punto_reorden', 'version']));

        return redirect()->route('materiales.show', $material)->with('status', 'Material actualizado.');
    }

    public function estado(Request $request, Material $material, GuardarMaterial $guardar): RedirectResponse
    {
        $datos = $request->validate(['activo' => ['required', 'boolean'], 'motivo' => ['nullable', 'string', 'max:1000']]);
        $material = $guardar->cambiarEstado($request->user(), $material, (bool) $datos['activo'], $datos['motivo'] ?? null);

        return redirect()->route('materiales.show', $material)->with('status', $material->activo ? 'Material reactivado.' : 'Material inactivado.');
    }

    public function entrada(Request $request, Material $material, RegistrarMovimientoMaterial $movimientos): RedirectResponse
    {
        try {
            $movimientos->entrada($request->user(), $material, $request->only(['cantidad', 'costo_unitario', 'referencia', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('entrada');
        }

        return redirect()->route('materiales.show', $material)->with('status', 'Entrada registrada.');
    }

    public function ajuste(Request $request, Material $material, RegistrarMovimientoMaterial $movimientos): RedirectResponse
    {
        try {
            $movimientos->ajuste($request->user(), $material, $request->only(['sentido', 'cantidad', 'motivo', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('ajuste');
        }

        return redirect()->route('materiales.show', $material)->with('status', 'Ajuste registrado.');
    }

    /** @return array<string, mixed> */
    private function datosFormulario(User $actor, Material $material): array
    {
        $areas = $actor->rolDefinido() === Rol::Administrador
            ? Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre'])
            : $actor->areasSupervisadas()->where('areas.activo', true)->orderBy('areas.nombre')->get(['areas.id', 'areas.nombre']);

        return [
            'material' => $material,
            'areas' => $areas,
            'procesos' => Proceso::query()->seleccionablesPara($actor)->whereIn('area_id', $areas->pluck('id'))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'area_id']),
            'token' => (string) Str::uuid(),
        ];
    }
}
