<?php

namespace App\Actions\Proyectos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Models\Proyecto;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VinculoTicketProyecto;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class VincularTicketProyecto
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param array{proyecto_id: int, version: int, token_envio: string, motivo?: string} $datos */
    public function ejecutar(User $actor, Ticket $ticket, array $datos): VinculoTicketProyecto
    {
        try {
            return DB::transaction(function () use ($actor, $ticket, $datos) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                $proyecto = Proyecto::query()->with('operacion')->lockForUpdate()->findOrFail($datos['proyecto_id']);
                Gate::forUser($actor)->authorize('vincularProyecto', [$ticket, $proyecto]);

                $porToken = VinculoTicketProyecto::query()->where('token_envio', $datos['token_envio'])->first();
                if ($porToken !== null) {
                    if ((int) $porToken->ticket_id === (int) $ticket->id && (int) $porToken->proyecto_id === (int) $proyecto->id
                        && $porToken->retirado_at === null && (int) $porToken->vinculado_por_id === (int) $actor->id) {
                        return $porToken;
                    }
                    throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó para otra asociación.']);
                }

                if ((int) $ticket->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El ticket cambió. Actualiza la página antes de asociarlo.']);
                }
                if (! in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true)
                    || $ticket->clasificado_at === null || $ticket->prioridad === null || $ticket->responsable_id === null
                    || ! $ticket->responsable?->activo || ! $ticket->proceso->tieneAccesoExplicito($ticket->responsable)) {
                    throw ValidationException::withMessages(['ticket' => 'El ticket debe estar clasificado y asignado a un responsable activo y autorizado.']);
                }
                if ($ticket->ordenCorrectiva()->exists()) {
                    throw ValidationException::withMessages(['ticket' => 'El ticket ya originó una orden correctiva; no puede derivarse también al proyecto.']);
                }
                // B-13: una sola relación principal por ticket.
                if ($ticket->ordenVigente()->exists()) {
                    throw ValidationException::withMessages(['ticket' => 'El ticket ya está asociado a una orden general o preventiva; retira esa asociación con motivo antes de asociarlo al proyecto.']);
                }
                $orden = $proyecto->operacion;
                if ($orden->estado->terminal() || ! $orden->proceso?->activo
                    || (int) $ticket->proceso_id !== (int) $orden->proceso_id
                    || self::id($ticket->subarea_id) !== self::id($orden->subarea_id)
                    || self::id($ticket->activo_id) !== self::id($orden->activo_id)) {
                    throw ValidationException::withMessages(['proyecto_id' => 'El proyecto no admite asociaciones o su proceso, subárea o activo no coincide con el ticket.']);
                }

                $anterior = $ticket->proyectoVigente()->lockForUpdate()->first();
                if ($anterior !== null && (int) $anterior->proyecto_id === (int) $proyecto->id) {
                    return $anterior;
                }
                if ($anterior !== null && mb_strlen(trim((string) ($datos['motivo'] ?? ''))) < 10) {
                    throw ValidationException::withMessages(['motivo' => 'Explica la rectificación con al menos 10 caracteres.']);
                }
                $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $datos['version'])->update([
                    'version' => $ticket->version + 1, 'updated_at' => now(),
                ]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona modificó el ticket. Actualiza la página.']);
                }
                if ($anterior !== null) {
                    $anterior->forceFill(['ticket_activo_id' => null, 'retirado_por_id' => $actor->id,
                        'retirado_at' => now(), 'motivo_retiro' => trim($datos['motivo'])])->save();
                }
                $vinculo = $ticket->vinculosProyecto()->forceCreate([
                    'proyecto_id' => $proyecto->id, 'ticket_activo_id' => $ticket->id,
                    'token_envio' => $datos['token_envio'], 'vinculado_por_id' => $actor->id,
                    'vinculado_at' => now(), 'motivo' => $anterior ? trim($datos['motivo']) : null,
                ]);
                $this->auditoria->registrarTicket($anterior ? 'ticket.proyecto_rectificado' : 'ticket.proyecto_vinculado',
                    $ticket->fresh(), $actor, ['proyecto_id', ...($anterior ? ['motivo'] : [])], [
                        'proyecto_id' => ['antes' => $anterior?->proyecto_id, 'despues' => $proyecto->id],
                        'vinculo_id' => $vinculo->id, 'version' => $ticket->version + 1,
                    ]);

                return $vinculo;
            });
        } catch (UniqueConstraintViolationException) {
            $previa = VinculoTicketProyecto::query()->where('token_envio', $datos['token_envio'])->first();
            if ($previa && (int) $previa->ticket_id === (int) $ticket->id
                && (int) $previa->proyecto_id === (int) $datos['proyecto_id'] && $previa->retirado_at === null
                && (int) $previa->vinculado_por_id === (int) $actor->id
                && Gate::forUser($actor)->allows('vincularProyecto', [$ticket->fresh(), $previa->proyecto])) {
                return $previa;
            }
            throw ValidationException::withMessages(['version' => 'Otra persona asoció este ticket. Actualiza la página.']);
        } catch (\Throwable $error) {
            if (str_contains(strtolower($error->getMessage()), 'database is locked')) {
                throw ValidationException::withMessages(['version' => 'Otra persona está asociando el ticket. Actualiza la página.']);
            }
            throw $error;
        }
    }

    public function retirar(User $actor, Ticket $ticket, int $version, string $motivo): void
    {
        if (mb_strlen(trim($motivo)) < 10) {
            throw ValidationException::withMessages(['motivo' => 'Explica la desvinculación con al menos 10 caracteres.']);
        }
        DB::transaction(function () use ($actor, $ticket, $version, $motivo) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $vinculo = $ticket->proyectoVigente()->lockForUpdate()->first();
            if ($vinculo === null) {
                throw ValidationException::withMessages(['ticket' => 'El ticket ya no tiene un proyecto activo. Actualiza la página.']);
            }
            Gate::forUser($actor)->authorize('vincularProyecto', [$ticket, $vinculo->proyecto]);
            if (! in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true)) {
                throw ValidationException::withMessages(['ticket' => 'Una resolución en verificación o cerrada requiere un flujo institucional de corrección.']);
            }
            if ($ticket->version !== $version) {
                throw ValidationException::withMessages(['version' => 'El ticket cambió. Actualiza la página antes de desvincularlo.']);
            }
            $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $version)->update([
                'version' => $version + 1, 'updated_at' => now(),
            ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['version' => 'Otra persona modificó el ticket. Actualiza la página.']);
            }
            $vinculo->forceFill(['ticket_activo_id' => null, 'retirado_por_id' => $actor->id,
                'retirado_at' => now(), 'motivo_retiro' => trim($motivo)])->save();
            $this->auditoria->registrarTicket('ticket.proyecto_desvinculado', $ticket->fresh(), $actor,
                ['proyecto_id', 'motivo'], ['proyecto_id' => ['antes' => $vinculo->proyecto_id, 'despues' => null],
                    'vinculo_id' => $vinculo->id, 'version' => $version + 1]);
        });
    }

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
