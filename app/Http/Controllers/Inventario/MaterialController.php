<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GuardarMaterial;
use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Enums\EstadoInfraestructura;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Material;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\ReporteDefectoMaterial;
use App\Models\TrasladoMaterial;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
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
            'alerta' => ['nullable', Rule::in(['reorden', 'minimo', 'vence'])],
            'almacen_id' => ['nullable', 'integer'],
        ]);
        $limiteVence = now(Operacion::ZONA)->addDays(30)->toDateString();
        $estado = $filtros['estado'] ?? 'activos';
        $base = fn () => Material::query()->visiblePara($actor);
        $materiales = $base()->with(['area:id,codigo,nombre', 'proceso:id,codigo,nombre', 'almacen:id,codigo,nombre'])
            ->when($filtros['q'] ?? null, fn (Builder $q, string $texto) => $q->where(fn (Builder $b) => $b
                ->where('codigo', 'like', '%'.addcslashes(mb_strtoupper($texto), '%_\\').'%')
                ->orWhere('nombre', 'like', '%'.addcslashes($texto, '%_\\').'%')))
            ->when($filtros['area_id'] ?? null, fn (Builder $q, $area) => $q->where('area_id', (int) $area))
            ->when($filtros['almacen_id'] ?? null, fn (Builder $q, $almacen) => $q->where('almacen_id', (int) $almacen))
            // Lotes con existencia que vencen en 30 días o ya vencieron.
            ->when(($filtros['alerta'] ?? null) === 'vence', fn (Builder $q) => $q->whereHas('lotes', fn (Builder $l) => $l->where('existencia', '>', 0)
                ->whereNotNull('vence')->where('vence', '<=', $limiteVence)))
            ->when($estado !== 'todos', fn (Builder $q) => $q->where('activo', $estado === 'activos'))
            ->when(($filtros['alerta'] ?? null) === 'reorden', fn (Builder $q) => $q->whereNotNull('punto_reorden')->whereColumn('existencia', '<=', 'punto_reorden'))
            ->when(($filtros['alerta'] ?? null) === 'minimo', fn (Builder $q) => $q->whereNotNull('stock_minimo')->whereColumn('existencia', '<', 'stock_minimo'))
            ->orderBy('codigo')->paginate(20)->withQueryString();

        return view('materiales.index', [
            'materiales' => $materiales,
            'filtros' => $filtros + ['estado' => $estado],
            'areas' => Area::query()->whereIn('id', $base()->select('area_id'))->orderBy('nombre')->get(['id', 'nombre']),
            'almacenes' => Almacen::query()->visiblePara($actor)->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'porVencer' => $base()->where('activo', true)->whereHas('lotes', fn (Builder $l) => $l->where('existencia', '>', 0)->whereNotNull('vence')->where('vence', '<=', $limiteVence))->count(),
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
            'descripcion', 'stock_minimo', 'punto_reorden', 'almacen_id', 'infraestructura_id', 'controla_lotes', 'token_envio']));

        return redirect()->route('materiales.show', $material)->with('status', "Material {$material->codigo} registrado.");
    }

    public function show(Request $request, Material $material): View
    {
        Gate::authorize('view', $material);
        $material->load(['area:id,codigo,nombre', 'proceso:id,codigo,nombre', 'moneda:id,codigo', 'creadoPor:id,name', 'almacen:id,codigo,nombre',
            'lotes' => fn ($q) => $q->where('existencia', '>', 0)]);

        return view('materiales.show', [
            'material' => $material,
            'areasDestino' => $request->user()->can('registrarMovimiento', $material) ? Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']) : collect(),
            'traslados' => TrasladoMaterial::query()->where(fn ($q) => $q->where('material_origen_id', $material->id)->orWhere('material_destino_id', $material->id))
                ->with('areaDestino:id,nombre')->latest('id')->limit(10)->get(),
            'movimientos' => $material->movimientos()->with(['actor:id,name', 'actividad:id,codigo,nombre', 'mantenimiento:id,codigo,nombre', 'lotes:lotes_material.id,lotes_material.lote', 'traslado:id,codigo', 'conteo:id,codigo'])
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'verCostos' => $request->user()->can('verCostos', $material),
            'token' => (string) Str::uuid(),
            // Versión reducida: materiales de otras infraestructuras de los que se puede pedir una transferencia.
            'origenesTransferencia' => $request->user()->can('registrarMovimiento', $material)
                ? Material::query()->where('activo', true)->whereKeyNot($material->id)->where('existencia', '>', 0)->where('moneda_id', $material->moneda_id)
                    ->where('controla_lotes', $material->controla_lotes)->with('infraestructura:id,codigo')->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'unidad', 'existencia', 'infraestructura_id'])
                    ->filter(fn (Material $m) => mb_strtolower(trim($m->unidad)) === mb_strtolower(trim($material->unidad)))->values()
                : collect(),
            'defectos' => ReporteDefectoMaterial::query()->whereIn('lote_material_id', $material->lotes()->select('id'))
                ->with(['lote:id,lote,estado', 'reportadoPor:id,name', 'decididoPor:id,name', 'tarea:id,descripcion'])->orderByDesc('id')->limit(30)->get(),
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
            'descripcion', 'stock_minimo', 'punto_reorden', 'almacen_id', 'infraestructura_id', 'controla_lotes', 'version']));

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
            $movimientos->entrada($request->user(), $material, $request->only(['cantidad', 'costo_unitario', 'referencia', 'lote', 'vence', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('entrada');
        }

        return redirect()->route('materiales.show', $material)->with('status', 'Entrada registrada.');
    }

    public function ajuste(Request $request, Material $material, RegistrarMovimientoMaterial $movimientos): RedirectResponse
    {
        try {
            $movimientos->ajuste($request->user(), $material, $request->only(['sentido', 'cantidad', 'motivo', 'lote', 'vence', 'token_envio']));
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
            : $actor->areasSupervisadas()->where('areas.activo', true)->orderBy('areas.nombre')->get(['areas.id', 'areas.nombre'])
                // Versión reducida: también las áreas de las infraestructuras que gestiona.
                ->merge(Area::query()->where('activo', true)->whereIn('id', InfraestructuraCritica::query()
                    ->whereIn('id', app(AlcanceInfraestructura::class)->gestionadas($actor) ?: [0])->select('area_id'))
                    ->get(['id', 'nombre']))->unique('id')->sortBy('nombre')->values();

        return [
            'material' => $material,
            'areas' => $areas,
            'procesos' => Proceso::query()->seleccionablesPara($actor)->whereIn('area_id', $areas->pluck('id'))
                ->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'area_id']),
            'almacenes' => Almacen::query()->whereIn('area_id', $areas->pluck('id'))->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id']),
            'infraestructuras' => InfraestructuraCritica::query()->whereIn('area_id', $areas->pluck('id'))
                ->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id']),
            'token' => (string) Str::uuid(),
        ];
    }
}
