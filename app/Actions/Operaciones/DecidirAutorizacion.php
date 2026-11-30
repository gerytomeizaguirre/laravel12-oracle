<?php

namespace App\Actions\Operaciones;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Presupuestos\BloquearPresupuesto;
use App\Actions\Presupuestos\RevocarDesignacionesEconomicas;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\ActoDesignacion;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\TipoAutorizacion;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\SolicitudAutorizacion;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Presupuestos\AutorizacionPresupuestaria;
use App\Queries\Presupuestos\DisponibilidadPresupuestaria;
use App\Queries\Presupuestos\FacultadesEconomicas;
use App\Queries\Presupuestos\ParticipacionPresupuesto;
use App\Support\Presupuestos\Dinero;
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
 *
 * M10.1: la solicitud presupuestaria usa este mismo flujo. Su huella es la de la versión de presupuesto presentada,
 * y la decisión fija el estado de esa versión en la misma transacción (orden de bloqueo: operación → presupuesto →
 * versión → solicitud). Quien preparó o presentó la versión no la decide.
 */
class DecidirAutorizacion
{
    use DetectsConcurrencyErrors;

    public const CONFLICTO = 'Esta solicitud ya fue procesada o está siendo modificada. Actualiza la página para consultar su estado.';

    public function __construct(
        private AutorizacionOrden $autorizacion,
        private RegistrarAuditoria $auditoria,
        private AutorizacionPresupuestaria $presupuestaria,
        private DisponibilidadPresupuestaria $disponibilidad,
        private NotificarEvento $notificar,
        private FacultadesEconomicas $facultades,
        private ParticipacionPresupuesto $participacion,
        private RevocarDesignacionesEconomicas $revocaciones,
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
            $tipo = SolicitudAutorizacion::query()->whereKey($solicitud->getKey())->where('operacion_id', $operacion->id)->firstOrFail()->tipo;
            if ($tipo === TipoAutorizacion::Presupuestaria) {
                // B-08: con el cierre financiero confirmado no se decide una versión que cambiaría el autorizado.
                BloquearPresupuesto::exigirSinCierreConfirmado($operacion);
            }
            [$presupuesto, $version] = $tipo === TipoAutorizacion::Presupuestaria ? $this->bloquearVersion($operacion, (int) $solicitud->getKey()) : [null, null];
            $solicitud = SolicitudAutorizacion::query()->whereKey($solicitud->getKey())->where('operacion_id', $operacion->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize($tipo === TipoAutorizacion::Presupuestaria ? 'decidirPresupuesto' : 'decidirAutorizacion', $operacion);
            // D-04 §2.4: revalidación con filas bloqueadas; sin límites monetarios (D3). La facultad puede ser ordinaria
            // o una excepción ligada a esta solicitud concreta (D4).
            if ($version !== null && ! $this->facultades->tieneParaActo($actor, $operacion, ActoDesignacion::SolicitudPresupuestaria, (int) $solicitud->id)) {
                throw ValidationException::withMessages(['decision' => 'No tienes una designación económica vigente para decidir esta solicitud.']);
            }

            // Separación de funciones: quien solicita no decide su propia solicitud (sin excepciones definidas, D-04).
            if ((int) $solicitud->solicitada_por_id === $actor->id) {
                throw ValidationException::withMessages(['decision' => 'No puedes decidir una solicitud que enviaste tú: debe resolverla otro aprobador designado.']);
            }

            $ultima = $operacion->solicitudesAutorizacion()->where('tipo', $solicitud->tipo->value)->max('numero');
            if ($solicitud->estado !== EstadoSolicitudAutorizacion::Pendiente || (int) $ultima !== $solicitud->numero) {
                throw ValidationException::withMessages(['decision' => "La solicitud n.º {$solicitud->numero} ya no está pendiente: fue resuelta o sustituida. Actualiza la página."]);
            }
            // D5: participación real en la preparación (creación, presentación, justificación o partidas de esta versión).
            if ($version !== null && $this->participacion->preparo($actor, $version)) {
                throw ValidationException::withMessages(['decision' => 'No puedes decidir un presupuesto en cuya preparación participaste: debe resolverlo otro aprobador designado.']);
            }
            $huellaVigente = $version !== null ? $this->presupuestaria->huella($this->presupuestaria->alcance($version)) : $this->autorizacion->huellaActual($operacion);
            if ($solicitud->huella !== $huellaVigente) {
                throw ValidationException::withMessages(['decision' => 'El alcance de la orden cambió después de la solicitud: no puede decidirse sobre una versión anterior. Debe reenviarse.']);
            }
            // M10.2 §8: no se aprueba un límite inferior a los compromisos activos (bloqueados tras el presupuesto, el
            // mismo orden que usan los compromisos). Se rechaza antes de escribir: la versión autorizada anterior se conserva.
            if ($version !== null && $decision === EstadoSolicitudAutorizacion::Aprobada) {
                $comprometido = $this->disponibilidad->comprometido((int) $presupuesto->id, true);
                if (Dinero::mayorQue($comprometido, $version->total_estimado)) {
                    throw ValidationException::withMessages(['decision' => 'No se puede aprobar la versión '.$version->numero.': su total ('
                        .Dinero::formatear($version->total_estimado).') es menor que los compromisos activos ('.Dinero::formatear($comprometido)
                        .'). Primero deben reducirse, liberarse o cancelarse compromisos, o devolverse la versión para corregirla.']);
                }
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

            if ($version !== null) {
                $this->decidirVersion($actor, $presupuesto, $version, $solicitud, $decision);
                // D4/D11: la excepción ligada a esta solicitud se agota al decidirse, aunque no haya vencido.
                $this->revocaciones->agotarActo($actor, ActoDesignacion::SolicitudPresupuestaria, (int) $solicitud->id);
            }
            // M11.2: aviso al solicitante con el resultado (sin motivo ni importes); una decisión por solicitud.
            $this->notificar->despuesDelCommit('autorizacion.decidida', 'operacion', $operacion->id, 'solicitud-'.$solicitud->id.'-'.$decision->value,
                [$solicitud->solicitada_por_id], $actor,
                'Autorización '.($solicitud->tipo === TipoAutorizacion::Presupuestaria ? 'presupuestaria' : 'técnica').' '.mb_strtolower($decision->etiqueta())." · {$operacion->codigo}",
                "Se resolvió la solicitud n.º {$solicitud->numero}. Consulta la orden para ver el detalle.");

            return $solicitud;
        });
    }

