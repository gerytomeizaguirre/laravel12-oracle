<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Operacion;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VerificacionTicket;
use App\Queries\Tickets\ContinuidadTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DecidirVerificacionTicket
{
    public function __construct(
        private VigenciaResolucionTicket $vigencia,
        private RegistrarAuditoria $auditoria,
    ) {}

    public function ejecutar(User $actor, Ticket $ticket, ResolucionTicket $resolucion, int $version,
        DecisionVerificacionTicket $decision, ?string $motivo): VerificacionTicket
    {
        $motivo = trim((string) $motivo);
        if ($decision === DecisionVerificacionTicket::Devuelta && mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explica la devolución con al menos cinco caracteres.']);
        }

        try {
            return DB::transaction(function () use ($actor, $ticket, $resolucion, $version, $decision, $motivo) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                $resolucion = ResolucionTicket::query()->whereKey($resolucion->id)
                    ->where('ticket_id', $ticket->id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('verificarResolucion', $ticket);
                $previa = $resolucion->verificacion()->first();
                $rectificada = $previa?->rectificada() ?? false;
                if ($previa && ! $rectificada) {
                    if ((int) $previa->verificada_por_id === (int) $actor->id && $previa->decision === $decision) {
                        $previa->wasRecentlyCreated = false;

                        return $previa;
                    }
                    throw ValidationException::withMessages(['decision' => 'La propuesta ya tiene una decisión. Actualiza la página.']);
                }
                if ($ticket->estado !== EstadoTicket::PendienteVerificacion || $ticket->version !== $version
                    || (int) $ticket->resoluciones()->max('numero') !== $resolucion->numero) {
                    throw ValidationException::withMessages(['version' => 'La propuesta ya no está pendiente o el ticket cambió. Actualiza la página.']);
                }
                if (($impedimento = $this->vigencia->impedimentoVerificacion($actor, $ticket, $resolucion)) !== null) {
                    throw ValidationException::withMessages(['decision' => $impedimento]);
                }
                // La orden vinculada se bloquea como en las decisiones de recepción M5.4: la conformidad técnica no
                // puede cambiar entre la comprobación y el cierre del ticket.
                $ordenVinculadaId = $ticket->ordenCorrectiva?->operacion_id
                    ?? $ticket->proyectoVigente?->proyecto?->operacion_id
                    ?? $ticket->ordenVigente?->operacion_id;
                if ($ordenVinculadaId !== null) {
                    Operacion::query()->whereKey($ordenVinculadaId)->lockForUpdate()->first(['id']);
                }
                $tecnico = $this->vigencia->requisitoTecnico($ticket);
                if ($decision === DecisionVerificacionTicket::Conforme && $tecnico['estado'] !== EstadoRequisito::Cumplido) {
                    throw ValidationException::withMessages(['decision' => $tecnico['detalle']]);
                }
                // B-20 (D-07 §4.4.2): un cierre sin intervención devuelto regresa al trámite de clasificación; la
                // resolución técnica devuelta, a atención de su responsable.
                $sinIntervencion = $resolucion->sin_intervencion;
                $nuevo = match (true) {
                    $decision === DecisionVerificacionTicket::Conforme => EstadoTicket::Cerrado,
                    $sinIntervencion => EstadoTicket::PendienteClasificacion,
                    default => EstadoTicket::EnAtencion,
                };
                $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $version)
                    ->where('estado', EstadoTicket::PendienteVerificacion->value)->update([
                        'estado' => $nuevo->value, 'cerrado_at' => $decision === DecisionVerificacionTicket::Conforme ? now() : null,
                        'version' => $version + 1, 'updated_at' => now(),
                    ]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona decidió la propuesta. Actualiza la página.']);
                }
                // B-28: cada decisión sobre la misma propuesta ocupa un ciclo distinto (único por propuesta); la
                // siguiente solo existe tras una rectificación autorizada de la anterior, que se conserva.
                $verificacion = $ticket->verificaciones()->forceCreate([
                    'resolucion_ticket_id' => $resolucion->id, 'ciclo' => $previa ? $previa->ciclo + 1 : 1, 'verificada_por_id' => $actor->id,
                    'decision' => $decision, 'motivo' => $decision === DecisionVerificacionTicket::Devuelta ? $motivo : null,
                    'recepcion_orden_id' => $decision === DecisionVerificacionTicket::Conforme ? $tecnico['recepcion']?->id : null,
                    'huella_recepcion' => $decision === DecisionVerificacionTicket::Conforme ? $tecnico['recepcion']?->huella_decision : null,
                ]);
                $seguimiento = $ticket->seguimientos()->forceCreate([
                    'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                    'tipo' => TipoSeguimientoTicket::Verificacion,
                    'nota' => match (true) {
                        $decision === DecisionVerificacionTicket::Conforme && $sinIntervencion => "Cierre sin intervención n.º {$resolucion->numero} verificado conforme; ticket cerrado.",
                        $decision === DecisionVerificacionTicket::Conforme => "Resolución n.º {$resolucion->numero} verificada conforme; ticket cerrado.",
                        $sinIntervencion => "Cierre sin intervención n.º {$resolucion->numero} devuelto al trámite de clasificación. Motivo: {$motivo}",
                        default => "Resolución n.º {$resolucion->numero} devuelta para corrección. Motivo: {$motivo}",
                    },
                    'estado_anterior' => EstadoTicket::PendienteVerificacion, 'estado_nuevo' => $nuevo,
                ]);
                $this->auditoria->registrarTicket($decision === DecisionVerificacionTicket::Conforme
                    ? 'ticket.verificacion_conforme' : 'ticket.verificacion_devuelta', $ticket, $actor,
                    ['verificacion', 'estado', 'seguimiento'], ['resolucion_id' => $resolucion->id,
                        'verificacion_id' => $verificacion->id, 'seguimiento_id' => $seguimiento->id,
                        'decision' => $decision->value, 'version' => $version + 1, ...($sinIntervencion ? ['sin_intervencion' => true] : []),
                        ...($verificacion->ciclo > 1 ? ['ciclo' => $verificacion->ciclo] : [])]);
                if ($decision === DecisionVerificacionTicket::Conforme) {
                    $this->auditoria->registrarTicket('ticket.cerrado', $ticket, $actor, ['estado'], [
                        'resolucion_id' => $resolucion->id, 'verificacion_id' => $verificacion->id, 'version' => $version + 1,
                    ]);
                }
                // B-18: acto de continuidad sobre un ticket anterior a la inactivación de su proceso.
                app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket->refresh(), $actor, 'verificacion_decidida');

                return $verificacion;
            });
        } catch (\Throwable $error) {
            // B-28: dos decisiones simultáneas sobre el mismo ciclo chocan con el índice único (propuesta, ciclo).
            if ($error instanceof UniqueConstraintViolationException
                || str_contains(strtolower($error->getMessage()), 'database is locked')) {
                throw ValidationException::withMessages(['version' => 'Otra persona está verificando el ticket. Actualiza la página.']);
            }
            throw $error;
        }
    }
}
