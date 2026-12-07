<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\CambiarHabilitacion;
use App\Actions\Activos\GuardarTipoActivo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\GuardarTipoActivoSolicitud;
use App\Http\Requests\Activos\ListarTiposActivoSolicitud;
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
        $consulta = TipoActivo::query()->withCount('activos');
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
            'contadores' => ['total' => TipoActivo::count(), 'activos' => TipoActivo::where('activo', true)->count()],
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

        return redirect()->route('tipos-activo.show', $tipo)->with('status', 'Tipo registrado. Ya puede utilizarse en cualquier infraestructura.');
    }

    /** Ficha del tipo global y su historial. */
    public function show(ListarTiposActivoSolicitud $request, TipoActivo $tipo, ListadoActivos $listado): View
    {
        $request->validated();

        return view('tipos-activo.show', [
            'tipo' => $tipo->loadCount('activos'),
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
}
