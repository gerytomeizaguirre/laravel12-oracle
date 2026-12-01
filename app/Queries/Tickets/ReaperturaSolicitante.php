<?php

namespace App\Queries\Tickets;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoTicket;
use App\Models\Operacion;
use App\Models\Ticket;
use Carbon\CarbonInterface;

/**
 * B-19 (D-07 §4.2): condiciones de la reapertura que pide quien reportó un ticket cerrado. La usan la ficha, para
 * explicar el motivo, y SolicitarReaperturaTicket, que repite cada comprobación con el ticket y la orden bloqueados.
 *
 * - Plazo: `config('tickets.reapertura_solicitante.dias')` días de 24 horas desde `cerrado_at` (parámetro propuesto,
 *   pendiente de ratificar). Vencido, el solicitante registra un ticket nuevo vinculado al anterior.
 * - Orden relacionada finalizada (correctivo, orden central del proyecto vigente o orden general/preventiva vigente):
 *   no se reabre; también corresponde un ticket nuevo vinculado. La recepción histórica de esa orden no cambia.
 * - Proceso inactivo (B-18): solo se reabre si un responsable puede continuar la atención; clasificar exige proceso activo.
 */
class ReaperturaSolicitante
{
    public function __construct(private ContinuidadTicket $continuidad) {}

    public function plazoDias(): int
    {
        return max(0, (int) config('tickets.reapertura_solicitante.dias'));
    }

    public function venceEl(Ticket $ticket): ?CarbonInterface
    {
        return $ticket->cerrado_at?->copy()->addDays($this->plazoDias());
    }

    /** Orden relacionada vigente del ticket (una sola por la regla de derivación principal), o null. */
    public function ordenRelacionadaId(Ticket $ticket): ?int
    {
        $id = $ticket->ordenCorrectiva?->operacion_id
            ?? $ticket->proyectoVigente?->proyecto?->operacion_id
            ?? $ticket->ordenVigente?->operacion_id;

        return $id === null ? null : (int) $id;
    }

    /** Estado al que vuelve: a atención con su responsable, o a clasificación si se cerró sin intervención. */
    public function estadoDestino(Ticket $ticket): EstadoTicket
    {
        return $ticket->responsable_id !== null ? EstadoTicket::EnAtencion : EstadoTicket::PendienteClasificacion;
    }

    /**
     * Motivo por el que no procede la reapertura, o null. $orden es la orden relacionada ya bloqueada por la acción;
     * si se omite, se consulta. La identidad del solicitante y su acceso se comprueban en TicketPolicy.
     */
    public function impedimento(Ticket $ticket, ?Operacion $orden = null, bool $ordenConsultada = false): ?string
    {
        if ($ticket->estado !== EstadoTicket::Cerrado || $ticket->cerrado_at === null) {
            return 'Solo se puede pedir la reapertura de un ticket cerrado.';
        }
        if (now()->greaterThan($this->venceEl($ticket))) {
            return "El plazo de {$this->plazoDias()} días para pedir la reapertura terminó. Registra un ticket nuevo vinculado a este.";
        }
        if (! $ordenConsultada && ($id = $this->ordenRelacionadaId($ticket)) !== null) {
            $orden = Operacion::query()->find($id, ['id', 'estado']);
        }
        if ($orden?->estado === EstadoOperacion::Finalizada) {
            return 'La orden relacionada ya está finalizada: no se reabre este ticket. Registra un ticket nuevo vinculado a este.';
        }
        if (! $ticket->proceso?->activo && $this->estadoDestino($ticket) === EstadoTicket::PendienteClasificacion) {
            return 'El proceso está inactivo y el ticket no tiene un responsable que pueda continuar su atención.';
        }

        return null;
    }
}
