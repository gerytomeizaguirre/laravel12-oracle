<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\OrigenReaperturaTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\RectificacionVerificacionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DecidirRectificacionTicket
{
    public function __construct(private RegistrarAuditoria $auditoria, private VigenciaResolucionTicket $vigencia) {}

    public function ejecutar(User $actor, Ticket $ticket, RectificacionVerificacionTicket $solicitud,
        int $version, string $decision, string $motivo): RectificacionVerificacionTicket
    {
        $estado = EstadoRectificacionTicket::tryFrom($decision);
        if (! in_array($estado, [EstadoRectificacionTicket::Autorizada, EstadoRectificacionTicket::Rechazada], true)
            || mb_strlen(trim($motivo)) < 10) {
            throw ValidationException::withMessages(['decision' => 'Indica una decisión válida y un motivo suficiente.']);
        }
        $autorizada = $estado === EstadoRectificacionTicket::Autorizada;

        return DB::transaction(function () use ($actor, $ticket, $solicitud, $version, $estado, $autorizada, $motivo) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            $solicitud = RectificacionVerificacionTicket::query()->whereKey($solicitud->id)
                ->where('ticket_id', $ticket->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('decidirRectificacion', $ticket);
            if ($solicitud->estado !== EstadoRectificacionTicket::Pendiente || $ticket->version !== $version
                || $ticket->estado !== EstadoTicket::Cerrado || $ticket->ordenCorrectiva()->exists()
                || $ticket->proyectoVigente()->exists() || $ticket->ordenVigente()->exists()) {
                throw ValidationException::withMessages(['version' => 'La solicitud o el ticket cambió. Actualiza la página.']);
            }
            $verificacion = $ticket->verificaciones()->whereKey($solicitud->verificacion_ticket_id)->firstOrFail();
            $resolucion = $ticket->resoluciones()->whereKey($verificacion->resolucion_ticket_id)->firstOrFail();
            if ((int) $ticket->verificaciones()->max('id') !== (int) $verificacion->id
                || (int) $actor->id === (int) $solicitud->solicitada_por_id
                || (int) $actor->id === (int) $verificacion->verificada_por_id
                || $ticket->asignaciones()->where('responsable_id', $actor->id)->exists()
                || $this->vigencia->impedimentoVerificacion($actor, $ticket, $resolucion) !== null) {
                throw ValidationException::withMessages(['decision' => 'La decisión exige una persona independiente de la solicitud, atención y verificación original.']);
            }
            if ($autorizada && $verificacion->rectificada()) {
                throw ValidationException::withMessages(['decision' => 'La verificación ya fue rectificada.']);
            }
            $afectadas = RectificacionVerificacionTicket::query()->whereKey($solicitud->id)
                ->where('estado', EstadoRectificacionTicket::Pendiente->value)->update([
                    'estado' => $estado->value, 'decidida_por_id' => $actor->id, 'motivo_decision' => trim($motivo),
                    'decidida_at' => now(), 'updated_at' => now(),
                ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['decision' => 'La solicitud ya fue decidida.']);
            }
            if ($autorizada) {
                $cambiado = Ticket::query()->whereKey($ticket->id)->where('version', $version)
                    ->where('estado', EstadoTicket::Cerrado->value)->update([
                        'estado' => EstadoTicket::PendienteVerificacion->value, 'cerrado_at' => null,
                        'version' => $version + 1, 'updated_at' => now(),
                    ]);
                if ($cambiado !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona modificó el ticket.']);
                }
            }
            $seguimiento = $ticket->seguimientos()->forceCreate([
                'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                'tipo' => TipoSeguimientoTicket::Rectificacion,
                'nota' => 'Rectificación de verificación n.º '.$verificacion->id.' '.$estado->value.'. Motivo: '.trim($motivo),
                'estado_anterior' => EstadoTicket::Cerrado,
                'estado_nuevo' => $autorizada ? EstadoTicket::PendienteVerificacion : EstadoTicket::Cerrado,
            ]);
            // Integración B-19/B-28: la rectificación autorizada abre un ciclo propio en reaperturas_ticket (origen
            // «rectificacion»), distinto de la reapertura del solicitante, numerado con los demás ciclos del ticket y
            // ligado a su solicitud (único: un ciclo por rectificación). El cierre reabierto queda registrado.
            $ciclo = $autorizada ? $ticket->reaperturas()->forceCreate([
                'numero' => (int) $ticket->reaperturas()->max('numero') + 1, 'token_envio' => (string) Str::uuid(),
                'origen' => OrigenReaperturaTicket::Rectificacion, 'solicitada_por_id' => $solicitud->solicitada_por_id,
                'motivo' => $solicitud->motivo, 'verificacion_ticket_id' => $verificacion->id,
                'cerrado_at_anterior' => $ticket->cerrado_at, 'estado_nuevo' => EstadoTicket::PendienteVerificacion,
                'seguimiento_ticket_id' => $seguimiento->id, 'operacion_id' => null,
                'rectificacion_verificacion_ticket_id' => $solicitud->id,
            ]) : null;
            $this->auditoria->registrarTicket('ticket.rectificacion_'.$estado->value, $ticket, $actor,
                ['rectificacion', ...($autorizada ? ['estado', 'reapertura'] : []), 'seguimiento'],
                ['rectificacion_id' => $solicitud->id, 'verificacion_id' => $verificacion->id,
                    'seguimiento_id' => $seguimiento->id, ...($ciclo ? ['reapertura_id' => $ciclo->id] : []),
                    'version' => $autorizada ? $version + 1 : $version]);
            app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket->refresh(), $actor, 'rectificacion_decidida');

            return $solicitud->refresh();
        });
    }
}
