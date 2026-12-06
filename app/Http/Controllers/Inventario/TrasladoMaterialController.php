<?php

namespace App\Http\Controllers\Inventario;

use App\Actions\Inventario\GestionTraslados;
use App\Enums\EstadoTraslado;
use App\Http\Controllers\Controller;
use App\Models\Material;
use App\Models\TrasladoMaterial;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Inventario, etapa 2: traslados de material entre áreas o almacenes. */
class TrasladoMaterialController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', TrasladoMaterial::class);
        $filtros = $request->validate(['estado' => ['nullable', Rule::in(EstadoTraslado::valores())]]);
        $actor = $request->user();
        $traslados = TrasladoMaterial::query()->visiblePara($actor)
            ->with(['origen:id,codigo,nombre,unidad,infraestructura_id', 'origen.infraestructura:id,codigo,nombre', 'destino:id,codigo,nombre', 'infraestructuraDestino:id,codigo,nombre', 'enviadoPor:id,name'])
            ->when($filtros['estado'] ?? null, fn (Builder $q, string $e) => $q->where('estado', $e))
            ->latest('id')->paginate(20)->withQueryString();

        return view('traslados-material.index', [
            'traslados' => $traslados, 'filtros' => $filtros,
            'porRecibir' => TrasladoMaterial::query()->visiblePara($actor)->where('estado', EstadoTraslado::EnTransito)->get()
                ->filter(fn ($t) => $actor->can('recibir', $t))->count(),
        ]);
    }

    public function store(Request $request, Material $material, GestionTraslados $traslados): RedirectResponse
    {
        try {
            $traslado = $traslados->enviar($request->user(), $material, $request->only(['infraestructura_destino_id', 'cantidad', 'motivo', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('traslado');
        }

        return redirect()->route('traslados-material.show', $traslado)->with('status', "Traslado {$traslado->codigo} enviado: queda en tránsito hasta que lo reciban.");
    }

    public function show(Request $request, TrasladoMaterial $traslado): View
    {
        $traslado->load(['origen.infraestructura:id,codigo,nombre', 'origen.moneda:id,codigo', 'destino.infraestructura:id,codigo,nombre', 'infraestructuraDestino:id,codigo,nombre', 'enviadoPor:id,name',
            'recibidoPor:id,name', 'canceladoPor:id,name', 'movimientos.lotes']);
        Gate::authorize('view', $traslado);
        $actor = $request->user();
        $destinos = $actor->can('recibir', $traslado)
            ? Material::query()->where('infraestructura_id', $traslado->infraestructura_destino_id ?? 0)->where('activo', true)->whereKeyNot($traslado->material_origen_id)
                ->where('moneda_id', $traslado->origen->moneda_id)->where('controla_lotes', $traslado->origen->controla_lotes)->orderBy('codigo')->get()
                ->filter(fn (Material $m) => mb_strtolower(trim($m->unidad)) === mb_strtolower(trim($traslado->origen->unidad)) && $actor->can('registrarMovimiento', $m))->values()
            : collect();

        return view('traslados-material.show', [
            'traslado' => $traslado, 'destinos' => $destinos,
            'verCostos' => $actor->can('verCostos', $traslado->origen),
        ]);
    }

    /** Versión reducida: el Supervisor de destino pide una transferencia para su material. */
    public function solicitar(Request $request, Material $material, GestionTraslados $traslados): RedirectResponse
    {
        $traslado = $traslados->solicitar($request->user(), $material, $request->input('material_origen_id'), $request->input('cantidad'),
            $request->input('motivo'), $request->input('token_envio'));

        return redirect()->route('traslados-material.show', $traslado)->with('status', 'Transferencia '.$traslado->codigo.' solicitada al Supervisor de origen.');
    }

    public function decidir(Request $request, TrasladoMaterial $traslado, GestionTraslados $traslados): RedirectResponse
    {
        $actual = $traslados->decidir($request->user(), $traslado, $request->input('cantidad'), $request->input('motivo_rechazo'));

        return back()->with('status', $actual->estado === EstadoTraslado::Rechazado ? 'Transferencia rechazada.' : 'Transferencia autorizada: el material está en tránsito.');
    }

    public function recibir(Request $request, TrasladoMaterial $traslado, GestionTraslados $traslados): RedirectResponse
    {
        Gate::authorize('recibir', $traslado);
        $traslados->recibir($request->user(), $traslado, $request->input('material_destino_id'));

        return redirect()->route('traslados-material.show', $traslado)->with('status', 'Traslado recibido: la existencia entró al material de destino.');
    }

    public function cancelar(Request $request, TrasladoMaterial $traslado, GestionTraslados $traslados): RedirectResponse
    {
        Gate::authorize('cancelar', $traslado);
        $traslados->cancelar($request->user(), $traslado, $request->input('motivo_cancelacion'));

        return redirect()->route('traslados-material.show', $traslado)->with('status', 'Traslado cancelado: la existencia volvió al origen.');
    }
}
