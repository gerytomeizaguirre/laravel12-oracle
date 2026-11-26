<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ClasificarTicket
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, array $datos): Ticket
    {
        return DB::transaction(function () use ($actor, $ticket, $datos) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            Gate::forUser($actor)->authorize('classify', $ticket);
            if (in_array($ticket->estado, [EstadoTicket::PendienteVerificacion, EstadoTicket::Cerrado], true)) {
                throw ValidationException::withMessages(['tipo' => 'No se reclasifica un ticket en verificación o cerrado.']);
            }
            if ((int) $datos['version'] !== $ticket->version) {
                throw ValidationException::withMessages(['version' => 'El ticket cambió mientras lo revisabas. Actualiza la página.']);
            }
            $anterior = ['tipo' => $ticket->tipo->value, 'prioridad' => $ticket->prioridad?->value, 'estado' => $ticket->estado->value];
            if ($ticket->ordenCorrectiva()->exists() && $anterior['tipo'] !== $datos['tipo']) {
                throw ValidationException::withMessages(['tipo' => 'Un ticket con orden correctiva vinculada conserva su clasificación de falla.']);
            }
            $nuevoEstado = $ticket->estado === EstadoTicket::PendienteClasificacion
                ? EstadoTicket::PendienteAsignacion : $ticket->estado;
            if ($anterior['tipo'] === $datos['tipo'] && $anterior['prioridad'] === $datos['prioridad'] && $nuevoEstado === $ticket->estado) {
                throw ValidationException::withMessages(['prioridad' => 'No hay cambios en la clasificación.']);
            }
            $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $datos['version'])->update([
                'tipo' => $datos['tipo'], 'prioridad' => $datos['prioridad'], 'estado' => $nuevoEstado->value,
                'clasificado_por_id' => $actor->id, 'clasificado_at' => now(), 'version' => $ticket->version + 1, 'updated_at' => now(),
            ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['version' => 'Otra persona clasificó este ticket. Actualiza la página.']);
            }
            $ticket->refresh();
            $accion = $anterior['prioridad'] === null ? 'ticket.clasificado'
                : ($anterior['prioridad'] !== $datos['prioridad'] ? 'ticket.prioridad_modificada' : 'ticket.reclasificado');
            $this->auditoria->registrarTicket($accion,
                $ticket, $actor, ['tipo', 'prioridad', 'estado'], [
                    'tipo' => ['antes' => $anterior['tipo'], 'despues' => $ticket->tipo->value],
                    'prioridad' => ['antes' => $anterior['prioridad'], 'despues' => $ticket->prioridad->value],
                    'estado' => ['antes' => $anterior['estado'], 'despues' => $ticket->estado->value], 'version' => $ticket->version,
                ]);

            return $ticket;
        });
    }
}
