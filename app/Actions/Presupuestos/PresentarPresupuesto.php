<?php

namespace App\Actions\Presupuestos;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\TipoAutorizacion;
use App\Models\CategoriaPresupuestaria;
use App\Models\Operacion;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Queries\Notificaciones\DestinatariosAviso;
use App\Queries\Presupuestos\AutorizacionPresupuestaria;
use App\Queries\Presupuestos\ParticipacionPresupuesto;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.1 (RF-085): presenta la versión en borrador creando una solicitud de autorización M5.3 de tipo
 * presupuestaria (sin motor propio). La versión queda inmutable; el alcance y la huella copian sus partidas.
 * Repetir la presentación de la misma versión por la misma persona devuelve la solicitud existente.
 */
class PresentarPresupuesto
{
    public function __construct(
        private BloquearPresupuesto $bloquear,
        private AutorizacionPresupuestaria $autorizacion,
        private RegistrarAuditoria $auditoria,
        private NotificarEvento $notificar,
        private DestinatariosAviso $destinatarios,
        private ParticipacionPresupuesto $participacion,
        private AvisarSinDecisorIndependiente $sinDecisor,
    ) {}

    public function ejecutar(User $actor, Operacion $operacion, int $versionId, ?string $observaciones): SolicitudAutorizacion
    {
        try {
            return DB::transaction(function () use ($actor, $operacion, $versionId, $observaciones) {
                $operacion = $this->bloquear->orden($actor, $operacion);
                $presupuesto = $this->bloquear->presupuesto($operacion);
                $version = $this->bloquear->version($presupuesto, $versionId);

                if ($version->estado === EstadoVersionPresupuesto::Presentada && (int) $version->presentada_por_id === $actor->id) {
                    return SolicitudAutorizacion::query()->findOrFail($version->solicitud_autorizacion_id);
                }
                $this->bloquear->exigirBorrador($version);

                $partidas = $version->partidas()->get(['id', 'categoria_presupuestaria_id', 'importe']);
                if ($partidas->isEmpty()) {
                    throw ValidationException::withMessages(['version' => 'Añade al menos una partida antes de presentar el presupuesto.']);
                }
                $inactivas = CategoriaPresupuestaria::query()->whereIn('id', $partidas->pluck('categoria_presupuestaria_id')->unique())
                    ->where('activo', false)->lockForUpdate()->pluck('nombre');
                if ($inactivas->isNotEmpty()) {
                    throw ValidationException::withMessages(['version' => 'Hay partidas con categorías desactivadas ('.$inactivas->implode(', ').'): cámbialas antes de presentar.']);
                }
                $total = $this->bloquear->recalcular($version);
                if (! Dinero::esPositivo($total)) {
                    throw ValidationException::withMessages(['version' => 'El total del presupuesto debe ser mayor que cero para presentarlo.']);
                }

                $alcance = $this->autorizacion->alcance($version);
                $ultima = $operacion->solicitudesAutorizacion()->where('tipo', TipoAutorizacion::Presupuestaria->value)
                    ->orderByDesc('numero')->lockForUpdate()->first();
                if ($ultima?->estado === EstadoSolicitudAutorizacion::Pendiente) {
                    throw ValidationException::withMessages(['version' => 'Ya hay una solicitud presupuestaria pendiente para esta orden.']);
                }

                $solicitud = $operacion->solicitudesAutorizacion()->forceCreate([
                    'tipo' => TipoAutorizacion::Presupuestaria,
                    'numero' => ($ultima?->numero ?? 0) + 1,
                    'estado' => EstadoSolicitudAutorizacion::Pendiente,
                    'huella' => $this->autorizacion->huella($alcance),
                    'alcance' => $alcance,
                    'observaciones' => ($o = trim((string) $observaciones)) === '' ? null : $o,
                    'solicitada_por_id' => $actor->id,
                    'reenvio_de_id' => $ultima?->id,
                ]);
                $version->forceFill([
                    'estado' => EstadoVersionPresupuesto::Presentada, 'presentada_por_id' => $actor->id,
                    'presentada_at' => now(), 'solicitud_autorizacion_id' => $solicitud->id,
                ])->save();

                $this->auditoria->registrarPresupuesto('presupuesto.presentado', $presupuesto, $actor, ['estado', 'autorizacion'], [
                    'version_id' => $version->id, 'version_numero' => $version->numero, 'total_estimado' => $total,
                    'version_estado' => ['antes' => EstadoVersionPresupuesto::Borrador->value, 'despues' => EstadoVersionPresupuesto::Presentada->value],
                    'solicitud_id' => $solicitud->id, 'solicitud_numero' => $solicitud->numero,
                ]);
                $this->auditoria->registrarOperacion('operacion.autorizacion_solicitada', $operacion, $actor, ['autorizacion'], [
                    'solicitud_id' => $solicitud->id, 'solicitud_tipo' => TipoAutorizacion::Presupuestaria->value, 'solicitud_numero' => $solicitud->numero,
                ]);
                // M11.2: aviso sin importes a los aprobadores que podrán decidirla (sin quienes participaron en la versión, D5).
                $decisores = $this->destinatarios->decisoresPresupuesto($operacion,
                    [(int) $actor->id, (int) $solicitud->solicitada_por_id, ...$this->participacion->participantes($version)]);
                $this->notificar->despuesDelCommit('autorizacion.solicitada', 'operacion', $operacion->id, 'solicitud-'.$solicitud->id,
                    $decisores, $actor,
                    "Autorización presupuestaria pendiente · {$operacion->codigo}", "Solicitud n.º {$solicitud->numero} pendiente de decisión.");
                // D6: sin decisor independiente, la solicitud queda pendiente y se avisa al Administrador.
                $this->sinDecisor->avisarSiFalta($operacion, $actor, 'solicitud-'.$solicitud->id, $decisores);

                return $solicitud;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['version' => 'Otra persona presentó el presupuesto al mismo tiempo. Actualiza la página.']);
        }
    }
}
