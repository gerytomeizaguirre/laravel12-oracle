<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\EncuestaTicket;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Encuesta de satisfacción (docs/SATISFACCION_COMPRA_DESDE_TRABAJO.md): calificación de 1 a 5 y comentario opcional del
 * solicitante sobre su ticket cerrado. Una por ticket (restricción única); guarda quién atendió y el proceso.
 */
class RegistrarEncuestaTicket
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, Ticket $ticket, mixed $calificacion, ?string $comentario): EncuestaTicket
    {
        $valor = is_numeric($calificacion) ? (int) $calificacion : 0;
        if ($valor < 1 || $valor > 5 || (string) $valor !== trim((string) $calificacion)) {
            throw ValidationException::withMessages(['calificacion' => 'Elige una calificación de 1 a 5.']);
        }
        $comentario = trim((string) $comentario) === '' ? null : trim((string) $comentario);
        if ($comentario !== null && mb_strlen($comentario) > 1000) {
            throw ValidationException::withMessages(['comentario' => 'El comentario admite hasta 1000 caracteres.']);
        }

        try {
            return DB::transaction(function () use ($actor, $ticket, $valor, $comentario) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                Gate::forUser($actor)->authorize('calificar', $ticket);
                $encuesta = (new EncuestaTicket)->forceFill(['ticket_id' => $ticket->id, 'user_id' => $actor->id, 'responsable_id' => $ticket->responsable_id,
                    'proceso_id' => $ticket->proceso_id, 'calificacion' => $valor, 'comentario' => $comentario]);
                $encuesta->save();
                $this->auditoria->registrarEncuesta($encuesta, $actor, array_values(array_filter(['ticket_id', 'calificacion', $comentario ? 'comentario' : null])),
                    ['ticket_id' => ['antes' => null, 'despues' => $ticket->id], 'calificacion' => ['antes' => null, 'despues' => $valor]]);

                return $encuesta;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['calificacion' => 'Este ticket ya fue calificado.']);
        }
    }
}
