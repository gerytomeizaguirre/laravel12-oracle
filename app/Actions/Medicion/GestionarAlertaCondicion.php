<?php

namespace App\Actions\Medicion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoAlertaCondicion;
use App\Models\AlertaCondicion;
use App\Models\Operacion;
use App\Models\SeguimientoAlertaCondicion;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-08 §3.3: seguimiento y decisión humana de una alerta de condición. Decidir NO crea trabajo: descarta con
 * justificación o vincula un ticket u orden ya existente del MISMO activo (creados por sus propios flujos y permisos).
 * La decisión se escribe de forma condicional (una sola vez) y libera la clave de alerta abierta del medidor.
 */
class GestionarAlertaCondicion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function anotar(User $actor, AlertaCondicion $alerta, string $texto): SeguimientoAlertaCondicion
    {
        $texto = trim($texto);
        if (mb_strlen($texto) < 3) {
            throw ValidationException::withMessages(['texto' => 'Escribe la nota de seguimiento.']);
        }

        return DB::transaction(function () use ($actor, $alerta, $texto) {
            $alerta = AlertaCondicion::query()->lockForUpdate()->findOrFail($alerta->id);
            Gate::forUser($actor)->authorize('anotar', $alerta);
            $nota = (new SeguimientoAlertaCondicion)->forceFill(['alerta_condicion_id' => $alerta->id, 'autor_id' => $actor->id, 'tipo' => 'nota', 'texto' => $texto]);
            $nota->save();
            $this->auditoria->registrarMedicion('alerta_condicion.seguimiento', 'alerta_condicion', $alerta->id, $actor, ['seguimiento']);

            return $nota;
        });
    }

    public function decidir(User $actor, AlertaCondicion $alerta, string $decision, string $motivo, ?int $vinculoId): AlertaCondicion
    {
        $estado = match ($decision) {
            'descartar' => EstadoAlertaCondicion::Descartada,
            'ticket' => EstadoAlertaCondicion::Ticket,
            'orden' => EstadoAlertaCondicion::Propuesta,
            default => throw ValidationException::withMessages(['decision' => 'Elige una decisión válida.']),
        };
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Justifica la decisión (al menos 5 caracteres).']);
        }

        return DB::transaction(function () use ($actor, $alerta, $estado, $motivo, $vinculoId) {
            $alerta = AlertaCondicion::query()->lockForUpdate()->findOrFail($alerta->id);
            Gate::forUser($actor)->authorize('decidir', $alerta);
            $ticketId = $operacionId = null;
            if ($estado === EstadoAlertaCondicion::Ticket) {
                $ticket = $vinculoId ? Ticket::query()->find($vinculoId) : null;
                if (! $ticket || (int) $ticket->activo_id !== (int) $alerta->activo_id || ! Gate::forUser($actor)->allows('view', $ticket)) {
                    throw ValidationException::withMessages(['vinculo_id' => 'Indica un ticket existente del mismo activo al que tengas acceso.']);
                }
                $ticketId = $ticket->id;
            } elseif ($estado === EstadoAlertaCondicion::Propuesta) {
                $orden = $vinculoId ? Operacion::query()->find($vinculoId) : null;
                if (! $orden || (int) $orden->activo_id !== (int) $alerta->activo_id || ! Gate::forUser($actor)->allows('view', $orden)) {
                    throw ValidationException::withMessages(['vinculo_id' => 'Indica una orden de trabajo existente del mismo activo a la que tengas acceso.']);
                }
                $operacionId = $orden->id;
            }
            $afectadas = AlertaCondicion::query()->whereKey($alerta->id)->where('estado', EstadoAlertaCondicion::Abierta->value)
                ->update(['estado' => $estado->value, 'abierta_clave' => null, 'decidida_por_id' => $actor->id, 'decidida_at' => now(),
                    'motivo_decision' => $motivo, 'ticket_id' => $ticketId, 'operacion_id' => $operacionId, 'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['decision' => 'La alerta ya fue decidida por otra persona. Actualiza la página.']);
            }
            (new SeguimientoAlertaCondicion)->forceFill(['alerta_condicion_id' => $alerta->id, 'autor_id' => $actor->id, 'tipo' => 'decision',
                'texto' => $estado->etiqueta().': '.$motivo])->save();
            $this->auditoria->registrarMedicion('alerta_condicion.decidida', 'alerta_condicion', $alerta->id, $actor, ['estado', 'decision'], [
                'estado' => ['antes' => EstadoAlertaCondicion::Abierta->value, 'despues' => $estado->value],
                'ticket_id' => $ticketId, 'operacion_id' => $operacionId,
            ]);

            return $alerta->refresh();
        });
    }
}
