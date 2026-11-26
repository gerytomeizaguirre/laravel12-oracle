<?php

namespace App\Queries\Operaciones;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoRequisito;
use App\Enums\OrigenCorrectivo;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proyecto;
use App\Models\Ticket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/** Evalúa solo la relación explícita orden correctiva → ticket; no infiere incidencias de todo el proceso. */
class IncidenciasDeOrden implements ControlIncidenciasOrden
{
    public function __construct(private VigenciaResolucionTicket $vigencia) {}

    public function requisito(Operacion $operacion): RequisitoCierre
    {
        $etiqueta = 'Incidencias resueltas (M7)';
        try {
            if (! Schema::hasTable('tickets') || ! Schema::hasTable('resoluciones_ticket')
                || ! Schema::hasTable('verificaciones_ticket')) {
                return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                    'Falta el esquema de verificación M7.4; no puede comprobarse la relación de incidencias.');
            }
            $correctivo = OrdenCorrectiva::query()->where('operacion_id', $operacion->id)->first();
            // M8.1: la orden central de un proyecto no tiene todavía relación con tickets (M8.5); se explica, sin acreditar nada.
            if ($correctivo === null && Schema::hasTable('proyectos')
                && ($proyecto = Proyecto::query()->where('operacion_id', $operacion->id)->first(['id', 'codigo']))) {
                return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                    "Orden central del proyecto {$proyecto->codigo}: todavía no existe una relación verificable entre proyectos y tickets (se implementará en M8.5). No se presume que el proyecto carezca de incidencias.");
            }
            if ($correctivo === null) {
                return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                    'Esta orden general o preventiva no tiene una relación explícita de tickets modelada. No se presume que carezca de incidencias.');
            }
            if ($correctivo->origen === OrigenCorrectivo::Manual && $correctivo->ticket_id === null) {
                return self::resultado($etiqueta, EstadoRequisito::Cumplido,
                    'Consulta completa: este correctivo manual no tiene ticket vinculado en la relación explícita disponible.');
            }
            if ($correctivo->origen !== OrigenCorrectivo::Ticket || $correctivo->ticket_id === null) {
                return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                    'El origen y la referencia del correctivo no son coherentes.');
            }
            $ticket = Ticket::query()->find($correctivo->ticket_id);
            if (! $ticket || (int) $ticket->ordenCorrectiva?->operacion_id !== (int) $operacion->id) {
                return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                    'El ticket vinculado no existe o no corresponde a esta orden.');
            }
            $vigencia = $this->vigencia->cierreVigente($ticket);

            return self::resultado($etiqueta, $vigencia['estado'],
                "Ticket {$ticket->codigo}: {$vigencia['detalle']}");
        } catch (QueryException) {
            return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                'La consulta de incidencias relacionadas falló; no se acredita su ausencia.');
        }
    }

    private static function resultado(string $etiqueta, EstadoRequisito $estado, string $detalle): RequisitoCierre
    {
        return new RequisitoCierre('incidencias', $etiqueta, $estado, 'Incidencias (M7): '.$detalle);
    }
}
