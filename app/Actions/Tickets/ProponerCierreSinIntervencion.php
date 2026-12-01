<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\EvidenciaTicket;
use App\Models\ResolucionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Tickets\ArchivoEvidenciaTicket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * B-20 (D-07 §4.4.2): el Supervisor del proceso propone cerrar, sin intervención técnica, un ticket pendiente de
 * clasificación (el problema no existe o se resolvió sin trabajo técnico), con motivo y al menos una evidencia. No crea
 * orden ni asignación: registra una propuesta numerada (resoluciones_ticket.sin_intervencion) que verifica de forma
 * independiente un aprobador del área mediante DecidirVerificacionTicket. Quien la propone no puede verificarla.
 */
class ProponerCierreSinIntervencion
{
    public function __construct(private RegistrarAuditoria $auditoria, private ArchivoEvidenciaTicket $archivos) {}

    /** @param array{version: int, token_envio: string, motivo: string, comprobacion: string, evidencias?: array<int>} $datos */
    public function ejecutar(User $actor, Ticket $ticket, array $datos, ?UploadedFile $archivo = null): ResolucionTicket
    {
        Gate::forUser($actor)->authorize('view', $ticket);
        if ($previa = $this->previa($actor, $ticket, $datos['token_envio'])) {
            return $previa;
        }
        // Comprobación previa para no guardar archivos de quien no puede proponer; se repite con el ticket bloqueado.
        Gate::forUser($actor)->authorize('proponerCierreSinIntervencion', $ticket);
        $guardado = $archivo ? $this->archivos->guardar($ticket, $archivo) : null;

        try {
            return DB::transaction(function () use ($actor, $ticket, $datos, $guardado) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                if ($previa = $this->previa($actor, $ticket, $datos['token_envio'])) {
                    $this->archivos->eliminar($guardado['ruta'] ?? null);

                    return $previa;
                }
                Gate::forUser($actor)->authorize('proponerCierreSinIntervencion', $ticket);
                if ($ticket->estado !== EstadoTicket::PendienteClasificacion || $ticket->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El ticket cambió o ya no está pendiente de clasificación. Actualiza la página.']);
                }
                // No se crea una orden ficticia ni se cierra sin intervención lo que ya tiene una derivación principal.
                if ($ticket->ordenCorrectiva()->exists() || $ticket->proyectoVigente()->exists() || $ticket->ordenVigente()->exists()) {
                    throw ValidationException::withMessages(['motivo' => 'El ticket ya tiene una orden o un proyecto relacionado; no corresponde cerrarlo sin intervención.']);
                }
                $citadas = array_values(array_unique(array_map('intval', $datos['evidencias'] ?? [])));
                if ($citadas !== [] && EvidenciaTicket::query()->where('ticket_id', $ticket->id)->whereIn('id', $citadas)->count() !== count($citadas)) {
                    throw ValidationException::withMessages(['evidencias' => 'Solo pueden citarse evidencias ya registradas en este ticket.']);
                }
                if ($citadas === [] && $guardado === null) {
                    throw ValidationException::withMessages(['archivo' => 'Aporta al menos una evidencia que sustente el cierre sin intervención.']);
                }
                $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $ticket->version)
                    ->where('estado', EstadoTicket::PendienteClasificacion->value)->update([
                        'estado' => EstadoTicket::PendienteVerificacion->value,
                        'version' => $ticket->version + 1, 'updated_at' => now(),
                    ]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona cambió el ticket. Actualiza la página.']);
                }
                $numero = (int) $ticket->resoluciones()->max('numero') + 1;
                $seguimiento = $ticket->seguimientos()->forceCreate([
                    'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                    'tipo' => TipoSeguimientoTicket::Resolucion,
                    'nota' => "Cierre sin intervención n.º {$numero} propuesto para verificación independiente.",
                    'estado_anterior' => EstadoTicket::PendienteClasificacion, 'estado_nuevo' => EstadoTicket::PendienteVerificacion,
                ]);
                if ($guardado !== null) {
                    $citadas[] = (int) $ticket->evidencias()->forceCreate($guardado + [
                        'seguimiento_ticket_id' => $seguimiento->id, 'user_id' => $actor->id,
                    ])->id;
                }
                $resolucion = $ticket->resoluciones()->forceCreate([
                    'numero' => $numero, 'token_envio' => $datos['token_envio'], 'propuesta_por_id' => $actor->id,
                    'solucion' => trim($datos['motivo']), 'resultado' => trim($datos['comprobacion']),
                    'observaciones' => null, 'sin_intervencion' => true,
                ]);
                DB::table('evidencias_resolucion_ticket')->insert(array_map(fn (int $id) => [
                    'resolucion_ticket_id' => $resolucion->id, 'ticket_id' => $ticket->id, 'evidencia_ticket_id' => $id,
                ], $citadas));
                $this->auditoria->registrarTicket('ticket.cierre_sin_intervencion_propuesto', $ticket, $actor,
                    ['resolucion', 'estado', 'seguimiento', 'evidencia'], [
                        'resolucion_id' => $resolucion->id, 'seguimiento_id' => $seguimiento->id,
                        'evidencias' => count($citadas), 'version' => $ticket->version + 1,
                    ]);

                return $resolucion;
            });
        } catch (Throwable $error) {
            $this->archivos->eliminar($guardado['ruta'] ?? null);
            if ($error instanceof UniqueConstraintViolationException
                && ($previa = $this->previa($actor, $ticket, $datos['token_envio']))) {
                return $previa;
            }
            throw $error;
        }
    }

    private function previa(User $actor, Ticket $ticket, string $token): ?ResolucionTicket
    {
        $previa = ResolucionTicket::query()->where('token_envio', $token)->first();
        if ($previa && ((int) $previa->ticket_id !== (int) $ticket->id || (int) $previa->propuesta_por_id !== (int) $actor->id
            || ! $previa->sin_intervencion)) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya no es válido. Abre nuevamente el ticket.']);
        }
        if ($previa) {
            $previa->wasRecentlyCreated = false;
        }

        return $previa;
    }
}
