<?php

namespace App\Http\Controllers\Campo;

use App\Actions\Campo\GestionCuadrillas;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Cuadrilla;
use App\Models\CuadrillaIntegrante;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Equipos de campo, etapa 2: cuadrillas, integrantes y líder. */
class CuadrillaController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Cuadrilla::class);
        $filtros = $request->validate(['estado' => ['nullable', Rule::in(['activas', 'inactivas', 'todas'])]]);
        $estado = $filtros['estado'] ?? 'activas';

        return view('campo.cuadrillas.index', [
            'cuadrillas' => Cuadrilla::query()->visiblePara($request->user())
                ->when($estado !== 'todas', fn (Builder $q) => $q->where('activo', $estado === 'activas'))
                ->with(['area:id,nombre', 'proceso:id,nombre', 'vigentes.usuario:id,name'])->withCount('vigentes')
                ->orderBy('codigo')->paginate(20)->withQueryString(),
            'estado' => $estado,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Cuadrilla::class);

        return view('campo.cuadrillas.formulario', $this->datosFormulario($request->user(), new Cuadrilla));
    }

    public function store(Request $request, GestionCuadrillas $cuadrillas): RedirectResponse
    {
        $cuadrilla = $cuadrillas->crear($request->user(), $request->only(['codigo', 'nombre', 'area_id', 'proceso_id', 'token_envio']));

        return redirect()->route('cuadrillas.show', $cuadrilla)->with('status', "Cuadrilla {$cuadrilla->codigo} creada. Agrega sus integrantes.");
    }

    public function show(Request $request, Cuadrilla $cuadrilla): View
    {
        Gate::authorize('view', $cuadrilla);
        $cuadrilla->load(['area:id,nombre', 'proceso:id,nombre', 'integrantes.usuario:id,name,rol', 'integrantes.retiradoPor:id,name']);
        $gestiona = $request->user()->can('gestionar', $cuadrilla);

        return view('campo.cuadrillas.show', [
            'cuadrilla' => $cuadrilla,
            'gestiona' => $gestiona,
            'candidatos' => $gestiona ? $this->candidatos($cuadrilla) : collect(),
        ]);
    }

    public function edit(Request $request, Cuadrilla $cuadrilla): View
    {
        Gate::authorize('gestionar', $cuadrilla);

        return view('campo.cuadrillas.formulario', $this->datosFormulario($request->user(), $cuadrilla));
    }

    public function update(Request $request, Cuadrilla $cuadrilla, GestionCuadrillas $cuadrillas): RedirectResponse
    {
        Gate::authorize('gestionar', $cuadrilla);
        $cuadrillas->actualizar($request->user(), $cuadrilla, $request->only(['nombre', 'proceso_id', 'version']));

        return redirect()->route('cuadrillas.show', $cuadrilla)->with('status', 'Cuadrilla actualizada.');
    }

    public function estado(Request $request, Cuadrilla $cuadrilla, GestionCuadrillas $cuadrillas): RedirectResponse
    {
        Gate::authorize('gestionar', $cuadrilla);
        $activo = $request->boolean('activo');
        $cuadrillas->cambiarEstado($request->user(), $cuadrilla, $activo);

        return back()->with('status', $activo ? 'Cuadrilla reactivada.' : 'Cuadrilla inactivada; conserva su historial.');
    }

    public function agregar(Request $request, Cuadrilla $cuadrilla, GestionCuadrillas $cuadrillas): RedirectResponse
    {
        Gate::authorize('gestionar', $cuadrilla);
        try {
            $integrante = $cuadrillas->agregar($request->user(), $cuadrilla, $request->input('user_id'), $request->boolean('lider'));
        } catch (ValidationException $e) {
            throw $e->errorBag('integrante');
        }

        return back()->with('status', "{$integrante->usuario?->name} se agregó a la cuadrilla.");
    }

    public function retirar(Request $request, CuadrillaIntegrante $integrante, GestionCuadrillas $cuadrillas): RedirectResponse
    {
        Gate::authorize('gestionar', $integrante->cuadrilla);
        $cuadrillas->retirar($request->user(), $integrante);

        return back()->with('status', "{$integrante->usuario?->name} se retiró de la cuadrilla; queda en el historial.");
    }

    public function lider(Request $request, CuadrillaIntegrante $integrante, GestionCuadrillas $cuadrillas): RedirectResponse
    {
        Gate::authorize('gestionar', $integrante->cuadrilla);
        $cuadrillas->designarLider($request->user(), $integrante);

        return back()->with('status', "{$integrante->usuario?->name} es ahora el líder de la cuadrilla.");
    }

    /** Operadores del área y supervisores que la supervisan, activos, sin cuadrilla vigente. */
    private function candidatos(Cuadrilla $cuadrilla)
    {
        $areaId = (int) $cuadrilla->area_id;

        return User::query()->where('activo', true)
            ->where(fn (Builder $q) => $q->where(fn (Builder $o) => $o->where('rol', Rol::Operador->value)->where('area_id', $areaId))
                ->orWhere(fn (Builder $s) => $s->where('rol', Rol::Supervisor->value)->whereHas('areasSupervisadas', fn (Builder $a) => $a->where('areas.id', $areaId))))
            ->when($cuadrilla->proceso_id, fn (Builder $q, $p) => $q->whereIn('id', DB::table('proceso_usuario')->where('proceso_id', $p)->where('activo', true)->select('user_id')))
            ->whereNotIn('id', CuadrillaIntegrante::query()->whereNotNull('vigente_user_id')->select('vigente_user_id'))
            ->orderBy('name')->get(['id', 'name', 'rol']);
    }

    /** @return array<string, mixed> */
    private function datosFormulario(User $actor, Cuadrilla $cuadrilla): array
    {
        $areas = Area::query()->where('activo', true)->whereIn('id', $actor->idsAreasSupervisadas() ?: [0])->orderBy('nombre')->get(['id', 'nombre']);

        return [
            'cuadrilla' => $cuadrilla,
            'areas' => $areas,
            'procesos' => Proceso::query()->where('activo', true)->whereIn('area_id', $cuadrilla->exists ? [$cuadrilla->area_id] : $areas->pluck('id'))
                ->orderBy('nombre')->get(['id', 'nombre', 'area_id']),
            'token' => (string) Str::uuid(),
        ];
    }
}
