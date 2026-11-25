<?php

namespace App\Actions\Operaciones;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use PDOException;

/**
 * M5.3 (RF-040/042): un aprobador designado aprueba, devuelve o rechaza la solicitud pendiente. Se decide
 * sobre la revisión identificada en el formulario y solo si sigue siendo la última, pendiente y con la misma
 * huella que el alcance vigente. La decisión no cambia el estado operativo de la orden.
 */
class DecidirAutorizacion
{
    use DetectsConcurrencyErrors;

    public const CONFLICTO = 'Esta solicitud ya fue procesada o está siendo modificada. Actualiza la página para consultar su estado.';

    public function __construct(
        private AutorizacionOrden $autorizacion,
        private RegistrarAuditoria $auditoria,
    ) {}

    public function ejecutar(User $actor, Operacion $operacion, SolicitudAutorizacion $solicitud, EstadoSolicitudAutorizacion $decision, ?string $motivo): SolicitudAutorizacion
    {
        if (! in_array($decision, EstadoSolicitudAutorizacion::decisiones(), true)) {
            throw ValidationException::withMessages(['decision' => 'Elige aprobar, devolver o rechazar.']);
        }
        $motivo = $motivo === null ? null : trim($motivo);
        if ($decision->exigeMotivo() && mb_strlen((string) $motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la decisión (al menos 5 caracteres).']);
        }

        try {
            return $this->registrar($actor, $operacion, $solicitud, $decision, $motivo);
        } catch (QueryException|PDOException $error) {
            // Solo el conflicto de concurrencia (bloqueo de SQLite, interbloqueo o espera de bloqueo en InnoDB):
            // la transacción ya se revirtió y la otra decisión prevalece. Cualquier otro error se propaga intacto.
            if (! $this->causedByConcurrencyError($error)) {
                throw $error;
            }
            throw ValidationException::withMessages(['decision' => self::CONFLICTO]);
        }
    }

    private function registrar(User $actor, Operacion $operacion, SolicitudAutorizacion $solicitud, EstadoSolicitudAutorizacion $decision, ?string $motivo): SolicitudAutorizacion
    {
        return DB::transaction(function () use ($actor, $operacion, $solicitud, $decision, $motivo) {
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            $solicitud = SolicitudAutorizacion::query()->whereKey($solicitud->getKey())->where('operacion_id', $operacion->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('decidirAutorizacion', $operacion);

            // Separación de funciones: quien solicita no decide su propia solicitud (sin excepciones definidas, D-04).
            if ((int) $solicitud->solicitada_por_id === $actor->id) {
                throw ValidationException::withMessages(['decision' => 'No puedes decidir una solicitud que enviaste tú: debe resolverla otro aprobador designado.']);
            }

            $ultima = $operacion->solicitudesAutorizacion()->where('tipo', $solicitud->tipo->value)->max('numero');
            if ($solicitud->estado !== EstadoSolicitudAutorizacion::Pendiente || (int) $ultima !== $solicitud->numero) {
                throw ValidationException::withMessages(['decision' => "La solicitud n.º {$solicitud->numero} ya no está pendiente: fue resuelta o sustituida. Actualiza la página."]);
            }
            if ($solicitud->huella !== $this->autorizacion->huellaActual($operacion)) {
                throw ValidationException::withMessages(['decision' => 'El alcance de la orden cambió después de la solicitud: no puede decidirse sobre una versión anterior. Debe reenviarse.']);
            }

            // Escritura condicional: aunque el motor no bloquee filas (SQLite), una solicitud se decide una sola vez.
            $cambios = ['estado' => $decision->value, 'decidida_por_id' => $actor->id, 'decidida_at' => now(),
                'motivo_decision' => $motivo === '' ? null : $motivo, 'updated_at' => now()];
            $afectadas = SolicitudAutorizacion::query()->whereKey($solicitud->id)
                ->where('estado', EstadoSolicitudAutorizacion::Pendiente->value)->whereNull('decidida_por_id')->toBase()->update($cambios);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['decision' => "La solicitud n.º {$solicitud->numero} ya fue resuelta por otra persona. Actualiza la página."]);
            }
            $solicitud->refresh();

            $this->auditoria->registrarOperacion('operacion.autorizacion_decidida', $operacion, $actor, ['autorizacion'], [
                'solicitud_id' => $solicitud->id,
                'solicitud_tipo' => $solicitud->tipo->value,
                'solicitud_numero' => $solicitud->numero,
                'solicitud_estado' => ['antes' => EstadoSolicitudAutorizacion::Pendiente->value, 'despues' => $decision->value],
            ]);

            return $solicitud;
        });
    }
}
