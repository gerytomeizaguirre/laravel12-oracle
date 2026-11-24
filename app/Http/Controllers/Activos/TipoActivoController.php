<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\CambiarAplicabilidad;
use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarTipoActivo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\AplicabilidadSolicitud;
use App\Http\Requests\Activos\GuardarTipoActivoSolicitud;
use App\Http\Requests\Activos\ListarTiposActivoSolicitud;
use App\Models\Proceso;
use App\Models\TipoActivo;
use App\Queries\Activos\ListadoActivos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class TipoActivoController extends Controller
{
    public function index(ListarTiposActivoSolicitud $request): View
    {
        $filtros = $request->validated();
        $consulta = TipoActivo::query()->withCount(['activos', 'procesos as procesos_habilitados_count' => fn ($q) => $q->where('proceso_tipo_activo.activo', true)]);
        if ($q = trim($filtros['q'] ?? '')) {
            $consulta->where(fn (Builder $b) => $b->whereLike('codigo', '%'.$q.'%')->orWhereLike('nombre', '%'.$q.'%'));
        }
        if ($estado = $filtros['estado'] ?? null) {
            $consulta->where('activo', $estado === 'activos');
        }
        $orden = $filtros['orden'] ?? 'codigo';
        $orden === 'recientes' ? $consulta->orderByDesc('id') : $consulta->orderBy($orden)->orderBy('id');

        return view('tipos-activo.index', [
            'tipos' => $consulta->paginate(15)->withQueryString(), 'filtros' => $filtros,
            'contadores' => ['total' => TipoActivo::count(), 'activos' => TipoActivo::where('activo', true)->count(),
                'sin_procesos' => TipoActivo::whereDoesntHave('procesos', fn ($q) => $q->where('proceso_tipo_activo.activo', true))->count()],
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', TipoActivo::class);

        return view('tipos-activo.formulario', ['tipo' => (new TipoActivo)->forceFill(['activo' => true])]);
    }

    public function store(GuardarTipoActivoSolicitud $request, GuardarTipoActivo $guardar): RedirectResponse
    {
        $tipo = $guardar->ejecutar($request->user(), $request->validated());

        return redirect()->route('tipos-activo.show', $tipo)->with('status', 'Tipo registrado. Habilítalo en los procesos donde se usará.');
    }

    /** Ficha del tipo con la aplicabilidad a procesos (habilitar/retirar) y su historial. */
    public function show(ListarTiposActivoSolicitud $request, TipoActivo $tipo, ListadoActivos $listado): View
    {
        $filtros = $request->validated();
        $procesos = Proceso::query()
            ->with(['tiposActivo' => fn ($q) => $q->where('tipos_activo.id', $tipo->id)])
            ->withCount(['activos as dependientes_count' => fn ($q) => $q->where('tipo_activo_id', $tipo->id),
                'aplicacionesCatalogo as reglas_catalogo_count' => fn ($q) => $q->where('nivel', 'tipo_activo')
                    ->where('tipo_activo_id', $tipo->id)->where('activo', true)])
            ->when(trim($filtros['q'] ?? '') !== '', fn (Builder $b) => $b->where(fn (Builder $w) => $w
                ->whereLike('codigo', '%'.trim($filtros['q']).'%')->orWhereLike('nombre', '%'.trim($filtros['q']).'%')))
            ->when(($filtros['aplicabilidad'] ?? null) === 'habilitados', fn (Builder $b) => $b->whereHas('tiposActivo', fn ($q) => $q
                ->where('tipos_activo.id', $tipo->id)->where('proceso_tipo_activo.activo', true)))
            ->when(($filtros['aplicabilidad'] ?? null) === 'no_habilitados', fn (Builder $b) => $b->whereDoesntHave('tiposActivo', fn ($q) => $q
                ->where('tipos_activo.id', $tipo->id)->where('proceso_tipo_activo.activo', true)))
            ->orderBy('codigo')->paginate(15, ['id', 'codigo', 'nombre', 'activo'])->withQueryString();

        return view('tipos-activo.show', [
            'tipo' => $tipo->loadCount('activos'), 'procesos' => $procesos, 'filtros' => $filtros,
            'historial' => $listado->historial($tipo),
        ]);
    }

    public function edit(TipoActivo $tipo): View
    {
        Gate::authorize('update', $tipo);

        return view('tipos-activo.formulario', ['tipo' => $tipo]);
    }

    public function update(GuardarTipoActivoSolicitud $request, TipoActivo $tipo, GuardarTipoActivo $guardar): RedirectResponse
    {
        $guardar->ejecutar($request->user(), $request->validated(), $tipo);

        return redirect()->route('tipos-activo.show', $tipo)->with('status', 'Tipo actualizado.');
    }

    public function activar(Request $request, TipoActivo $tipo, CambiarHabilitacion $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $tipo, true);

        return back()->with('status', 'Tipo activado.');
    }

    public function desactivar(Request $request, TipoActivo $tipo, CambiarHabilitacion $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $tipo, false);

        return back()->with('status', 'Tipo desactivado. Los activos registrados lo conservan; no se ofrecerá para nuevos activos.');
    }

    public function aplicar(AplicabilidadSolicitud $request, TipoActivo $tipo, CambiarAplicabilidad $cambiar): RedirectResponse
    {
        $cambiar->ejecutar($request->user(), $tipo, Proceso::query()->findOrFail($request->validated('proceso_id')), true);

        return back()->with('status', 'Tipo habilitado para el proceso.');
    }

    public function retirar(Request $request, TipoActivo $tipo, Proceso $proceso, CambiarAplicabilidad $cambiar): RedirectResponse
    {
        Gate::authorize('update', $tipo);
        $cambiar->ejecutar($request->user(), $tipo, $proceso, false);

        return back()->with('status', 'Tipo retirado del proceso. Ya no se ofrecerá para nuevos activos de ese proceso.');
    }
}
