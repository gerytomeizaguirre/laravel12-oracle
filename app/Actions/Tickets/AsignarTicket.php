<?php

namespace App\Actions\Tickets;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AsignarTicket
{
    public function __construct(private RegistrarAuditoria $auditoria, private NotificarEvento $notificar) {}

    public function ejecutar(User $actor, Ticket $ticket, array $datos): Ticket
    {
        return DB::transaction(function () use ($actor, $ticket, $datos) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            Gate::forUser($actor)->authorize('assign', $ticket);
            if (in_array($ticket->estado, [EstadoTicket::PendienteVerificacion, EstadoTicket::Cerrado], true)) {
                throw ValidationException::withMessages(['responsable_id' => 'No se reasigna un ticket en verificación o cerrado.']);
            }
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
            $estadoAnterior = $ticket->estado;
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
            $cambioEstado = null;
            if ($estadoAnterior === EstadoTicket::EnAtencion) {
                $cambioEstado = $ticket->seguimientos()->forceCreate([
                    'user_id' => $actor->id, 'tipo' => TipoSeguimientoTicket::Estado,
                    'nota' => 'La reasignación devuelve el ticket a asignado; el nuevo responsable debe iniciar su atención.',
                    'estado_anterior' => EstadoTicket::EnAtencion, 'estado_nuevo' => EstadoTicket::Asignado,
                ]);
            }
            $this->auditoria->registrarTicket($reasignacion ? 'ticket.reasignado' : 'ticket.asignado', $ticket, $actor,
                ['responsable_id', 'estado', 'asignacion', ...($reasignacion ? ['motivo'] : [])], [
                    'responsable_id' => ['antes' => $anterior, 'despues' => $responsable->id],
                    'estado' => ['antes' => $estadoAnterior->value, 'despues' => $ticket->estado->value],
                    'asignacion_id' => $asignacion->id, 'seguimiento_id' => $cambioEstado?->id,
                    'version' => $ticket->version,
                ]);
            // M11.2: aviso al operador asignado; cada asignación (numerada) es una transición distinta.
            $this->notificar->despuesDelCommit('ticket.asignado', 'ticket', $ticket->id, 'asignacion-'.$asignacion->numero, [$responsable->id], $actor,
                "Se te asignó el ticket {$ticket->codigo}", mb_substr((string) $ticket->titulo, 0, 150));

            return $ticket;
        });
    }
}
