<?php

namespace App\Actions\Operaciones;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Models\Operacion;
use App\Models\RecepcionOrden;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Operaciones\RequisitosOrden;
use App\Support\Operaciones\RequisitoCierre;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M5.4 (RF-044): solicita la recepción técnica de una orden en ejecución cuyo trabajo reúne los requisitos de
 * ejecución. La orden pasa a «en revisión» y se crea una recepción pendiente con la huella del trabajo y un
 * resumen. Es la única vía para pasar de «en ejecución» a «en revisión» (CambiarEstadoOperacion la delega).
 * Cada envío es un registro nuevo; las recepciones anteriores y sus decisiones no se modifican.
 */
class SolicitarRecepcion
{
    public function __construct(
        private RequisitosOrden $requisitos,
        private AutorizacionOrden $autorizacion,
        private RegistrarAuditoria $auditoria,
        private NotificarEvento $notificar,
        private DestinatariosAviso $destinatarios,
    ) {}

    public function ejecutar(User $actor, Operacion $operacion, ?string $observaciones): RecepcionOrden
    {
        $observaciones = $observaciones === null || trim($observaciones) === '' ? null : trim($observaciones);

        try {
            return $this->registrar($actor, $operacion, $observaciones);
        } catch (UniqueConstraintViolationException) {
            // Dos envíos simultáneos calcularon el mismo número: el índice único conserva solo el primero.
            throw ValidationException::withMessages(['recepcion' => 'La recepción ya fue solicitada por otra persona al mismo tiempo. Actualiza la página para ver su estado.']);
        }
    }

    private function registrar(User $actor, Operacion $operacion, ?string $observaciones): RecepcionOrden
    {
        return DB::transaction(function () use ($actor, $operacion, $observaciones) {
            // Bloquear la orden serializa solicitudes, decisiones y cambios de estado sobre ella.
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            // Autorizar actor/alcance antes de explicar el estado. La capacidad de interfaz
            // solicitarRecepcion exige ejecución y convertiría un reenvío legítimo en 403.
            Gate::forUser($actor)->authorize('cambiarEstado', $operacion);

            // Un doble envío encuentra la orden ya en revisión con la recepción pendiente.
            if ($operacion->estado !== EstadoOperacion::EnEjecucion) {
                throw ValidationException::withMessages(['recepcion' => $operacion->estado === EstadoOperacion::EnRevision
                    ? 'La orden ya está en revisión: la recepción técnica fue solicitada. Actualiza la página para ver su estado.'
                    : "Solo se solicita la recepción de órdenes en ejecución. La orden está «{$operacion->estado->etiqueta()}»."]);
            }

            $operacion->actividades()->orderBy('id')->lockForUpdate()->pluck('id');
            $incumplidos = RequisitosOrden::incumplidos($this->requisitos->ejecucion($operacion));
            if ($incumplidos !== []) {
                throw ValidationException::withMessages(['recepcion' => 'No se puede solicitar la recepción técnica. '
                    .implode(' ', array_map(fn (RequisitoCierre $r) => ucfirst($r->detalle), $incumplidos))]);
            }

            $anterior = $operacion->recepciones()->orderByDesc('numero')->lockForUpdate()->first();
            $resumen = $this->requisitos->resumen($operacion);
            $recepcion = $operacion->recepciones()->forceCreate([
                'numero' => ($anterior?->numero ?? 0) + 1,
                'estado' => EstadoRecepcion::Pendiente,
                'huella' => $this->requisitos->huellaEjecucion($operacion),
                'resumen' => ['actividades' => $resumen['actividades'], 'tareas' => $resumen['tareas'], 'evidencias' => $resumen['evidencias']],
                'observaciones' => $observaciones,
                'solicitada_por_id' => $actor->id,
                'reenvio_de_id' => $anterior?->id,
                'solicitud_autorizacion_id' => $this->autorizacion->ultima($operacion)?->id,
            ]);

            $operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
            $operacion->transiciones()->forceCreate([
                'estado_anterior' => EstadoOperacion::EnEjecucion,
                'estado_nuevo' => EstadoOperacion::EnRevision,
                'motivo' => null,
                'user_id' => $actor->id,
            ]);

            $this->auditoria->registrarOperacion('operacion.estado_cambiado', $operacion, $actor, ['estado'], [
                'estado' => ['antes' => EstadoOperacion::EnEjecucion->value, 'despues' => EstadoOperacion::EnRevision->value],
            ]);
            $this->auditoria->registrarOperacion('operacion.recepcion_solicitada', $operacion, $actor, ['recepcion'], [
                'recepcion_id' => $recepcion->id,
                'recepcion_numero' => $recepcion->numero,
                'recepcion_estado' => ['antes' => $anterior?->estado->value, 'despues' => EstadoRecepcion::Pendiente->value],
            ]);
            // M11.2: aviso a los revisores designados que podrán decidirla (sin el solicitante).
            $this->notificar->despuesDelCommit('recepcion.solicitada', 'operacion', $operacion->id, 'recepcion-'.$recepcion->id,
                $this->destinatarios->revisoresRecepcion($operacion, [$actor->id]), $actor,
                "Recepción técnica pendiente · {$operacion->codigo}", "Recepción n.º {$recepcion->numero} pendiente de conformidad.");

            return $recepcion;
        });
    }
}
