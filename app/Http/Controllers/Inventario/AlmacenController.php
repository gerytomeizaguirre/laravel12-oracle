<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GestionAlmacenes;
use App\Enums\EstadoInfraestructura;
use App\Http\Controllers\Controller;
use App\Models\Almacen;
use App\Models\InfraestructuraCritica;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\RevisionAsesor;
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
            'almacenes' => Almacen::query()->visiblePara($request->user())->with('infraestructura:id,codigo,nombre')->withCount(['materiales' => fn ($q) => $q->where('activo', true)])
                ->orderBy('codigo')->paginate(20)->withQueryString(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Almacen::class);

        return view('almacenes.formulario', ['almacen' => new Almacen, 'infraestructuras' => $this->infraestructuras($request->user()), 'token' => (string) Str::uuid()]);
    }

    public function store(Request $request, GestionAlmacenes $almacenes): RedirectResponse
    {
        $almacen = $almacenes->crear($request->user(), $request->only(['codigo', 'nombre', 'infraestructura_id', 'ubicacion', 'token_envio']));

        return redirect()->route('almacenes.index')->with('status', "Almacén {$almacen->codigo} registrado.");
    }

    public function edit(Request $request, Almacen $almacen): View
    {
        Gate::authorize('update', $almacen);

        return view('almacenes.formulario', ['almacen' => $almacen->load('infraestructura:id,codigo,nombre'), 'infraestructuras' => collect(), 'token' => null]);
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

    private function infraestructuras(User $actor)
    {
        return InfraestructuraCritica::query()->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)
            ->when(! RevisionAsesor::administrador($actor, 'inventario'), fn ($q) => $q->whereIn('id', app(AlcanceInfraestructura::class)->gestionadas($actor) ?: [0]))
            ->orderBy('codigo')->get(['id', 'codigo', 'nombre']);
    }
}
