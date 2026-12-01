<?php

namespace App\Queries\Tickets;

use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\OrigenCorrectivo;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\ResolucionTicket;
use App\Models\RevisionIntervencion;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Operaciones\ConformidadOrden;
use App\Queries\Operaciones\IncidenciasOrdenGeneral;
use App\Queries\Operaciones\IndependenciaRevisor;

/**
 * M7.4: validez de la resolución de un ticket. Comprueba la integridad de la relación ticket → orden correctiva,
 * la recepción técnica conforme y vigente de la orden y la independencia del verificador. Lo usan la acción de
 * verificación, la ficha del ticket y el control de incidencias de M5 (IncidenciasDeOrden).
 */
class VigenciaResolucionTicket
{
    public function __construct(private ConformidadOrden $conformidad) {}

    /** @return array{estado: EstadoRequisito, detalle: string, recepcion: ?RecepcionOrden} */
    public function requisitoTecnico(Ticket $ticket): array
    {
        $correctivo = $ticket->ordenCorrectiva;
        $vinculo = $ticket->proyectoVigente;
        if ($vinculo !== null) {
            $proyecto = $vinculo->proyecto;
            $ordenProyecto = $proyecto?->operacion;
            if ($correctivo !== null || $ordenProyecto === null || (int) $vinculo->ticket_activo_id !== (int) $ticket->id
                || (int) $ordenProyecto->proceso_id !== (int) $ticket->proceso_id
                || self::id($ordenProyecto->subarea_id) !== self::id($ticket->subarea_id)
                || self::id($ordenProyecto->activo_id) !== self::id($ticket->activo_id)) {
                return ['estado' => EstadoRequisito::NoVerificable, 'detalle' => 'La asociación ticket-proyecto es inconsistente.', 'recepcion' => null];
            }
            if ($ordenProyecto->estado === EstadoOperacion::Cancelada) {
                return ['estado' => EstadoRequisito::Pendiente, 'detalle' => 'El proyecto cancelado no acredita la solución.', 'recepcion' => null];
            }
            $recepcionProyecto = $this->conformidad->ultimaRecepcion($ordenProyecto);
            if (! $this->recepcionVigente($ordenProyecto, $recepcionProyecto)) {
                return ['estado' => EstadoRequisito::Pendiente,
                    'detalle' => 'El proyecto no tiene recepción técnica global conforme y vigente para acreditar la solución del ticket.',
                    'recepcion' => $recepcionProyecto];
            }

            return ['estado' => EstadoRequisito::Cumplido,
                'detalle' => 'La orden central del proyecto tiene recepción técnica conforme y vigente.',
                'recepcion' => $recepcionProyecto];
        }
        // B-13: asociación con una orden general o preventiva; la solución la acredita la recepción de esa misma orden.
        $vinculoOrden = $ticket->ordenVigente;
        if ($vinculoOrden !== null) {
            $orden = $vinculoOrden->operacion;
            if ($correctivo !== null || $orden === null || (int) $vinculoOrden->ticket_activo_id !== (int) $ticket->id
                || app(IncidenciasOrdenGeneral::class)->tipoOrden($orden) !== $vinculoOrden->tipo_orden
                || (int) $orden->proceso_id !== (int) $ticket->proceso_id
                || self::id($orden->subarea_id) !== self::id($ticket->subarea_id) || self::id($orden->activo_id) !== self::id($ticket->activo_id)) {
                return ['estado' => EstadoRequisito::NoVerificable, 'detalle' => 'La asociación entre el ticket y la orden general o preventiva no es íntegra.', 'recepcion' => null];
            }
            if ($orden->estado === EstadoOperacion::Cancelada) {
                return ['estado' => EstadoRequisito::Pendiente, 'detalle' => "La orden {$orden->codigo} está cancelada y no acredita la solución.", 'recepcion' => null];
            }
            $recepcionOrden = $this->conformidad->ultimaRecepcion($orden);
            if (! $this->recepcionVigente($orden, $recepcionOrden)) {
                return ['estado' => EstadoRequisito::Pendiente, 'detalle' => "La orden {$orden->codigo} no tiene recepción técnica conforme y vigente que acredite la solución.", 'recepcion' => $recepcionOrden];
            }

            return ['estado' => EstadoRequisito::Cumplido, 'detalle' => "Recepción técnica n.º {$recepcionOrden->numero} conforme y vigente de la orden {$orden->codigo}.", 'recepcion' => $recepcionOrden];
        }
        if ($correctivo === null) {
            return ['estado' => EstadoRequisito::Cumplido, 'detalle' => 'El ticket no tiene orden correctiva vinculada.', 'recepcion' => null];
        }
        $orden = $correctivo->operacion;
        if ($orden === null || $correctivo->origen !== OrigenCorrectivo::Ticket || (int) $correctivo->ticket_id !== (int) $ticket->id
            || (int) $orden->proceso_id !== (int) $ticket->proceso_id
            || self::id($orden->subarea_id) !== self::id($ticket->subarea_id) || self::id($orden->activo_id) !== self::id($ticket->activo_id)) {
            return ['estado' => EstadoRequisito::NoVerificable, 'detalle' => 'La relación entre el ticket y la orden correctiva no es íntegra o su alcance cambió.', 'recepcion' => null];
        }
        if ($orden->estado === EstadoOperacion::Cancelada) {
            return ['estado' => EstadoRequisito::Pendiente, 'detalle' => "La orden correctiva {$orden->codigo} está cancelada y no acredita una reparación.", 'recepcion' => null];
        }
        $recepcion = $this->conformidad->ultimaRecepcion($orden);
        if (! $this->recepcionVigente($orden, $recepcion)) {
            return ['estado' => EstadoRequisito::Pendiente, 'detalle' => "La orden correctiva {$orden->codigo} no tiene recepción técnica conforme y vigente.", 'recepcion' => $recepcion];
        }

        return ['estado' => EstadoRequisito::Cumplido, 'detalle' => "Recepción técnica n.º {$recepcion->numero} conforme y vigente de la orden {$orden->codigo}.", 'recepcion' => $recepcion];
    }

