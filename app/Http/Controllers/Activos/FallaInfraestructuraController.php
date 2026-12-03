<?php

namespace App\Http\Controllers\Activos;

use App\Actions\Tickets\RegistrarTicket;
use App\Enums\TipoTicket;
use App\Http\Controllers\Controller;
use App\Http\Requests\Activos\ReportarFallaSolicitud;
use App\Models\InfraestructuraCritica;
use App\Queries\Activos\ContextoFallaInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Fase 2: «Reportar falla» desde la ficha de una infraestructura crítica. Genera un ticket M7 de tipo falla (pendiente de
 * clasificación); no crea mantenimientos: el Supervisor lo clasifica, lo asigna y, si corresponde, deriva la orden
 * correctiva con su planificación y autorización técnica.
 */
class FallaInfraestructuraController extends Controller
{
    public function __construct(private ContextoFallaInfraestructura $contexto) {}

    public function create(Request $request, InfraestructuraCritica $infraestructura): View
    {
        Gate::authorize('reportarFalla', $infraestructura);
        $procesos = $this->contexto->procesos($request->user(), $infraestructura);

        return view('infraestructuras.reportar-falla', [
            'infraestructura' => $infraestructura->load(['area:id,nombre', 'subarea:id,nombre']),
            'procesos' => $procesos,
            'activos' => $this->contexto->activos($request->user(), $infraestructura, $procesos),
            'token' => (string) Str::uuid(),
        ]);
    }

    public function store(ReportarFallaSolicitud $request, InfraestructuraCritica $infraestructura, RegistrarTicket $registrar): RedirectResponse
    {
        $actor = $request->user();
        $v = $request->validated();
        $procesos = $this->contexto->procesos($actor, $infraestructura);
        $activo = $v['activo_id'] !== null ? $this->contexto->activos($actor, $infraestructura, $procesos)->firstWhere('id', (int) $v['activo_id']) : null;
        if ($v['activo_id'] !== null && $activo === null) {
            throw ValidationException::withMessages(['activo_id' => 'Selecciona un activo habilitado de esta infraestructura o deja el campo vacío.']);
        }
        // Con activo, el proceso es el del activo; sin activo, el único disponible o el elegido entre los del área.
        $procesoId = $activo?->proceso_id ?? ($procesos->count() === 1 ? $procesos->first()->id : $v['proceso_id']);
        if ($procesoId === null || ! $procesos->contains('id', (int) $procesoId)) {
            throw ValidationException::withMessages(['proceso_id' => 'Indica el proceso responsable de esta infraestructura.']);
        }
        $ticket = $registrar->ejecutar($actor, [
            'tipo' => TipoTicket::Falla->value, 'titulo' => $v['titulo'], 'descripcion' => $v['descripcion'],
            'proceso_id' => (int) $procesoId, 'subarea_id' => $activo?->subarea_id ?? $infraestructura->subarea_id,
            'activo_id' => $activo?->id, 'infraestructura_id' => $infraestructura->id, 'ticket_anterior_id' => null,
            'token_envio' => $v['token_envio'],
        ]);

        return redirect()->route('tickets.show', $ticket)
            ->with('status', "Falla reportada en el ticket {$ticket->codigo}. El Supervisor del área la revisará, la clasificará y decidirá si genera un mantenimiento correctivo.");
    }
}
