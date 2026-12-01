<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\DecisionVerificacionTicket;
use App\Enums\EstadoRectificacionTicket;
use App\Enums\EstadoTicket;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Evidencia;
use App\Models\RectificacionVerificacionTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SolicitarRectificacionTicket
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, array $datos, UploadedFile $archivo): RectificacionVerificacionTicket
    {
        Gate::forUser($actor)->authorize('solicitarRectificacion', $ticket);
        if (mb_strlen(trim((string) ($datos['motivo'] ?? ''))) < 10 || ! Str::isUuid((string) ($datos['token_envio'] ?? ''))
            || ! isset($datos['version']) || ! is_numeric($datos['version'])) {
            throw ValidationException::withMessages(['rectificacion' => 'Motivo, versión y token de solicitud válidos son obligatorios.']);
        }
        if ($previa = $this->previa($actor, $ticket, $datos['token_envio'])) {
            return $previa;
        }
        $mime = (string) $archivo->getMimeType();
        $extensiones = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];
        if (! isset($extensiones[$mime])) {
            throw ValidationException::withMessages(['archivo' => 'Solo se admiten archivos JPG, PNG o PDF.']);
        }
        $ruta = 'evidencias/tickets/'.$ticket->id.'/'.Str::uuid().'.'.$extensiones[$mime];
        $nombreBase = pathinfo(str_replace('\\', '/', $archivo->getClientOriginalName()), PATHINFO_FILENAME);
        $nombreBase = trim(preg_replace('/[\x00-\x1F\x7F"\/:*?<>|]+/u', '', $nombreBase) ?? '');
        $nombre = Str::limit($nombreBase === '' ? 'rectificacion' : $nombreBase, 200, '').'.'.$extensiones[$mime];
        if (Storage::disk(Evidencia::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta)) === false) {
            throw new \RuntimeException('No se pudo guardar la evidencia de rectificación.');
        }

        try {
            return DB::transaction(function () use ($actor, $ticket, $datos, $archivo, $mime, $ruta, $nombre) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                Gate::forUser($actor)->authorize('solicitarRectificacion', $ticket);
                if ($previa = $this->previa($actor, $ticket, $datos['token_envio'])) {
                    Storage::disk(Evidencia::DISCO)->delete($ruta);

                    return $previa;
                }
                if ($ticket->version !== (int) $datos['version'] || $ticket->estado !== EstadoTicket::Cerrado
                    || $ticket->cerrado_at === null
                    || $ticket->ordenCorrectiva()->exists() || $ticket->proyectoVigente()->exists() || $ticket->ordenVigente()->exists()) {
                    throw ValidationException::withMessages(['version' => 'El ticket no admite esta rectificación o cambió. Actualiza la página.']);
                }
                $resolucion = $ticket->resoluciones()->orderByDesc('numero')->first();
                $verificacion = $resolucion?->verificacion;
                if ($verificacion?->decision !== DecisionVerificacionTicket::Conforme
                    || $verificacion->rectificaciones()->whereIn('estado', [EstadoRectificacionTicket::Pendiente->value,
                        EstadoRectificacionTicket::Autorizada->value])->exists()) {
                    throw ValidationException::withMessages(['rectificacion' => 'La verificación no admite otra solicitud pendiente o autorizada.']);
                }
                $seguimiento = $ticket->seguimientos()->forceCreate([
                    'user_id' => $actor->id, 'token_envio' => (string) Str::uuid(),
                    'tipo' => TipoSeguimientoTicket::Rectificacion,
                    'nota' => 'Solicitud de rectificación de la verificación n.º '.$verificacion->id.'. Motivo: '.trim($datos['motivo']),
                ]);
                $evidencia = $ticket->evidencias()->forceCreate([
                    'seguimiento_ticket_id' => $seguimiento->id, 'user_id' => $actor->id,
                    'nombre_original' => $nombre, 'ruta' => $ruta, 'mime' => $mime, 'tamano' => $archivo->getSize(),
                ]);
                $solicitud = $ticket->rectificaciones()->forceCreate([
                    'verificacion_ticket_id' => $verificacion->id, 'token_envio' => $datos['token_envio'],
                    'solicitada_por_id' => $actor->id, 'motivo' => trim($datos['motivo']),
                    'evidencia_ticket_id' => $evidencia->id, 'estado' => EstadoRectificacionTicket::Pendiente,
                ]);
                $this->auditoria->registrarTicket('ticket.rectificacion_solicitada', $ticket, $actor,
                    ['rectificacion', 'evidencia'], ['rectificacion_id' => $solicitud->id, 'verificacion_id' => $verificacion->id,
                        'seguimiento_id' => $seguimiento->id, 'evidencia_id' => $evidencia->id]);
                app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket, $actor, 'rectificacion_solicitada');

                return $solicitud;
            });
        } catch (Throwable $error) {
            Storage::disk(Evidencia::DISCO)->delete($ruta);
            if ($error instanceof UniqueConstraintViolationException
                && ($previa = $this->previa($actor, $ticket, $datos['token_envio']))) {
                return $previa;
            }
            throw $error;
        }
    }

    private function previa(User $actor, Ticket $ticket, string $token): ?RectificacionVerificacionTicket
    {
        $previa = RectificacionVerificacionTicket::query()->where('token_envio', $token)->first();
        if ($previa && ((int) $previa->ticket_id !== (int) $ticket->id
            || (int) $previa->solicitada_por_id !== (int) $actor->id)) {
            throw ValidationException::withMessages(['rectificacion' => 'El formulario ya fue utilizado. Abre nuevamente el ticket.']);
        }
        if ($previa) {
            $previa->wasRecentlyCreated = false;
        }

        return $previa;
    }
}
