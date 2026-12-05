<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GestionAlmacenes;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\Area;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Inventario, etapa 2: almacenes (bodegas) de cada área. */
class AlmacenController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Almacen::class);

        return view('almacenes.index', [
            'almacenes' => Almacen::query()->visiblePara($request->user())->with('area:id,nombre')->withCount(['materiales' => fn ($q) => $q->where('activo', true)])
                ->orderBy('codigo')->paginate(20)->withQueryString(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Almacen::class);

        return view('almacenes.formulario', ['almacen' => new Almacen, 'areas' => $this->areas($request->user()), 'token' => (string) Str::uuid()]);
    }

    public function store(Request $request, GestionAlmacenes $almacenes): RedirectResponse
    {
        $almacen = $almacenes->crear($request->user(), $request->only(['codigo', 'nombre', 'area_id', 'ubicacion', 'token_envio']));

        return redirect()->route('almacenes.index')->with('status', "Almacén {$almacen->codigo} registrado.");
    }

    public function edit(Request $request, Almacen $almacen): View
    {
        Gate::authorize('update', $almacen);

        return view('almacenes.formulario', ['almacen' => $almacen->load('area:id,nombre'), 'areas' => collect(), 'token' => null]);
    }

    public function update(Request $request, Almacen $almacen, GestionAlmacenes $almacenes): RedirectResponse
    {
        $almacenes->actualizar($request->user(), $almacen, $request->only(['nombre', 'ubicacion', 'version']));

        return redirect()->route('almacenes.index')->with('status', 'Almacén actualizado.');
    }

    public function estado(Request $request, Almacen $almacen, GestionAlmacenes $almacenes): RedirectResponse
    {
        $almacen = $almacenes->cambiarEstado($request->user(), $almacen, $request->boolean('activo'));

        return redirect()->route('almacenes.index')->with('status', $almacen->activo ? 'Almacén reactivado.' : 'Almacén inactivado.');
    }

    private function areas(User $actor)
    {
        return $actor->rolDefinido() === Rol::Administrador
            ? Area::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre'])
            : $actor->areasSupervisadas()->where('areas.activo', true)->orderBy('areas.nombre')->get(['areas.id', 'areas.nombre']);
    }
}
