<?php

namespace App\Actions\Operaciones;

use App\Actions\Mantenimiento\CerrarCicloUso;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Contracts\Proyectos\ControlConformidadEntregables;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\User;
use App\Queries\Operaciones\IndependenciaRevisor;
use App\Queries\Operaciones\RequisitosOrden;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * M5.4 (RF-044): un revisor autorizado declara la recepción conforme, la devuelve para corrección o la rechaza.
 * - Conforme: la orden queda en revisión, lista para el cierre técnico si se cumplen los demás requisitos.
 * - Devuelta: la orden vuelve a ejecución con el motivo como transición registrada.
 * - Rechazada: la orden queda en revisión sin poder finalizarse; el supervisor decide devolverla a ejecución o
 *   cancelarla. No invalida la autorización técnica.
 * Se decide una sola vez, sobre la última recepción pendiente y con el trabajo sin cambios desde la solicitud.
 * M8.4: en una orden de proyecto, «conforme» exige además que el requisito de entregables (ControlConformidadEntregables)
 * esté cumplido en el momento de decidir; devolver o rechazar no lo exige. La recepción nunca certifica entregables.
 */
class DecidirRecepcion
{
    use DetectsConcurrencyErrors;

    public const DECLARACION = 'Declaro no conocer incidencias pendientes sin registrar relacionadas con esta orden.';

    public const CONFLICTO = 'Esta recepción ya fue procesada o está siendo modificada. Actualiza la página para consultar su estado.';

    public function __construct(
        private RequisitosOrden $requisitos,
        private RegistrarAuditoria $auditoria,
        private ControlConformidadEntregables $entregablesProyecto,
        private CerrarCicloUso $ciclos,
        private IndependenciaRevisor $independencia,
    ) {}

