<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class IniciarAtencionTicket
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, int $version): Ticket
    {
        return DB::transaction(function () use ($actor, $ticket, $version) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            Gate::forUser($actor)->authorize('iniciarAtencion', $ticket);
            if ($ticket->version !== $version) {
                throw ValidationException::withMessages(['version' => 'El ticket cambió mientras lo revisabas. Actualiza la página.']);
            }
            $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $version)
                ->where('estado', EstadoTicket::Asignado->value)->update([
                    'estado' => EstadoTicket::EnAtencion->value, 'version' => $version + 1, 'updated_at' => now(),
                ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['version' => 'Otra persona inició la atención. Actualiza la página.']);
            }
            $seguimiento = $ticket->seguimientos()->forceCreate([
                'user_id' => $actor->id, 'tipo' => TipoSeguimientoTicket::Estado,
                'nota' => 'Atención iniciada por el responsable asignado.',
                'estado_anterior' => EstadoTicket::Asignado, 'estado_nuevo' => EstadoTicket::EnAtencion,
            ]);
            $ticket->refresh();
            $this->auditoria->registrarTicket('ticket.atencion_iniciada', $ticket, $actor,
                ['estado', 'seguimiento'], ['estado' => ['antes' => EstadoTicket::Asignado->value,
                    'despues' => EstadoTicket::EnAtencion->value], 'seguimiento_id' => $seguimiento->id, 'version' => $ticket->version]);

            // B-18: acto de continuidad sobre un ticket anterior a la inactivación de su proceso.
            app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket, $actor, 'atencion_iniciada');

            return $ticket;
        });
    }
}
