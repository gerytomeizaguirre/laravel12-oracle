<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VinculoTicketOrden;
use App\Queries\Operaciones\IncidenciasOrdenGeneral;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * B-13: asocia un ticket clasificado y asignado con una orden general o preventiva del mismo proceso, subárea y activo
 * (relación principal única: ni correctivo ni proyecto). Idempotente por token_envio; la versión del ticket evita
 * decisiones sobre un estado anterior. Asociar no resuelve el ticket: su cierre exige resolución, recepción técnica
 * conforme de esta orden y verificación independiente (M7.4). Retirar conserva la fila con motivo.
 */
class VincularTicketOrden
{
    public function __construct(private RegistrarAuditoria $auditoria, private IncidenciasOrdenGeneral $incidencias) {}

    /** @param array{operacion_id: int, version: int, token_envio: string, motivo?: ?string} $datos */
    public function ejecutar(User $actor, Ticket $ticket, array $datos): VinculoTicketOrden
    {
        try {
            return DB::transaction(function () use ($actor, $ticket, $datos) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                $orden = Operacion::query()->lockForUpdate()->findOrFail($datos['operacion_id']);
                Gate::forUser($actor)->authorize('vincularOrden', [$ticket, $orden]);

                $porToken = VinculoTicketOrden::query()->where('token_envio', $datos['token_envio'])->first();
                if ($porToken !== null) {
                    if ($this->mismoEnvio($porToken, $ticket, $orden, $actor)) {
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
                if ($ticket->ordenCorrectiva()->exists() || $ticket->proyectoVigente()->exists()) {
                    throw ValidationException::withMessages(['ticket' => 'El ticket ya tiene una derivación principal (orden correctiva o proyecto).']);
                }
                $tipo = $this->incidencias->tipoOrden($orden);
                if ($tipo === null || $orden->estado->terminal() || ! $orden->proceso?->activo
                    || (int) $ticket->proceso_id !== (int) $orden->proceso_id
                    || self::id($ticket->subarea_id) !== self::id($orden->subarea_id)
                    || self::id($ticket->activo_id) !== self::id($orden->activo_id)) {
                    throw ValidationException::withMessages(['operacion_id' => 'La orden debe ser general o preventiva, no terminal y del mismo proceso, subárea y activo que el ticket.']);
                }
                // B-12: una estructura inactiva conserva sus asociaciones, pero no admite asociaciones nuevas.
                $areas = array_filter([self::id($orden->area_id), self::id($orden->proceso->area_id)]);
                if (($orden->subarea_id !== null && ! Subarea::query()->whereKey($orden->subarea_id)->lockForUpdate()->where('activo', true)->exists())
                    || Area::query()->whereKey($areas)->lockForUpdate()->where('activo', true)->count() !== count(array_unique($areas))) {
                    throw ValidationException::withMessages(['operacion_id' => 'El área o la subárea de la orden está inactiva y no admite asociaciones nuevas.']);
                }

                $anterior = $ticket->ordenVigente()->lockForUpdate()->first();
                if ($anterior !== null && (int) $anterior->operacion_id === (int) $orden->id) {
                    return $anterior;
                }
                $motivo = trim((string) ($datos['motivo'] ?? ''));
                if ($anterior !== null && mb_strlen($motivo) < 10) {
                    throw ValidationException::withMessages(['motivo' => 'Explica la rectificación con al menos 10 caracteres.']);
                }
                $this->incrementarVersion($ticket, (int) $datos['version']);
                if ($anterior !== null) {
                    $anterior->forceFill(['ticket_activo_id' => null, 'retirado_por_id' => $actor->id,
                        'retirado_at' => now(), 'motivo_retiro' => $motivo])->save();
                }
                $vinculo = $ticket->vinculosOrden()->forceCreate([
                    'operacion_id' => $orden->id, 'tipo_orden' => $tipo, 'ticket_activo_id' => $ticket->id,
                    'token_envio' => $datos['token_envio'], 'vinculado_por_id' => $actor->id,
                    'vinculado_at' => now(), 'motivo' => $anterior ? $motivo : null,
                ]);
                $this->auditoria->registrarTicket($anterior ? 'ticket.orden_rectificada' : 'ticket.orden_vinculada',
                    $ticket->fresh(), $actor, $anterior ? ['motivo'] : [], [
                        'operacion_id' => ['antes' => $anterior?->operacion_id, 'despues' => $orden->id],
                        'vinculo_id' => $vinculo->id, 'version' => $ticket->version + 1,
                    ]);

                return $vinculo;
            });
        } catch (UniqueConstraintViolationException) {
            $previa = VinculoTicketOrden::query()->where('token_envio', $datos['token_envio'])->first();
            $ticket = $ticket->fresh();
            if ($previa && $this->mismoEnvio($previa, $ticket, $previa->operacion, $actor)
                && Gate::forUser($actor)->allows('vincularOrden', [$ticket, $previa->operacion])) {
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
            $vinculo = $ticket->ordenVigente()->lockForUpdate()->first();
            if ($vinculo === null) {
                throw ValidationException::withMessages(['ticket' => 'El ticket ya no tiene una orden asociada. Actualiza la página.']);
            }
            Gate::forUser($actor)->authorize('vincularOrden', [$ticket, $vinculo->operacion]);
            // Una resolución en verificación o cerrada se corrige por reapertura o rectificación (D-07 §4.2 y §4.4.8).
            if (! in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true)) {
                throw ValidationException::withMessages(['ticket' => 'Una resolución en verificación o cerrada requiere el flujo institucional de reapertura o rectificación.']);
            }
            if ($ticket->version !== $version) {
                throw ValidationException::withMessages(['version' => 'El ticket cambió. Actualiza la página antes de desvincularlo.']);
            }
            $this->incrementarVersion($ticket, $version);
            $vinculo->forceFill(['ticket_activo_id' => null, 'retirado_por_id' => $actor->id,
                'retirado_at' => now(), 'motivo_retiro' => trim($motivo)])->save();
            $this->auditoria->registrarTicket('ticket.orden_desvinculada', $ticket->fresh(), $actor, ['motivo'], [
                'operacion_id' => ['antes' => $vinculo->operacion_id, 'despues' => null],
                'vinculo_id' => $vinculo->id, 'version' => $version + 1]);
        });
    }

    private function incrementarVersion(Ticket $ticket, int $version): void
    {
        $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $version)->update([
            'version' => $version + 1, 'updated_at' => now(),
        ]);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['version' => 'Otra persona modificó el ticket. Actualiza la página.']);
        }
    }

    private function mismoEnvio(VinculoTicketOrden $vinculo, Ticket $ticket, ?Operacion $orden, User $actor): bool
    {
        return (int) $vinculo->ticket_id === (int) $ticket->id && $orden !== null && (int) $vinculo->operacion_id === (int) $orden->id
            && $vinculo->retirado_at === null && (int) $vinculo->vinculado_por_id === (int) $actor->id;
    }

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
