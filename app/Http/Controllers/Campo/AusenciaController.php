<?php

namespace App\Http\Controllers\Campo;

use App\Actions\Campo\GestionAusencias;
use App\Http\Controllers\Controller;
use App\Models\Ausencia;
use App\Models\Cuadrilla;
use App\Models\Operacion;
use App\Queries\Campo\PersonalCampo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Equipos de campo, etapa 2: ausencias del personal de campo visible. */
class AusenciaController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Cuadrilla::class);
        $actor = $request->user();
        $filtros = $request->validate(['periodo' => ['nullable', Rule::in(['vigentes', 'todas', 'anuladas'])]]);
        $periodo = $filtros['periodo'] ?? 'vigentes';
        $personas = PersonalCampo::visiblePara($actor)->orderBy('users.name')->get(['users.id', 'users.name', 'users.area_id', 'users.rol']);

        return view('campo.ausencias.index', [
            'ausencias' => Ausencia::query()->whereIn('user_id', $personas->pluck('id')->all() ?: [0])
                ->when($periodo === 'vigentes', fn ($q) => $q->vigentes()->whereDate('hasta', '>=', now(Operacion::ZONA)->toDateString()))
                ->when($periodo === 'anuladas', fn ($q) => $q->whereNotNull('anulada_at'))
                ->with(['usuario:id,name,area_id,rol', 'registradaPor:id,name'])->orderBy('desde')->paginate(30)->withQueryString(),
            'periodo' => $periodo,
            'registrables' => $personas->filter(fn ($p) => $actor->can('registrarPara', [Ausencia::class, $p]))->values(),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, GestionAusencias $ausencias): RedirectResponse
    {
        try {
            $ausencia = $ausencias->registrar($request->user(), $request->only(['user_id', 'tipo', 'desde', 'hasta', 'nota', 'token_envio']));
        } catch (ValidationException $e) {
            throw $e->errorBag('ausencia');
        }

        return redirect()->route('ausencias.index')->with('status', "Ausencia de {$ausencia->usuario?->name} registrada del {$ausencia->desde->format('d/m/Y')} al {$ausencia->hasta->format('d/m/Y')}.");
    }

    public function anular(Request $request, Ausencia $ausencia, GestionAusencias $ausencias): RedirectResponse
    {
        Gate::authorize('anular', $ausencia);
        try {
            $ausencias->anular($request->user(), $ausencia, $request->input('motivo_anulacion'));
        } catch (ValidationException $e) {
            throw $e->errorBag('anular-'.$ausencia->id);
        }

        return back()->with('status', 'Ausencia anulada; queda en el historial con su motivo.');
    }
}