    public function ejecutar(User $actor, Operacion $operacion, RecepcionOrden $recepcion, EstadoRecepcion $decision, ?string $motivo,
        bool $declaraSinIncidencias = false): RecepcionOrden
    {
        if (! in_array($decision, EstadoRecepcion::decisiones(), true)) {
            throw ValidationException::withMessages(['decision' => 'Elige conforme, devolver para corrección o rechazar.']);
        }
        $motivo = $motivo === null || trim($motivo) === '' ? null : trim($motivo);
        if ($decision->exigeMotivo() && mb_strlen((string) $motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo para devolver o rechazar la recepción (al menos 5 caracteres).']);
        }

        if ($decision === EstadoRecepcion::Conforme && ! $declaraSinIncidencias) {
            throw ValidationException::withMessages(['declara_sin_incidencias' => 'Confirma expresamente que no conoces incidencias pendientes sin registrar.']);
        }
        // B-11: al declarar conforme, el motivo es la declaración fija de D-07 y el texto del revisor se conserva aparte.
        $observaciones = null;
        if ($decision === EstadoRecepcion::Conforme) {
            $observaciones = $motivo;
            $motivo = self::DECLARACION;
        }

        try {
            return $this->registrar($actor, $operacion, $recepcion, $decision, $motivo, $observaciones);
        } catch (QueryException|PDOException $error) {
            // Solo el conflicto de concurrencia; cualquier otro error de base de datos se propaga intacto.
            if (! $this->causedByConcurrencyError($error)) {
                throw $error;
            }
            throw ValidationException::withMessages(['decision' => self::CONFLICTO]);
        }
    }

    private function registrar(User $actor, Operacion $operacion, RecepcionOrden $recepcion, EstadoRecepcion $decision, ?string $motivo,
        ?string $observaciones): RecepcionOrden
    {
        return DB::transaction(function () use ($actor, $operacion, $recepcion, $decision, $motivo, $observaciones) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            // La recepción se busca dentro de su orden: un ID ajeno responde 404.
            $recepcion = RecepcionOrden::query()->whereKey($recepcion->getKey())->where('operacion_id', $operacion->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('revisarRecepcion', $operacion);

            // B-11 (D-07 §4): separación de funciones con la historia completa de la orden bloqueada (solicitante,
            // supervisores actuales y anteriores, ejecutores y preparadores), no solo con la asignación actual.
            $participantes = $this->independencia->participantes($operacion);
            if (($impedimento = $this->independencia->impedimento($actor, $operacion, $recepcion, $participantes)) !== null) {
                throw ValidationException::withMessages(['decision' => $impedimento]);
            }

            $ultima = $operacion->recepciones()->max('numero');
            if ($recepcion->estado !== EstadoRecepcion::Pendiente || (int) $ultima !== $recepcion->numero || $operacion->estado !== EstadoOperacion::EnRevision) {
                throw ValidationException::withMessages(['decision' => "La recepción n.º {$recepcion->numero} ya no está pendiente. Actualiza la página."]);
            }
            Gate::forUser($actor)->authorize('decidirRecepcion', $operacion);
            if ($decision === EstadoRecepcion::Conforme) {
                $requisitoProyecto = $this->entregablesProyecto->requisito($operacion);
                if ($requisitoProyecto !== null && ! $requisitoProyecto->cumplido()) {
                    throw ValidationException::withMessages(['decision' => 'No puede declararse conforme la recepción global: '.$requisitoProyecto->detalle]);
                }
            }
            $huella = $this->requisitos->huellaEjecucion($operacion);
            if ($recepcion->huella !== $huella) {
                throw ValidationException::withMessages(['decision' => 'El trabajo cambió después de solicitar la recepción: no puede decidirse sobre un estado anterior. Debe solicitarse de nuevo.']);
            }

            // Escritura condicional: aunque el motor no bloquee filas (SQLite), una recepción se decide una sola vez.
            $afectadas = RecepcionOrden::query()->whereKey($recepcion->id)
                ->where('estado', EstadoRecepcion::Pendiente->value)->whereNull('decidida_por_id')->toBase()
                ->update(['estado' => $decision->value, 'decidida_por_id' => $actor->id, 'decidida_at' => now(),
                    'huella_decision' => $huella, 'motivo_decision' => $motivo, 'observaciones_decision' => $observaciones,
                    'independencia' => json_encode($this->independencia->registro($operacion, $recepcion, $actor, $participantes), JSON_THROW_ON_ERROR),
                    'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['decision' => "La recepción n.º {$recepcion->numero} ya fue resuelta por otra persona. Actualiza la página."]);
            }
            $recepcion->refresh();

            $this->auditoria->registrarOperacion('operacion.recepcion_decidida', $operacion, $actor, ['recepcion'], [
                'recepcion_id' => $recepcion->id,
                'recepcion_numero' => $recepcion->numero,
                'recepcion_estado' => ['antes' => EstadoRecepcion::Pendiente->value, 'despues' => $decision->value],
            ]);

            // Fase 4 (D-08 §3.2): la conformidad de una orden preventiva por uso renueva el ciclo del plan (misma transacción).
            if ($decision === EstadoRecepcion::Conforme) {
                $this->ciclos->porRecepcionConforme($operacion, $actor);
            }

            // Devuelta: la orden regresa a ejecución mediante una transición registrada con el motivo de la devolución.
            if ($decision === EstadoRecepcion::Devuelta) {
                $operacion->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
                $operacion->transiciones()->forceCreate([
                    'estado_anterior' => EstadoOperacion::EnRevision,
                    'estado_nuevo' => EstadoOperacion::EnEjecucion,
                    'motivo' => "Recepción n.º {$recepcion->numero} devuelta para corrección: {$motivo}",
                    'user_id' => $actor->id,
                ]);
                $this->auditoria->registrarOperacion('operacion.estado_cambiado', $operacion, $actor, ['estado'], [
                    'estado' => ['antes' => EstadoOperacion::EnRevision->value, 'despues' => EstadoOperacion::EnEjecucion->value],
                ]);
            }

            return $recepcion;
        });
    }
}
