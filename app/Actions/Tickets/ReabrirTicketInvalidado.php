<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReabrirTicketInvalidado
{
    public function __construct(private VigenciaResolucionTicket $vigencia, private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, int $version, string $motivo): Ticket
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explica la reapertura con al menos cinco caracteres.']);
        }

        return DB::transaction(function () use ($actor, $ticket, $version, $motivo) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            Gate::forUser($actor)->authorize('reabrirResolucion', $ticket);
            if ($ticket->version !== $version || $ticket->estado !== EstadoTicket::Cerrado) {
                throw ValidationException::withMessages(['version' => 'El ticket ya cambió. Actualiza la página.']);
            }
            if ($this->vigencia->cierreVigente($ticket)['estado'] === EstadoRequisito::Cumplido) {
                throw ValidationException::withMessages(['motivo' => 'La verificación sigue vigente; esta reapertura solo corresponde a una conformidad invalidada.']);
            }
            $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $version)
                ->where('estado', EstadoTicket::Cerrado->value)->update([
                    'estado' => EstadoTicket::EnAtencion->value, 'cerrado_at' => null,
                    'version' => $version + 1, 'updated_at' => now(),
                ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['version' => 'Otra persona reabrió el ticket. Actualiza la página.']);
            }
            $seguimiento = $ticket->seguimientos()->forceCreate([
                'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                'tipo' => TipoSeguimientoTicket::Reapertura,
                'nota' => 'Reapertura tras perder vigencia la verificación anterior. Motivo: '.$motivo,
                'estado_anterior' => EstadoTicket::Cerrado, 'estado_nuevo' => EstadoTicket::EnAtencion,
            ]);
            $this->auditoria->registrarTicket('ticket.reabierto', $ticket, $actor,
                ['estado', 'seguimiento', 'motivo'], ['seguimiento_id' => $seguimiento->id, 'version' => $version + 1]);

            // B-18: acto de continuidad sobre un ticket anterior a la inactivación de su proceso.
            app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket, $actor, 'reabierto');

            return $ticket->refresh();
        });
    }
}
