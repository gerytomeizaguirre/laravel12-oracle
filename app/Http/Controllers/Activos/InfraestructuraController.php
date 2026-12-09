<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Activos\GestionInfraestructuras;
use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\GuardarInfraestructuraSolicitud;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Contabilidad\PanelCostos;
use App\Support\Contabilidad\AlcanceCostos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Infraestructura crítica con activos propios. */
class InfraestructuraController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', InfraestructuraCritica::class);
        $buscar = trim((string) $request->query('buscar', ''));

        return view('infraestructuras.index', [
            'infraestructuras' => InfraestructuraCritica::query()->visiblePara($request->user())
                ->when($buscar !== '', fn ($q) => $q->where(fn ($w) => $w->where('codigo', 'like', '%'.$buscar.'%')->orWhere('nombre', 'like', '%'.$buscar.'%')))
                ->withCount('activos')->orderBy('codigo')->paginate(20)->withQueryString(),
            'buscar' => $buscar,
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', InfraestructuraCritica::class);

        return view('infraestructuras.formulario', ['infraestructura' => (new InfraestructuraCritica)->forceFill([
            'estado' => EstadoInfraestructura::Operativa])]);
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
        $infraestructura->load(['supervisores:id,name', 'operadores:id,name']);
        $activos = $infraestructura->activos()->visiblePara($actor)->with('tipo:id,nombre')->orderBy('codigo')->get();

        return view('infraestructuras.show', [
            'infraestructura' => $infraestructura,
            'activos' => $activos,
            'mantenimientos' => Mantenimiento::query()->whereIn('activo_id', $activos->pluck('id'))->visiblePara($actor)
                ->with(['activo:id,codigo,nombre', 'responsable:id,name'])->orderByDesc('fecha_programada')->limit(15)->get(),
            'fallas' => Ticket::query()->where('infraestructura_id', $infraestructura->id)->visiblePara($actor)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(15)->get(['id', 'codigo', 'titulo', 'estado', 'created_at']),
            // Plan v4: costos por día, semana o mes y por activo (Administrador y Supervisor de la infraestructura).
            'panelCostos' => AlcanceCostos::veInfraestructura($actor, (int) $infraestructura->id)
                ? app(PanelCostos::class)->construir($actor, new FiltrosCosto(infraestructuraId: (int) $infraestructura->id), $request, 'semana', true) : null,
        ]);
    }

    public function edit(InfraestructuraCritica $infraestructura): View
    {
        Gate::authorize('update', $infraestructura);

        return view('infraestructuras.formulario', ['infraestructura' => $infraestructura]);
    }

    public function update(GuardarInfraestructuraSolicitud $request, InfraestructuraCritica $infraestructura): RedirectResponse
    {
        Gate::authorize('update', $infraestructura);
        DB::transaction(function () use ($request, $infraestructura) {
            $actual = InfraestructuraCritica::query()->lockForUpdate()->findOrFail($infraestructura->id);
            $v = $request->validated();
            $this->llenar($actual, $v)->save();
        });

        return redirect()->route('infraestructuras.show', $infraestructura)->with('status', 'Infraestructura actualizada.');
    }

    public function darDeBaja(Request $request, InfraestructuraCritica $infraestructura, GestionInfraestructuras $gestion): RedirectResponse
    {
        Gate::authorize('darDeBaja', $infraestructura);
        $v = $request->validateWithBag('baja', ['motivo' => ['required', 'string', 'min:10', 'max:500'], 'confirmacion' => ['accepted']],
            ['motivo.min' => 'Explica el motivo de la baja con al menos 10 caracteres.', 'confirmacion.accepted' => 'Confirma que deseas dar de baja la infraestructura.']);
        try {
            $gestion->darDeBaja($request->user(), $infraestructura, trim($v['motivo']));
        } catch (ValidationException $error) {
            throw $error->errorBag('baja');
        }

        return redirect()->route('infraestructuras.show', $infraestructura)->with('status', 'Infraestructura dada de baja. Se conserva con su historial y puede reactivarse.');
    }

    public function reactivar(Request $request, InfraestructuraCritica $infraestructura, GestionInfraestructuras $gestion): RedirectResponse
    {
        Gate::authorize('reactivar', $infraestructura);
        $v = $request->validateWithBag('reactivacion', ['motivo' => ['required', 'string', 'min:10', 'max:500']],
            ['motivo.min' => 'Explica el motivo de la reactivación con al menos 10 caracteres.']);
        try {
            $gestion->reactivar($request->user(), $infraestructura, trim($v['motivo']));
        } catch (ValidationException $error) {
            throw $error->errorBag('reactivacion');
        }

        return redirect()->route('infraestructuras.show', $infraestructura)->with('status', 'Infraestructura reactivada como «Operativa».');
    }

    private function llenar(InfraestructuraCritica $infra, array $v): InfraestructuraCritica
    {
        return $infra->forceFill(['nombre' => $v['nombre'],
            'ubicacion' => $v['ubicacion'] ?? null, 'descripcion' => $v['descripcion'] ?? null,
            'criticidad' => Criticidad::from($v['criticidad']), 'estado' => EstadoInfraestructura::from($v['estado'])]);
    }
}
