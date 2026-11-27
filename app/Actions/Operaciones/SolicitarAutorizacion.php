<?php

namespace App\Actions\Operaciones;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoAutorizacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\TipoAutorizacion;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Operaciones\AutorizacionOrden;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * M5.3 (RF-040/042): envía la versión vigente del alcance a autorización, o la reenvía tras una devolución,
 * un rechazo con alcance modificado o una autorización desactualizada. Cada envío es una solicitud nueva
 * (revisión N+1) con huella y copia del alcance; las anteriores y sus decisiones se conservan.
 */
class SolicitarAutorizacion
{
    public function __construct(
        private AutorizacionOrden $autorizacion,
        private VerificarPlanificacion $planificacion,
        private RegistrarAuditoria $auditoria,
        private NotificarEvento $notificar,
        private DestinatariosAviso $destinatarios,
    ) {}

    public function ejecutar(User $actor, Operacion $operacion, TipoAutorizacion $tipo, ?string $observaciones): SolicitudAutorizacion
    {
        if (! $tipo->habilitada()) {
            throw ValidationException::withMessages([
                'tipo' => 'La autorización presupuestaria se solicita al presentar una versión del presupuesto de la orden.',
            ]);
        }

        try {
            return $this->registrar($actor, $operacion, $tipo, $observaciones);
        } catch (UniqueConstraintViolationException) {
            // Dos envíos simultáneos calcularon el mismo número: el índice único conserva solo el primero.
            throw ValidationException::withMessages(['autorizacion' => 'Otra persona envió la solicitud al mismo tiempo. Actualiza la página para ver su estado.']);
        }
    }

    private function registrar(User $actor, Operacion $operacion, TipoAutorizacion $tipo, ?string $observaciones): SolicitudAutorizacion
    {
        return DB::transaction(function () use ($actor, $operacion, $tipo, $observaciones) {
            // Bloquear la orden serializa solicitudes y decisiones concurrentes sobre ella.
            $operacion = Operacion::query()->lockForUpdate()->findOrFail($operacion->getKey());
            Gate::forUser($actor)->authorize('solicitarAutorizacion', $operacion);

            if (! in_array($operacion->estado, AutorizacionOrden::ESTADOS_SOLICITABLES, true)) {
                throw ValidationException::withMessages([
                    'autorizacion' => 'Solo se solicita autorización para órdenes planificadas o, para reautorizar, en ejecución o en revisión. '
                        ."La orden está «{$operacion->estado->etiqueta()}».",
                ]);
            }

            $alcance = $this->autorizacion->alcance($operacion);
            $huella = $this->autorizacion->huella($alcance);
            $ultima = $operacion->solicitudesAutorizacion()->where('tipo', $tipo->value)->orderByDesc('numero')->lockForUpdate()->first();
            $estado = $this->autorizacion->estado($operacion, $ultima, $huella);

            $error = match (true) {
                $estado === EstadoAutorizacion::Pendiente => 'Ya hay una solicitud pendiente de decisión para la versión vigente del alcance.',
                $estado === EstadoAutorizacion::Aprobada => 'La versión vigente del alcance ya está autorizada.',
                $estado === EstadoAutorizacion::SinControl => 'La orden se inició antes del control de autorizaciones y no requiere solicitarla.',
                $estado === EstadoAutorizacion::Rechazada && $ultima->huella === $huella => 'La solicitud anterior fue rechazada para este mismo alcance. Modifica la planificación antes de volver a solicitarla, o cancela la orden.',
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages(['autorizacion' => $error]);
            }
            $this->planificacion->verificar($operacion);

            // Una solicitud pendiente sobre un alcance que ya cambió queda sustituida, sin decisión.
            if ($ultima?->estado === EstadoSolicitudAutorizacion::Pendiente) {
                $ultima->forceFill(['estado' => EstadoSolicitudAutorizacion::Sustituida])->save();
            }

            $solicitud = $operacion->solicitudesAutorizacion()->forceCreate([
                'tipo' => $tipo,
                'numero' => ($ultima?->numero ?? 0) + 1,
                'estado' => EstadoSolicitudAutorizacion::Pendiente,
                'huella' => $huella,
                'alcance' => $alcance,
                'observaciones' => $observaciones,
                'solicitada_por_id' => $actor->id,
                'reenvio_de_id' => $ultima?->id,
            ]);

            $this->auditoria->registrarOperacion('operacion.autorizacion_solicitada', $operacion, $actor, ['autorizacion'], [
                'solicitud_id' => $solicitud->id,
                'solicitud_tipo' => $tipo->value,
                'solicitud_numero' => $solicitud->numero,
                'autorizacion' => ['antes' => $estado->value, 'despues' => EstadoAutorizacion::Pendiente->value],
            ]);
            // M11.2: aviso a quienes podrán decidirla (aprobadores designados que la Policy admite), sin el solicitante.
            $this->notificar->despuesDelCommit('autorizacion.solicitada', 'operacion', $operacion->id, 'solicitud-'.$solicitud->id,
                $this->destinatarios->decisoresAutorizacion($operacion, [$actor->id]), $actor,
                "Autorización técnica pendiente · {$operacion->codigo}", "Solicitud n.º {$solicitud->numero} pendiente de decisión.");

            return $solicitud;
        });
    }
}
