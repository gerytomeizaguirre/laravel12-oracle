<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\Rol;
use App\Enums\TipoSeguimientoTicket;
use App\Models\Evidencia;
use App\Models\SeguimientoTicket;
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

class RegistrarSeguimientoTicket
{
    private const EXTENSION_POR_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, array $datos, ?UploadedFile $archivo): SeguimientoTicket
    {
        Gate::forUser($actor)->authorize('agregarSeguimiento', $ticket);
        if ($previo = $this->previo($actor, $ticket, $datos['token_envio'])) {
            return $previo;
        }
        $ruta = null;
        $mime = null;
        $nombre = null;
        $tamano = null;
        if ($archivo) {
            $mime = (string) $archivo->getMimeType();
            if (! isset(self::EXTENSION_POR_MIME[$mime])) {
                throw ValidationException::withMessages(['archivo' => 'Solo se admiten archivos JPG, PNG o PDF.']);
            }
            $extension = self::EXTENSION_POR_MIME[$mime];
            $ruta = 'evidencias/tickets/'.$ticket->id.'/'.Str::uuid().'.'.$extension;
            $base = pathinfo(str_replace('\\', '/', $archivo->getClientOriginalName()), PATHINFO_FILENAME);
            $base = trim(preg_replace('/[\x00-\x1F\x7F"\/:*?<>|]+/u', '', $base) ?? '');
            $nombre = Str::limit($base === '' ? 'evidencia' : $base, 200, '').'.'.$extension;
            $tamano = (int) $archivo->getSize();
            if (Storage::disk(Evidencia::DISCO)->putFileAs(dirname($ruta), $archivo, basename($ruta)) === false) {
                throw new \RuntimeException('No se pudo guardar la evidencia del ticket.');
            }
        }

        try {
            return DB::transaction(function () use ($actor, $ticket, $datos, $ruta, $mime, $nombre, $tamano) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                Gate::forUser($actor)->authorize('agregarSeguimiento', $ticket);
                if ($previo = $this->previo($actor, $ticket, $datos['token_envio'])) {
                    if ($ruta !== null) {
                        Storage::disk(Evidencia::DISCO)->delete($ruta);
                    }

                    return $previo;
                }
                if ($ticket->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El ticket cambió mientras escribías. Actualiza la página.']);
                }
                $tipo = TipoSeguimientoTicket::from($datos['tipo']);
                if ($actor->rolDefinido() === Rol::Operador && $tipo === TipoSeguimientoTicket::Observacion
                    || $actor->rolDefinido() !== Rol::Operador && $tipo !== TipoSeguimientoTicket::Observacion) {
                    throw ValidationException::withMessages(['tipo' => 'Selecciona un tipo de seguimiento permitido para tu función.']);
                }
                $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $datos['version'])->update([
                    'version' => $ticket->version + 1, 'updated_at' => now(),
                ]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona modificó el ticket. Actualiza la página.']);
                }
                $seguimiento = $ticket->seguimientos()->forceCreate([
                    'token_envio' => $datos['token_envio'], 'user_id' => $actor->id,
                    'tipo' => $tipo, 'nota' => trim($datos['nota']),
                ]);
                $evidencia = null;
                if ($ruta !== null) {
                    $evidencia = $ticket->evidencias()->forceCreate([
                        'seguimiento_ticket_id' => $seguimiento->id, 'user_id' => $actor->id,
                        'nombre_original' => $nombre, 'ruta' => $ruta, 'mime' => $mime, 'tamano' => $tamano,
                    ]);
                }
                // El texto queda en el seguimiento protegido; la bitácora general solo guarda IDs y tipo.
                $this->auditoria->registrarTicket('ticket.seguimiento_registrado', $ticket, $actor,
                    ['seguimiento', ...($evidencia ? ['evidencia'] : [])],
                    ['seguimiento_id' => $seguimiento->id, 'evidencia_id' => $evidencia?->id]);

                // B-18: acto de continuidad sobre un ticket anterior a la inactivación de su proceso.
                app(ContinuidadTicket::class)->registrar($this->auditoria, $ticket, $actor, 'seguimiento_registrado');

                return $seguimiento;
            });
        } catch (Throwable $error) {
            if ($ruta !== null) {
                Storage::disk(Evidencia::DISCO)->delete($ruta);
            }
            if ($error instanceof UniqueConstraintViolationException
                && ($previo = $this->previo($actor, $ticket, $datos['token_envio']))) {
                return $previo;
            }
            throw $error;
        }
    }

    private function previo(User $actor, Ticket $ticket, string $token): ?SeguimientoTicket
    {
        $previo = SeguimientoTicket::query()->where('token_envio', $token)->first();
        if ($previo && ((int) $previo->ticket_id !== (int) $ticket->id || (int) $previo->user_id !== (int) $actor->id)) {
            throw ValidationException::withMessages(['acceso' => 'El formulario ya fue utilizado. Abre nuevamente el ticket.']);
        }
        if ($previo) {
            $previo->wasRecentlyCreated = false;
        }

        return $previo;
    }
}
