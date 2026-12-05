<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GestionConteos;
use App\Enums\EstadoConteo;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\ConteoInventario;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Inventario, etapa 2: conteos físicos (abrir, contar, presentar, aprobar o devolver, anular). */
class ConteoInventarioController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ConteoInventario::class);
        $filtros = $request->validate(['estado' => ['nullable', Rule::in(EstadoConteo::valores())]]);

        return view('conteos-inventario.index', [
            'conteos' => ConteoInventario::query()->visiblePara($request->user())->with(['area:id,nombre', 'almacen:id,codigo,nombre', 'creadoPor:id,name'])
                ->withCount('lineas')->when($filtros['estado'] ?? null, fn (Builder $q, string $e) => $q->where('estado', $e))
                ->latest('id')->paginate(20)->withQueryString(),
            'filtros' => $filtros,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', ConteoInventario::class);
        $actor = $request->user();
        $areas = $actor->rolDefinido() === Rol::Administrador
            ? Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre'])
            : $actor->areasSupervisadas()->where('areas.activo', true)->orderBy('areas.nombre')->get(['areas.id', 'areas.nombre']);

        return view('conteos-inventario.crear', [
            'areas' => $areas,
            'almacenes' => Almacen::query()->whereIn('area_id', $areas->pluck('id'))->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'area_id']),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, GestionConteos $conteos): RedirectResponse
    {
        $conteo = $conteos->abrir($request->user(), $request->only(['area_id', 'almacen_id', 'token_envio']));

        return redirect()->route('conteos-inventario.show', $conteo)->with('status', "Conteo {$conteo->codigo} abierto: registra lo contado y preséntalo.");
    }

    public function show(Request $request, ConteoInventario $conteo): View
    {
        Gate::authorize('view', $conteo);
        $conteo->load(['area:id,nombre', 'almacen:id,codigo,nombre', 'creadoPor:id,name', 'presentadoPor:id,name', 'decididoPor:id,name',
            'lineas.material:id,codigo,nombre,unidad,existencia,controla_lotes']);

        return view('conteos-inventario.show', ['conteo' => $conteo]);
    }

    public function update(Request $request, ConteoInventario $conteo, GestionConteos $conteos): RedirectResponse
    {
        Gate::authorize('contar', $conteo);
        $conteo = $conteos->registrar($request->user(), $conteo, $request->only(['cantidades', 'version']));
        if ($request->input('accion') === 'presentar') {
            $conteos->presentar($request->user(), $conteo);

            return redirect()->route('conteos-inventario.show', $conteo)->with('status', 'Conteo presentado: otra persona a cargo del área lo aprueba.');
        }

        return redirect()->route('conteos-inventario.show', $conteo)->with('status', 'Cantidades guardadas.');
    }

    public function aprobar(Request $request, ConteoInventario $conteo, GestionConteos $conteos): RedirectResponse
    {
        Gate::authorize('aprobar', $conteo);
        $conteos->aprobar($request->user(), $conteo);

        return redirect()->route('conteos-inventario.show', $conteo)->with('status', 'Conteo aprobado: las diferencias se registraron como ajustes.');
    }

    public function cerrar(Request $request, ConteoInventario $conteo, string $accion, GestionConteos $conteos): RedirectResponse
    {
        Gate::authorize($accion === 'devolver' ? 'aprobar' : 'anular', $conteo);
        $conteos->cerrarSinAjustar($request->user(), $conteo, $accion, $request->input('motivo'));

        return redirect()->route('conteos-inventario.show', $conteo)->with('status', $accion === 'devolver' ? 'Conteo devuelto para recontar.' : 'Conteo anulado sin ajustes.');
    }
}
