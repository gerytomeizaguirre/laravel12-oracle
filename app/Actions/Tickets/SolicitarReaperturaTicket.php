<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\OrigenReaperturaTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Operacion;
use App\Models\ReaperturaTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;
use App\Queries\Tickets\ReaperturaSolicitante;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * B-19 (D-07 §4.2): quien reportó un ticket cerrado pide su reapertura con motivo, dentro del plazo y mientras la orden
 * relacionada no esté finalizada. La petición surte efecto al registrarse (D-07 no prevé una aprobación intermedia):
 * el ticket vuelve a atención con su responsable, o a clasificación si se cerró sin intervención. La verificación que
 * lo cerró se conserva intacta y queda citada como cierre reabierto; al no estar cerrado, el ticket deja de acreditar
 * la incidencia y bloquea la finalización de la orden relacionada (IncidenciasDeOrden). La orden se bloquea en la
 * misma transacción para que su finalización y la reapertura no se crucen.
 */
class SolicitarReaperturaTicket
{
    public function __construct(private ReaperturaSolicitante $reglas, private RegistrarAuditoria $auditoria) {}

    /** @param array{version: int, token_envio: string, motivo: string} $datos */
    public function ejecutar(User $actor, Ticket $ticket, array $datos): ReaperturaTicket
    {
        $motivo = trim((string) $datos['motivo']);
        if (mb_strlen($motivo) < 10) {
            throw ValidationException::withMessages(['motivo' => 'Explica por qué no estás conforme con al menos 10 caracteres.']);
        }

        try {
            return DB::transaction(function () use ($actor, $ticket, $datos, $motivo) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                if ($previa = $this->previa($actor, $ticket, $datos['token_envio'])) {
                    return $previa;
                }
                Gate::forUser($actor)->authorize('solicitarReapertura', $ticket);
                if ($ticket->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El ticket cambió. Actualiza la página.']);
                }
                $ordenId = $this->reglas->ordenRelacionadaId($ticket);
                $orden = $ordenId === null ? null : Operacion::query()->whereKey($ordenId)->lockForUpdate()->first(['id', 'estado']);
                if (($impedimento = $this->reglas->impedimento($ticket, $orden, true)) !== null) {
                    throw ValidationException::withMessages(['motivo' => $impedimento]);
                }
                $verificacion = $ticket->resoluciones()->orderByDesc('numero')->first()?->verificacion;
                if (! $verificacion || $verificacion->decision !== DecisionVerificacionTicket::Conforme) {
                    throw ValidationException::withMessages(['motivo' => 'El cierre no tiene una verificación conforme íntegra; debe revisarse en su expediente.']);
                }
                $destino = $this->reglas->estadoDestino($ticket);
                $cerradoAt = $ticket->cerrado_at;
                $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $ticket->version)
                    ->where('estado', EstadoTicket::Cerrado->value)->update([
                        'estado' => $destino->value, 'cerrado_at' => null,
                        'version' => $ticket->version + 1, 'updated_at' => now(),
                    ]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona cambió el ticket. Actualiza la página.']);
                }
                $seguimiento = $ticket->seguimientos()->forceCreate([
                    'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                    'tipo' => TipoSeguimientoTicket::Reapertura,
                    'nota' => 'Reapertura solicitada por quien reportó el ticket. Motivo: '.$motivo,
                    'estado_anterior' => EstadoTicket::Cerrado, 'estado_nuevo' => $destino,
                ]);
                $reapertura = $ticket->reaperturas()->forceCreate([
                    'numero' => (int) $ticket->reaperturas()->max('numero') + 1,
                    'token_envio' => $datos['token_envio'], 'origen' => OrigenReaperturaTicket::Solicitante,
                    'solicitada_por_id' => $actor->id, 'motivo' => $motivo,
                    'verificacion_ticket_id' => $verificacion->id, 'cerrado_at_anterior' => $cerradoAt,
                    'estado_nuevo' => $destino, 'seguimiento_ticket_id' => $seguimiento->id, 'operacion_id' => $orden?->id,
                ]);
                // El motivo queda en el seguimiento y la reapertura protegidos; la bitácora general guarda IDs y estados.
                $this->auditoria->registrarTicket('ticket.reapertura_solicitada', $ticket, $actor,
                    ['estado', 'seguimiento', 'reapertura', 'motivo'], [
                        'reapertura_id' => $reapertura->id, 'seguimiento_id' => $seguimiento->id,
                        'verificacion_id' => $verificacion->id, 'operacion_id' => $orden?->id,
                        'estado' => ['antes' => EstadoTicket::Cerrado->value, 'despues' => $destino->value],
                        'version' => $ticket->version + 1,
                    ]);
                // B-18: acto de continuidad sobre un ticket anterior a la inactivación de su proceso.
                app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket->refresh(), $actor, 'reabierto');

                return $reapertura;
            });
        } catch (UniqueConstraintViolationException $error) {
            if ($previa = $this->previa($actor, $ticket, $datos['token_envio'])) {
                return $previa;
            }
            throw $error;
        }
    }

    private function previa(User $actor, Ticket $ticket, string $token): ?ReaperturaTicket
    {
        $previa = ReaperturaTicket::query()->where('token_envio', $token)->first();
        if ($previa && ((int) $previa->ticket_id !== (int) $ticket->id || (int) $previa->solicitada_por_id !== (int) $actor->id)) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya no es válido. Abre nuevamente el ticket.']);
        }
        if ($previa) {
            $previa->wasRecentlyCreated = false;
        }

        return $previa;
    }
}
