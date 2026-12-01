<?php

namespace App\Queries\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * B-18 (D-01 §1.2, D-07 §4.4.6): continuidad de tickets anteriores a la inactivación de su proceso. Un ticket que ya
 * existía cuando el proceso se inactivó puede completar su atención, verificación y cierre por las personas
 * autorizadas (asignación, rol y designación vigentes, revalidados en TicketPolicy). No habilita trabajo nuevo:
 * clasificar, asignar, reasignar, derivar o vincular siguen exigiendo proceso activo.
 *
 * El instante de inactivación es el último evento auditado `proceso.desactivado`. Sin ese evento (inactivación
 * anterior a la auditoría de B-12), el ticket se considera anterior porque no se registran tickets en procesos
 * inactivos (RegistrarTicket usa Proceso::seleccionablesPara).
 */
class ContinuidadTicket
{
    /** Actos de continuidad admitidos; cualquier otro acto exige proceso activo. */
    public const ACTOS = ['atencion_iniciada', 'seguimiento_registrado', 'resolucion_propuesta', 'verificacion_decidida', 'reabierto',
        'rectificacion_solicitada', 'rectificacion_decidida'];

    /** El proceso del ticket está activo, o el ticket es anterior a su inactivación vigente. */
    public function operable(Ticket $ticket): bool
    {
        return (bool) $ticket->proceso?->activo || $this->aplica($ticket);
    }

    /** El proceso está inactivo y el ticket existía antes de la inactivación vigente. */
    public function aplica(Ticket $ticket): bool
    {
        $proceso = $ticket->proceso;
        if ($proceso === null || $proceso->activo || $ticket->created_at === null) {
            return false;
        }
        $inactivado = $this->inactivadoEn((int) $proceso->id);

        return $inactivado === null || $ticket->created_at->lessThanOrEqualTo($inactivado);
    }

    public function inactivadoEn(int $procesoId): ?CarbonImmutable
    {
        $instante = DB::table('eventos_auditoria')->where('entidad_tipo', 'proceso')->where('entidad_id', $procesoId)
            ->where('accion', 'proceso.desactivado')->max('created_at');

        return $instante === null ? null : CarbonImmutable::parse($instante, 'UTC');
    }

    /**
     * Registra el acto de continuidad (actor, fecha, proceso y operación permitida en la acción). La regla aplicada es
     * D-01 §1.2; los textos del acto (resolución, motivo de devolución) quedan en sus propios registros.
     */
    public function registrar(RegistrarAuditoria $auditoria, Ticket $ticket, User $actor, string $acto): void
    {
        if (! in_array($acto, self::ACTOS, true)) {
            throw new \LogicException("Acto de continuidad no admitido: {$acto}.");
        }
        if ($this->aplica($ticket)) {
            $auditoria->registrarTicket('ticket.continuidad.'.$acto, $ticket, $actor, ['estado'], [
                'proceso_id' => (int) $ticket->proceso_id, 'estado' => $ticket->estado->value, 'version' => (int) $ticket->version,
            ]);
        }
    }
}
