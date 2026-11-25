<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AsignarTicket
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, array $datos): Ticket
    {
        return DB::transaction(function () use ($actor, $ticket, $datos) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            Gate::forUser($actor)->authorize('assign', $ticket);
            if ((int) $datos['version'] !== $ticket->version) {
                throw ValidationException::withMessages(['version' => 'El ticket cambió mientras lo revisabas. Actualiza la página.']);
            }
            if ($ticket->estado === EstadoTicket::PendienteClasificacion || $ticket->prioridad === null) {
                throw ValidationException::withMessages(['responsable_id' => 'Primero clasifica el ticket.']);
            }
            $responsable = User::query()->whereKey($datos['responsable_id'])->where('activo', true)->lockForUpdate()->first();
            if (! $responsable || $responsable->rolDefinido() !== Rol::Operador
                || (int) $responsable->area_id !== (int) $ticket->proceso->area_id
                || ! $ticket->proceso->tieneAccesoExplicito($responsable)) {
                throw ValidationException::withMessages(['responsable_id' => 'Selecciona un operador activo del área y proceso autorizados.']);
            }
            if ((int) $ticket->responsable_id === $responsable->id) {
                throw ValidationException::withMessages(['responsable_id' => 'El operador ya es responsable de este ticket.']);
            }
            $reasignacion = $ticket->responsable_id !== null;
            if ($reasignacion && mb_strlen(trim((string) ($datos['motivo'] ?? ''))) < 10) {
                throw ValidationException::withMessages(['motivo' => 'Explica la reasignación con al menos 10 caracteres.']);
            }
            $anterior = $ticket->responsable_id;
            $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $datos['version'])->update([
                'responsable_id' => $responsable->id, 'estado' => EstadoTicket::Asignado->value,
                'version' => $ticket->version + 1, 'updated_at' => now(),
            ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['version' => 'Otra persona asignó este ticket. Actualiza la página.']);
            }
            $asignacion = $ticket->asignaciones()->forceCreate([
                'numero' => $ticket->asignaciones()->max('numero') + 1,
                'responsable_anterior_id' => $anterior, 'responsable_id' => $responsable->id,
                'asignado_por_id' => $actor->id, 'motivo' => $reasignacion ? trim($datos['motivo']) : null,
            ]);
            $ticket->refresh();
            $this->auditoria->registrarTicket($reasignacion ? 'ticket.reasignado' : 'ticket.asignado', $ticket, $actor,
                ['responsable_id', 'estado', 'asignacion', ...($reasignacion ? ['motivo'] : [])], [
                    'responsable_id' => ['antes' => $anterior, 'despues' => $responsable->id],
                    'estado' => ['antes' => EstadoTicket::PendienteAsignacion->value, 'despues' => $ticket->estado->value],
                    'asignacion_id' => $asignacion->id, 'version' => $ticket->version,
                ]);

            return $ticket;
        });
    }
}