    /** @return array{0: Presupuesto, 1: VersionPresupuesto} */
    private function bloquearVersion(Operacion $operacion, int $solicitudId): array
    {
        $presupuesto = Presupuesto::query()->where('operacion_id', $operacion->id)->lockForUpdate()->firstOrFail();
        $version = VersionPresupuesto::query()->where('presupuesto_id', $presupuesto->id)->where('solicitud_autorizacion_id', $solicitudId)
            ->lockForUpdate()->firstOrFail();

        return [$presupuesto, $version];
    }

    private function decidirVersion(User $actor, Presupuesto $presupuesto, VersionPresupuesto $version, SolicitudAutorizacion $solicitud, EstadoSolicitudAutorizacion $decision): void
    {
        if ($version->estado !== EstadoVersionPresupuesto::Presentada) {
            throw ValidationException::withMessages(['decision' => 'La versión del presupuesto ya no está presentada. Actualiza la página.']);
        }
        $autorizadaAntes = $presupuesto->versiones()->where('estado', EstadoVersionPresupuesto::Aprobada->value)->max('id');
        $estado = EstadoVersionPresupuesto::desdeDecision($decision);
        $version->forceFill(['estado' => $estado])->save();

        $this->auditoria->registrarPresupuesto('presupuesto.'.match ($estado) {
            EstadoVersionPresupuesto::Aprobada => 'aprobado', EstadoVersionPresupuesto::Devuelta => 'devuelto', default => 'rechazado',
        }, $presupuesto, $actor, ['estado', 'autorizacion'], [
            'version_id' => $version->id, 'version_numero' => $version->numero, 'total_estimado' => (string) $version->total_estimado,
            'version_estado' => ['antes' => EstadoVersionPresupuesto::Presentada->value, 'despues' => $estado->value],
            'solicitud_id' => $solicitud->id, 'solicitud_numero' => $solicitud->numero,
        ]);
        if ($estado === EstadoVersionPresupuesto::Aprobada) {
            $this->auditoria->registrarPresupuesto('presupuesto.version_autorizada_cambiada', $presupuesto, $actor, ['version'], [
                'version_autorizada_id' => ['antes' => $autorizadaAntes === null ? null : (int) $autorizadaAntes, 'despues' => $version->id],
                'version_numero' => $version->numero,
            ]);
        }
    }
}