    /**
     * La conformidad de M5.4 exige la orden en revisión. Una orden ya finalizada conserva su recepción conforme
     * si el trabajo certificado no cambió; así el cierre de la orden no invalida el ticket que lo permitió.
     */
    private function recepcionVigente(Operacion $orden, ?RecepcionOrden $recepcion): bool
    {
        if ($orden->estado === EstadoOperacion::Finalizada) {
            return $recepcion?->estado === EstadoRecepcion::Conforme
                && $recepcion->huella_decision === $this->conformidad->huellaEjecucion($orden);
        }

        return $this->conformidad->conformidadVigente($orden, $recepcion);
    }

    /** @return array{estado: EstadoRequisito, detalle: string} */
    public function cierreVigente(Ticket $ticket): array
    {
        if ($ticket->estado !== EstadoTicket::Cerrado || $ticket->cerrado_at === null) {
            return ['estado' => EstadoRequisito::Pendiente, 'detalle' => 'El ticket no está cerrado con una verificación conforme ('.mb_strtolower($ticket->estado->etiqueta()).').'];
        }
        $resolucion = $ticket->resoluciones()->orderByDesc('numero')->first();
        $verificacion = $resolucion?->verificacion;
        if (! $verificacion || $verificacion->decision !== DecisionVerificacionTicket::Conforme
            || $verificacion->rectificada()
            || (int) $verificacion->ticket_id !== (int) $ticket->id
            || (int) $verificacion->verificada_por_id === (int) $resolucion->propuesta_por_id) {
            return ['estado' => EstadoRequisito::NoVerificable, 'detalle' => 'Falta una verificación independiente e íntegra de la última resolución.'];
        }
        $tecnico = $this->requisitoTecnico($ticket);
        if ($tecnico['estado'] !== EstadoRequisito::Cumplido) {
            return ['estado' => $tecnico['estado'], 'detalle' => $tecnico['detalle']];
        }
        if (($ticket->ordenCorrectiva !== null || $ticket->proyectoVigente !== null || $ticket->ordenVigente !== null)
            && ((int) $verificacion->recepcion_orden_id !== (int) $tecnico['recepcion']?->id
            || $verificacion->huella_recepcion !== $tecnico['recepcion']?->huella_decision)) {
            return ['estado' => EstadoRequisito::Pendiente, 'detalle' => 'La recepción técnica vigente ya no es la que se verificó al cerrar el ticket.'];
        }

        return ['estado' => EstadoRequisito::Cumplido, 'detalle' => 'Ticket cerrado con verificación independiente vigente.'];
    }

