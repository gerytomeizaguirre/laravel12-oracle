<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\RegistrarPoliticaSla;
use App\Enums\Prioridad;
use App\Http\Controllers\Controller;
use App\Models\PoliticaSla;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Plazos de atención (SLA, D-34 provisional): política vigente por prioridad e historial de versiones. */
class PoliticaSlaController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', PoliticaSla::class);
        $versiones = PoliticaSla::query()->with('registradaPor:id,name')->orderByDesc('vigente_desde')->orderByDesc('id')->get();

        return view('tickets.sla', [
            // Vigente por ámbito (tickets, mantenimientos correctivos) y prioridad.
            'vigentes' => collect(RegistrarPoliticaSla::AMBITOS)->map(fn (string $e, string $ambito) => collect(Prioridad::cases())
                ->mapWithKeys(fn (Prioridad $p) => [$p->value => $versiones->first(fn ($v) => $v->ambito === $ambito && $v->prioridad === $p)])),
            'versiones' => $versiones,
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(Request $request, RegistrarPoliticaSla $registrar): RedirectResponse
    {
        Gate::authorize('create', PoliticaSla::class);
        $politica = $registrar->ejecutar($request->user(), $request->only(['ambito', 'prioridad', 'horas_respuesta', 'horas_resolucion', 'motivo', 'token_envio']));

        return redirect()->route('politicas-sla.index')->with('status', 'Plazos de '.mb_strtolower(RegistrarPoliticaSla::AMBITOS[$politica->ambito])." con prioridad {$politica->prioridad->etiqueta()} vigentes desde ahora. Lo que ya tenía prioridad conserva los anteriores.");
    }
}
