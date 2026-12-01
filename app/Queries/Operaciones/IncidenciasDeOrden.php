<?php

namespace App\Queries\Operaciones;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoRequisito;
use App\Enums\OrigenCorrectivo;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proyecto;
use App\Models\Ticket;
use App\Models\VinculoTicketProyecto;
use App\Queries\Tickets\VigenciaResolucionTicket;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/** Evalúa relaciones explícitas de correctivos, proyectos y (B-13) órdenes generales o preventivas; no infiere incidencias de todo el proceso. */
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
            if ($correctivo !== null && Schema::hasTable('proyectos')
                && Proyecto::query()->where('operacion_id', $operacion->id)->exists()) {
                return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                    'La orden figura a la vez como correctivo y proyecto; la relación de incidencias no es íntegra.');
            }
            // M8.5: comprobar la tabla completa de asociaciones activas antes de acreditar ausencia de incidencias.
            if ($correctivo === null && Schema::hasTable('proyectos')
                && ($proyecto = Proyecto::query()->where('operacion_id', $operacion->id)->first(['id', 'codigo']))) {
                if (! Schema::hasTable('vinculos_ticket_proyecto') || $operacion->proceso_id === null) {
                    return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                        'Falta el esquema de asociaciones M8.5 o el proceso de la orden; no puede comprobarse el conjunto de tickets.');
                }
                if (VinculoTicketProyecto::query()->where('proyecto_id', $proyecto->id)
                    ->where(fn ($q) => $q->where(fn ($a) => $a->whereNull('ticket_activo_id')->whereNull('retirado_at'))
                        ->orWhere(fn ($a) => $a->whereNotNull('ticket_activo_id')->whereNotNull('retirado_at')))->exists()) {
                    return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                        'El historial de asociaciones contiene una fila con vigencia inconsistente.');
                }
                $vinculos = VinculoTicketProyecto::query()->where('proyecto_id', $proyecto->id)
                    ->whereNotNull('ticket_activo_id')->with('ticket')->get();
                if ($vinculos->isEmpty()) {
                    return self::resultado($etiqueta, EstadoRequisito::Cumplido,
                        "Consulta completa de asociaciones activas del proyecto {$proyecto->codigo}: no hay tickets relacionados en el alcance modelado.");
                }
                $pendientes = [];
                foreach ($vinculos as $vinculo) {
                    $ticket = $vinculo->ticket;
                    if (! $ticket || (int) $vinculo->ticket_activo_id !== (int) $ticket->id
                        || (int) $ticket->proceso_id !== (int) $operacion->proceso_id
                        || self::id($ticket->subarea_id) !== self::id($operacion->subarea_id)
                        || self::id($ticket->activo_id) !== self::id($operacion->activo_id)
                        || $ticket->ordenCorrectiva()->exists()) {
                        return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                            'Hay una asociación de incidencias inconsistente; no acredita la resolución.');
                    }
                    $vigencia = $this->vigencia->cierreVigente($ticket);
                    if ($vigencia['estado'] === EstadoRequisito::NoVerificable) {
                        return self::resultado($etiqueta, EstadoRequisito::NoVerificable,
                            'Una incidencia vinculada carece de verificación íntegra; debe revisarse en su expediente autorizado.');
                    }
                    if ($vigencia['estado'] !== EstadoRequisito::Cumplido) {
                        $pendientes[] = $ticket->id;
                    }
                }

                return self::resultado($etiqueta, $pendientes ? EstadoRequisito::Pendiente : EstadoRequisito::Cumplido,
                    $pendientes ? 'Hay incidencias relacionadas pendientes de cierre verificable.'
                        : "Todos los tickets relacionados con el proyecto {$proyecto->codigo} tienen cierre verificado vigente.");
            }
            if ($correctivo === null) {
                // B-13: órdenes generales y preventivas mediante la relación explícita vinculos_ticket_orden.
                [$estado, $detalle] = app(IncidenciasOrdenGeneral::class)->evaluar($operacion);

                return self::resultado($etiqueta, $estado, $detalle);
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

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