    /**
     * Motivo por el que la cuenta no puede verificar la propuesta, o null si es independiente. Excluye a quien
     * atendió o propuso, al supervisor y ejecutores de la orden vinculada y a quien registró, corrigió o ejecutó su
     * intervención técnica. El rol (incluido Administrador) no exime de esta regla.
     */
    public function impedimentoVerificacion(User $actor, Ticket $ticket, ResolucionTicket $resolucion): ?string
    {
        $id = (int) $actor->id;
        // B-28: quien emitió una verificación de esta propuesta que quedó rectificada (en cualquier ciclo anterior)
        // no vuelve a verificarla ni decide sobre sus ciclos posteriores.
        if ($resolucion->verificaciones()->where('verificada_por_id', $id)
            ->whereHas('rectificaciones', fn ($q) => $q->where('estado', EstadoRectificacionTicket::Autorizada->value))->exists()) {
            return 'Quien emitió la verificación rectificada no puede verificarla nuevamente.';
        }
        if ((int) $resolucion->propuesta_por_id === $id || (int) $ticket->responsable_id === $id) {
            return 'Quien atendió el ticket o propuso la resolución no puede verificarla.';
        }
        $orden = $ticket->ordenCorrectiva?->operacion ?? $ticket->proyectoVigente?->proyecto?->operacion
            ?? $ticket->ordenVigente?->operacion;
        if ($orden === null) {
            return null;
        }
        // B-11/B-13: quien supervisó, preparó o ejecutó el trabajo de la orden asociada, incluso antes de un cambio de
        // responsables, tampoco verifica la resolución que esa orden acredita.
        if ($ticket->ordenVigente !== null && app(IndependenciaRevisor::class)->impedimento($actor, $orden) !== null) {
            return 'Quien supervisó, preparó o ejecutó el trabajo de la orden asociada no verifica la resolución.';
        }
        if ((int) $orden->supervisor_id === $id || $orden->actividades()->where('responsable_id', $id)->exists()) {
            return 'El supervisor o un ejecutor de la orden vinculada no verifica su propio trabajo.';
        }
        if ($ticket->proyectoVigente?->proyecto?->asignaciones()->where('usuario_id', $id)->exists()) {
            return 'Un ejecutor asignado al proyecto no verifica su propio trabajo.';
        }
        $intervencion = $orden->intervencion()->first(['id', 'ejecutor_id', 'registrada_por_id', 'actualizada_por_id']);
        if ($intervencion && (in_array($id, [(int) $intervencion->ejecutor_id, (int) $intervencion->registrada_por_id, (int) $intervencion->actualizada_por_id], true)
            || RevisionIntervencion::query()->where('intervencion_mantenimiento_id', $intervencion->id)
                ->where(fn ($q) => $q->where('autor_id', $id)->orWhere('ejecutor_id', $id))->exists())) {
            return 'Quien ejecutó o registró la intervención técnica no verifica la resolución.';
        }

        return null;
    }

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
