<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\EvidenciaTicket;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProponerResolucionTicket
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    /** @param array{version: int, token_envio: string, solucion: string, resultado: string, observaciones?: ?string} $datos */
    public function ejecutar(User $actor, Ticket $ticket, array $datos): ResolucionTicket
    {
        return DB::transaction(function () use ($actor, $ticket, $datos) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
            Gate::forUser($actor)->authorize('proponerResolucion', $ticket);
            $previa = ResolucionTicket::query()->where('token_envio', $datos['token_envio'])->first();
            if ($previa) {
                if ((int) $previa->ticket_id !== (int) $ticket->id || (int) $previa->propuesta_por_id !== (int) $actor->id) {
                    throw ValidationException::withMessages(['token_envio' => 'Este formulario ya no es válido.']);
                }
                $previa->wasRecentlyCreated = false;

                return $previa;
            }
            if ($ticket->estado !== EstadoTicket::EnAtencion || $ticket->version !== (int) $datos['version']) {
                throw ValidationException::withMessages(['version' => 'El ticket cambió o ya no está en atención. Actualiza la página.']);
            }
            $citadas = array_values(array_unique(array_map('intval', $datos['evidencias'] ?? [])));
            if ($citadas !== [] && EvidenciaTicket::query()->where('ticket_id', $ticket->id)->whereIn('id', $citadas)->count() !== count($citadas)) {
                throw ValidationException::withMessages(['evidencias' => 'Solo pueden citarse evidencias ya registradas en este ticket.']);
            }
            $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $datos['version'])
                ->where('estado', EstadoTicket::EnAtencion->value)->update([
                    'estado' => EstadoTicket::PendienteVerificacion->value,
                    'version' => $ticket->version + 1, 'updated_at' => now(),
                ]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['version' => 'Otra persona cambió el ticket. Actualiza la página.']);
            }
            $resolucion = $ticket->resoluciones()->forceCreate([
                'numero' => (int) $ticket->resoluciones()->max('numero') + 1,
                'token_envio' => $datos['token_envio'], 'propuesta_por_id' => $actor->id,
                'solucion' => trim($datos['solucion']), 'resultado' => trim($datos['resultado']),
                'observaciones' => isset($datos['observaciones']) ? trim($datos['observaciones']) ?: null : null,
            ]);
            if ($citadas !== []) {
                DB::table('evidencias_resolucion_ticket')->insert(array_map(fn (int $id) => [
                    'resolucion_ticket_id' => $resolucion->id, 'ticket_id' => $ticket->id, 'evidencia_ticket_id' => $id,
                ], $citadas));
            }
            $seguimiento = $ticket->seguimientos()->forceCreate([
                'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                'tipo' => TipoSeguimientoTicket::Resolucion,
                'nota' => "Resolución n.º {$resolucion->numero} presentada para verificación.",
                'estado_anterior' => EstadoTicket::EnAtencion, 'estado_nuevo' => EstadoTicket::PendienteVerificacion,
            ]);
            $this->auditoria->registrarTicket('ticket.resolucion_propuesta', $ticket, $actor,
                ['resolucion', 'estado', 'seguimiento'], ['resolucion_id' => $resolucion->id,
                    'seguimiento_id' => $seguimiento->id, 'version' => $ticket->version + 1]);

            // B-18: acto de continuidad sobre un ticket anterior a la inactivación de su proceso.
            app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket, $actor, 'resolucion_propuesta');

            return $resolucion;
        });
    }
}
