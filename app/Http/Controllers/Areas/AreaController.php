<?php

namespace App\Http\Controllers\Areas;

use App\Actions\Areas\ActualizarArea;
use App\Actions\Areas\CambiarEstadoArea;
use App\Actions\Areas\CrearArea;
use App\Enums\Rol;
use App\Http\Controllers\Controller;
use App\Http\Requests\Areas\ActualizarAreaSolicitud;
use App\Http\Requests\Areas\GuardarAreaSolicitud;
use App\Http\Requests\Areas\ListarAreasSolicitud;
use App\Models\Activo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Areas\ListadoAreas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class AreaController extends Controller
{
    public const INTEGRANTES_POR_PAGINA = 10;

    public function index(ListarAreasSolicitud $request, ListadoAreas $listado): View
    {
        $filtros = $request->filtros();

        return view('areas.index', [
            'areas' => $listado->paginar($request->user(), $filtros),
            'contadores' => $listado->contadores($request->user()),
            'filtros' => $filtros,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', Area::class);

        return view('areas.crear', [
            'area' => (new Area)->forceFill(['activo' => true]),
            'supervisores' => $this->supervisoresDisponibles(),
            'seleccionados' => [],
        ]);
    }

    public function store(GuardarAreaSolicitud $request, CrearArea $crear): RedirectResponse
    {
        $area = $crear->ejecutar($request->user(), $request->datos());

        return redirect()->route('areas.show', $area)->with('status', "Área {$area->codigo} registrada correctamente.");
    }

    public function show(Request $request, Area $area): View
    {
        Gate::authorize('view', $area);
        $actor = $request->user();
        $esAuditor = $actor->rolDefinido() === Rol::Auditor;

        if (! $esAuditor) {
            $area->load(['responsable:id,name,cargo', 'creadoPor:id,name'])
                ->loadCount(['integrantes as integrantes_activos_count' => fn ($q) => $q->where('activo', true)]);
        }

        $verIntegrantes = $actor->can('verIntegrantes', $area);
        $verContacto = $actor->can('verContacto', $area);

        return view('areas.show', [
            'area' => $area,
            'supervisores' => $verIntegrantes || $actor->can('update', $area)
                ? $area->supervisores()->orderBy('name')->get(['users.id', 'name', 'cargo', 'activo'])
                : collect(),
            // Integrantes mínimos: el correo solo se consulta cuando la cuenta puede verlo.
            'integrantes' => $verIntegrantes
                ? $area->integrantes()
                    ->select(array_merge(['id', 'name', 'cargo', 'rol', 'activo'], $verContacto ? ['email'] : []))
                    // E2.3D (P6): desempate por id; nombres iguales (o equivalentes en la colación) no deben repetirse
                    // ni perderse entre páginas.
                    ->orderByDesc('activo')->orderBy('name')->orderBy('id')
                    ->paginate(self::INTEGRANTES_POR_PAGINA, ['*'], 'integrantes')->withQueryString()
                : null,
            'verContacto' => $verContacto,
            // M5.3: designaciones vigentes de aprobadores técnicos (ids) y si la cuenta puede gestionarlas.
            'aprobadores' => $esAuditor ? [] : DB::table('aprobadores_area')->where('area_id', $area->id)->where('activo', true)->pluck('user_id')->map(fn ($id) => (int) $id)->all(),
            'gestionaAprobadores' => ! $esAuditor && $actor->can('gestionarAprobadores', $area),
            'subareasOrganizacion' => Subarea::query()->visiblePara($actor)
                ->whereHas('proceso', fn ($q) => $q->where('area_id', $area->id))
                ->with('proceso:id,nombre')->orderBy('nombre')->get(),
            'infraestructurasOrganizacion' => InfraestructuraCritica::query()->visiblePara($actor)
                ->where('area_id', $area->id)->withCount(['activos' => fn ($q) => $q->visiblePara($actor)])
                ->orderBy('nombre')->get(),
            // Activos del área (por su proceso o por su infraestructura), con el mismo alcance que el listado de activos.
            'activosOrganizacion' => Activo::query()->visiblePara($actor)
                ->where(fn ($q) => $q->whereHas('proceso', fn ($p) => $p->where('area_id', $area->id))
                    ->orWhereHas('infraestructura', fn ($i) => $i->where('area_id', $area->id)))
                ->with('infraestructura:id,nombre')->orderBy('codigo')->limit(12)->get(['id', 'codigo', 'nombre', 'estado_tecnico', 'activo', 'infraestructura_id']),
            'activosTotal' => Activo::query()->visiblePara($actor)
                ->where(fn ($q) => $q->whereHas('proceso', fn ($p) => $p->where('area_id', $area->id))
                    ->orWhereHas('infraestructura', fn ($i) => $i->where('area_id', $area->id)))->count(),
        ]);
    }

    public function edit(Area $area): View
    {
        Gate::authorize('update', $area);

        return view('areas.editar', [
            'area' => $area,
            'supervisores' => $this->supervisoresDisponibles(),
            'seleccionados' => $area->supervisores()->pluck('users.id')->map(fn ($id) => (int) $id)->all(),
        ]);
    }

    public function update(ActualizarAreaSolicitud $request, Area $area, ActualizarArea $actualizar): RedirectResponse
    {
        $actualizar->ejecutar($request->user(), $area, $request->datosComunes());

        return redirect()->route('areas.show', $area)->with('status', 'Área actualizada correctamente.');
    }

    public function activar(Request $request, Area $area, CambiarEstadoArea $cambiar): RedirectResponse
    {
        Gate::authorize('cambiarEstado', $area);
        $cambiar->ejecutar($request->user(), $area, true, is_string($request->input('motivo')) ? $request->input('motivo') : null);

        return back()->with('status', "El área {$area->codigo} fue activada.");
    }

    public function desactivar(Request $request, Area $area, CambiarEstadoArea $cambiar): RedirectResponse
    {
        Gate::authorize('cambiarEstado', $area);
        $cambiar->ejecutar($request->user(), $area, false, is_string($request->input('motivo')) ? $request->input('motivo') : null);

        return back()->with('status', "El área {$area->codigo} fue desactivada. Su historia se conserva.");
    }

    /** Solo supervisores activos pueden ser responsables o supervisar áreas. */
    private function supervisoresDisponibles(): Collection
    {
        return User::query()->where('rol', Rol::Supervisor->value)->where('activo', true)
            ->orderBy('name')->get(['id', 'name', 'cargo']);
    }
}
