<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\GestionTickets;
use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\TipoTicket;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Tickets (versión reducida): listado, registro sobre un activo (también desde su QR) y decisión del Supervisor. */
class TicketController extends Controller
{
    public function __construct(private GestionTickets $gestion) {}

    public function index(Request $request): View
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'estado' => ['nullable', Rule::enum(EstadoTicket::class)],
            'vista' => ['nullable', Rule::in(['mios', 'por_decidir'])],
        ]);
        $actor = $request->user();
        $consulta = Ticket::query()->visiblePara($actor)
            ->with(['activo:id,codigo,nombre', 'infraestructura:id,codigo,nombre', 'creadoPor:id,name', 'mantenimiento:id,codigo,estado']);
        if ($f['q'] ?? null) {
            $q = '%'.addcslashes($f['q'], '%_\\').'%';
            $consulta->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('titulo', 'like', $q));
        }
        $consulta->when($f['estado'] ?? null, fn ($c, $e) => $c->where('estado', $e))
            ->when(($f['vista'] ?? null) === 'mios', fn ($c) => $c->where('creado_por_id', $actor->id))
            ->when(($f['vista'] ?? null) === 'por_decidir', fn ($c) => $c->whereIn('estado', [EstadoTicket::Registrado->value, EstadoTicket::EnEvaluacion->value]));

        return view('tickets.index', [
            'tickets' => $consulta->orderByDesc('id')->paginate(20)->withQueryString(),
            'filtros' => $f, 'estados' => EstadoTicket::cases(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Ticket::class);
        $activos = Activo::query()->visiblePara($request->user())->where('activo', true)
            ->with('infraestructura:id,codigo,nombre')->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'infraestructura_id']);
        $elegido = $request->integer('activo') ?: null;

        return view('tickets.crear', [
            'activos' => $activos, 'tipos' => TipoTicket::cases(),
            'activoElegido' => $activos->contains('id', $elegido) ? $elegido : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'activo_id' => ['required', 'integer', 'min:1'], 'tipo' => ['required', Rule::enum(TipoTicket::class)],
            'titulo' => ['required', 'string', 'min:5', 'max:150'], 'descripcion' => ['required', 'string', 'min:10', 'max:2000'],
            'token_envio' => ['nullable', 'uuid'],
        ]);
        $ticket = $this->gestion->registrar($request->user(), $v + ['token_envio' => $v['token_envio'] ?? (string) Str::uuid()]);

        return redirect()->route('tickets.show', $ticket)->with('status', 'Ticket '.$ticket->codigo.' registrado. El Supervisor de la infraestructura lo evaluará.');
    }

    public function show(Request $request, Ticket $ticket): View
    {
        Gate::authorize('view', $ticket);
        $ticket->load(['activo:id,codigo,nombre,infraestructura_id,proceso_id,subarea_id,activo', 'infraestructura:id,codigo,nombre', 'creadoPor:id,name',
            'evaluadoPor:id,name', 'mantenimiento:id,codigo,estado,responsable_id']);
        $puedeDecidir = $request->user()->can('decidir', $ticket);

        return view('tickets.show', [
            'ticket' => $ticket, 'puedeDecidir' => $puedeDecidir, 'prioridades' => Prioridad::cases(),
            'operadores' => $puedeDecidir ? $this->operadoresDe($ticket) : collect(),
        ]);
    }

    public function evaluar(Request $request, Ticket $ticket): RedirectResponse
    {
        $this->gestion->evaluar($request->user(), $ticket);

        return back()->with('status', 'Ticket en evaluación.');
    }

    public function correctivo(Request $request, Ticket $ticket): RedirectResponse
    {
        $v = $request->validateWithBag('correctivo', [
            'fecha_programada' => ['required', 'date_format:Y-m-d'], 'prioridad' => ['nullable', Rule::enum(Prioridad::class)],
            'responsable_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $mantenimiento = $this->gestion->generarCorrectivo($request->user(), $ticket, $v);

        return redirect()->route('mantenimientos.show', $mantenimiento)
            ->with('status', 'Correctivo '.$mantenimiento->codigo.' generado desde el ticket '.$ticket->codigo.'. Define sus tareas y apruébalo.');
    }

    public function descartar(Request $request, Ticket $ticket): RedirectResponse
    {
        $v = $request->validateWithBag('descartar', ['motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->gestion->descartar($request->user(), $ticket, $v['motivo']);

        return back()->with('status', 'Ticket descartado.');
    }

    /** Operadores que trabajan en la infraestructura del activo (base o préstamo vigente), para el responsable. */
    private function operadoresDe(Ticket $ticket)
    {
        $infraestructura = $ticket->activo?->infraestructura_id;
        $alcance = app(AlcanceInfraestructura::class);

        return User::query()->where('activo', true)->where('rol', Rol::Operador->value)->orderBy('name')->get(['id', 'name', 'rol', 'infraestructura_base_id'])
            ->filter(fn (User $u) => ($infraestructura !== null && in_array((int) $infraestructura, $alcance->deTrabajo($u), true))
                // Transición: también el criterio anterior por proceso asignado (como GestionMantenimientos::operadorApto).
                || ($ticket->activo !== null && $u->tieneProcesoAsignado((int) $ticket->activo->proceso_id)))->values();
    }
}
