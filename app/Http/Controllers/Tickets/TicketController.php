<?php

namespace App\Http\Controllers\Tickets;

use App\Actions\Tickets\GestionTickets;
use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\TipoTicket;
use App\Http\Controllers\Controller;
use App\Models\Activo;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Support\Contabilidad\AlcanceCostos;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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
            ->with(['activo:id,codigo,nombre', 'infraestructura:id,codigo,nombre', 'creadoPor:id,name', 'mantenimiento:id,codigo,estado,activo_id', 'mantenimiento.activo:id,infraestructura_id']);
        if ($f['q'] ?? null) {
            $q = '%'.addcslashes($f['q'], '%_\\').'%';
            $consulta->where(fn ($b) => $b->where('codigo', 'like', $q)->orWhere('titulo', 'like', $q));
        }
        $consulta->when($f['estado'] ?? null, fn ($c, $e) => $c->where('estado', $e))
            ->when(($f['vista'] ?? null) === 'mios', fn ($c) => $c->where('creado_por_id', $actor->id))
            ->when(($f['vista'] ?? null) === 'por_decidir', fn ($c) => $c->whereIn('estado', [EstadoTicket::Registrado->value, EstadoTicket::EnEvaluacion->value]));

        $tickets = $consulta->orderByDesc('id')->paginate(20)->withQueryString();

        return view('tickets.index', [
            'tickets' => $tickets, 'filtros' => $f, 'estados' => EstadoTicket::cases(),
            'verCostos' => AlcanceCostos::veAlgo($actor), 'costos' => self::costos($actor, collect($tickets->items())),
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
        $ticket->load(['activo:id,codigo,nombre,infraestructura_id,activo', 'infraestructura:id,codigo,nombre', 'creadoPor:id,name',
            'evaluadoPor:id,name', 'mantenimiento:id,codigo,estado,responsable_id,activo_id', 'mantenimiento.activo:id,infraestructura_id']);
        $puedeDecidir = $request->user()->can('decidir', $ticket);

        return view('tickets.show', [
            'ticket' => $ticket, 'puedeDecidir' => $puedeDecidir, 'prioridades' => Prioridad::cases(),
            'costo' => self::costos($request->user(), collect([$ticket]))->get($ticket->id),
            'encargados' => $puedeDecidir ? $this->supervisoresDe($ticket, $request->user()) : collect(),
        ]);
    }

    /**
     * Costo del correctivo vigente de cada ticket (centavos), solo si el usuario puede ver los importes de ese
     * mantenimiento (Administrador; Supervisor en su alcance). El operador no recibe importes.
     *
     * @param  Collection<int, Ticket>  $tickets
     * @return Collection<int, int> ticket_id => centavos
     */
    private static function costos(User $actor, Collection $tickets): Collection
    {
        $visibles = $tickets->filter(fn (Ticket $t) => $t->mantenimiento && AlcanceCostos::veMantenimiento($actor, $t->mantenimiento));
        if ($visibles->isEmpty()) {
            return collect();
        }
        $porMantenimiento = app(CostosOperacion::class)->costoPorMantenimiento($actor, $visibles->pluck('mantenimiento_id')->all());

        return $visibles->mapWithKeys(fn (Ticket $t) => [$t->id => (int) ($porMantenimiento[(int) $t->mantenimiento_id] ?? 0)]);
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
            ->with('status', 'Correctivo '.$mantenimiento->codigo.' generado desde el ticket '.$ticket->codigo.'. Ya está aprobado: asigna sus tareas a los operadores.');
    }

    public function descartar(Request $request, Ticket $ticket): RedirectResponse
    {
        $v = $request->validateWithBag('descartar', ['motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->gestion->descartar($request->user(), $ticket, $v['motivo']);

        return back()->with('status', 'Ticket descartado.');
    }

    /** Otros Supervisores de la infraestructura del activo: el encargado del correctivo es siempre un Supervisor (ajuste del asesor). */
    private function supervisoresDe(Ticket $ticket, User $actor)
    {
        $infraestructura = $ticket->activo?->infraestructura_id;

        return $infraestructura === null ? collect() : User::query()
            ->whereKey(app(AlcanceInfraestructura::class)->idsSupervisores((int) $infraestructura, $actor))
            ->where('activo', true)->orderBy('name')->get(['id', 'name']);
    }
}
