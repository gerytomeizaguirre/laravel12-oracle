<?php

namespace App\Queries\Operaciones;

use App\Enums\EstadoRequisito;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proyecto;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VinculoTicketOrden;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Illuminate\Support\Facades\Schema;

/**
 * B-13 (D-07 §4.1): incidencias de órdenes generales y preventivas mediante la relación explícita
 * vinculos_ticket_orden. Con el conjunto de asociaciones activas íntegro, la consulta es completa: sin tickets
 * asociados se acredita la ausencia; con tickets, cada uno debe tener cierre verificado vigente. Cualquier
 * incoherencia deja el requisito «no verificable», que también bloquea. El estado de la orden nunca resuelve un ticket.
 */
class IncidenciasOrdenGeneral
{
    public function __construct(private VigenciaResolucionTicket $vigencia) {}

    /** general, preventiva o null si la orden es correctiva o de proyecto (tienen su propia relación). */
    public function tipoOrden(Operacion $operacion): ?string
    {
        if (OrdenCorrectiva::query()->where('operacion_id', $operacion->id)->exists()
            || (Schema::hasTable('proyectos') && Proyecto::query()->where('operacion_id', $operacion->id)->exists())) {
            return null;
        }

        return OcurrenciaMantenimiento::query()->where('operacion_id', $operacion->id)->exists()
            ? VinculoTicketOrden::PREVENTIVA : VinculoTicketOrden::GENERAL;
    }

    /** @return array{0: EstadoRequisito, 1: string} */
    public function evaluar(Operacion $operacion): array
    {
        $tipo = $this->tipoOrden($operacion);
        if ($tipo === null) {
            return [EstadoRequisito::NoVerificable, 'La orden no es general ni preventiva; su relación de incidencias es otra.'];
        }
        $etiqueta = mb_strtolower(VinculoTicketOrden::etiquetaTipo($tipo));
        if (! Schema::hasTable('vinculos_ticket_orden') || $operacion->proceso_id === null) {
            return [EstadoRequisito::NoVerificable, "Falta el esquema de asociaciones B-13 o el proceso de esta {$etiqueta}; no se presume que carezca de incidencias."];
        }
        $filas = VinculoTicketOrden::query()->where('operacion_id', $operacion->id);
        if ((clone $filas)->where(fn ($q) => $q->where(fn ($a) => $a->whereNull('ticket_activo_id')->whereNull('retirado_at'))
            ->orWhere(fn ($a) => $a->whereNotNull('ticket_activo_id')->whereNotNull('retirado_at'))
            ->orWhere('tipo_orden', '!=', $tipo))->exists()) {
            return [EstadoRequisito::NoVerificable, 'El historial de asociaciones de incidencias contiene una fila inconsistente o de otro tipo de orden.'];
        }
        $vinculos = (clone $filas)->whereNotNull('ticket_activo_id')->with(['ticket.ordenCorrectiva', 'ticket.proyectoVigente'])->get();
        if ($vinculos->isEmpty()) {
            return [EstadoRequisito::Cumplido, "Consulta completa de asociaciones activas de la {$etiqueta} {$operacion->codigo}: no hay tickets relacionados."];
        }
        $pendientes = 0;
        foreach ($vinculos as $vinculo) {
            $ticket = $vinculo->ticket;
            if (! $this->coherente($ticket, $operacion, (int) $vinculo->ticket_activo_id)) {
                return [EstadoRequisito::NoVerificable, 'Hay una asociación de incidencias inconsistente; no acredita la resolución.'];
            }
            $vigencia = $this->vigencia->cierreVigente($ticket);
            if ($vigencia['estado'] === EstadoRequisito::NoVerificable) {
                return [EstadoRequisito::NoVerificable, 'Una incidencia asociada carece de verificación íntegra; debe revisarse en su expediente autorizado.'];
            }
            if ($vigencia['estado'] !== EstadoRequisito::Cumplido) {
                $pendientes++;
            }
        }

        return $pendientes > 0
            ? [EstadoRequisito::Pendiente, "Hay {$pendientes} ".($pendientes === 1 ? 'incidencia asociada pendiente' : 'incidencias asociadas pendientes').' de cierre verificado.']
            : [EstadoRequisito::Cumplido, "Todos los tickets asociados a la {$etiqueta} {$operacion->codigo} tienen cierre verificado vigente."];
    }

    /** Ticket existente, del mismo proceso, subárea y activo, sin otra derivación principal (correctivo o proyecto). */
    public function coherente(?Ticket $ticket, Operacion $operacion, int $ticketActivoId): bool
    {
        return $ticket !== null && $ticketActivoId === (int) $ticket->id
            && (int) $ticket->proceso_id === (int) $operacion->proceso_id
            && self::id($ticket->subarea_id) === self::id($operacion->subarea_id)
            && self::id($ticket->activo_id) === self::id($operacion->activo_id)
            && $ticket->ordenCorrectiva === null && $ticket->proyectoVigente === null;
    }

    /**
     * Datos para la ficha de la orden: solo se individualizan los tickets que la cuenta puede consultar; del resto
     * solo se informa la cantidad (como las reservas de M9.4).
     *
     * @return array<string, mixed>|null
     */
    public function paraVista(Operacion $operacion, User $actor): ?array
    {
        $tipo = $this->tipoOrden($operacion);
        if ($tipo === null || ! Schema::hasTable('vinculos_ticket_orden')) {
            return null;
        }
        $todos = VinculoTicketOrden::query()->where('operacion_id', $operacion->id)
            ->with(['ticket.proceso', 'vinculadoPor:id,name', 'retiradoPor:id,name'])->orderBy('id')->get();
        $visibles = $todos->filter(fn (VinculoTicketOrden $v) => $v->ticket !== null && $actor->can('view', $v->ticket));
        [$estado, $detalle] = $this->evaluar($operacion);

        return [
            'tipo' => $tipo,
            'etiqueta' => VinculoTicketOrden::etiquetaTipo($tipo),
            'vigentes' => $visibles->whereNotNull('ticket_activo_id')->values(),
            'retiradas' => $visibles->whereNull('ticket_activo_id')->values(),
            'ocultas' => $todos->whereNotNull('ticket_activo_id')->count() - $visibles->whereNotNull('ticket_activo_id')->count(),
            'estado' => $estado,
            'detalle' => $detalle,
            'puedeRegistrar' => ! $operacion->estado->terminal() && $actor->can('create', Ticket::class),
        ];
    }

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
