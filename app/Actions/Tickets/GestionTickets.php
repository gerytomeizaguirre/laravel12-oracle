<?php

namespace App\Actions\Tickets;

use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoTicket;
use App\Enums\Prioridad;
use App\Enums\TipoTicket;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Casos de uso del ticket (versión reducida): registrar sobre un activo visible (también desde su QR), evaluar,
 * generar el correctivo o descartar con motivo, y resolverlo o reabrir la evaluación según termine el correctivo.
 */
class GestionTickets
{
    public function __construct(private RegistrarAuditoria $auditoria, private RegistrarEnvioUnico $envios, private GestionMantenimientos $mantenimientos) {}

    /** @param array{token_envio: string, activo_id: int, tipo: string, titulo: string, descripcion: string} $datos */
    public function registrar(User $actor, array $datos): Ticket
    {
        return $this->envios->ejecutar(Ticket::class, $actor, $datos['token_envio'], fn () => DB::transaction(function () use ($actor, $datos) {
            Gate::forUser($actor)->authorize('create', Ticket::class);
            $activo = Activo::query()->visiblePara($actor)->where('activo', true)->lockForUpdate()->find($datos['activo_id']);
            if (! $activo) {
                throw ValidationException::withMessages(['activo_id' => 'Elige un activo vigente de tu alcance.']);
            }
            $ticket = (new Ticket)->forceFill([
                // Temporal de 29 caracteres: cabe en la columna de 32 que MySQL impone (SQLite no la comprueba).
                'codigo' => 'TMP'.strtoupper((string) Str::ulid()), 'token_envio' => $datos['token_envio'],
                'tipo' => TipoTicket::from($datos['tipo']), 'titulo' => $datos['titulo'], 'descripcion' => $datos['descripcion'],
                'activo_id' => $activo->id,
                'infraestructura_id' => $activo->infraestructura_id, 'creado_por_id' => $actor->id,
                'estado' => EstadoTicket::Registrado, 'version' => 1,
            ]);
            $ticket->save();
            // Código corto y legible, como el resto (MNT-000123): se fija una sola vez, dentro de la misma transacción.
            $codigo = sprintf('TCK-%06d', $ticket->id);
            Ticket::query()->whereKey($ticket->id)->update(['codigo' => $codigo]);
            $ticket->forceFill(['codigo' => $codigo])->syncOriginal();
            $this->auditoria->registrarTicket('ticket.creado', $ticket, $actor, ['codigo', 'tipo', 'titulo', 'descripcion', 'activo_id', 'infraestructura_id', 'estado'],
                ['codigo' => $ticket->codigo, 'tipo' => $ticket->tipo->value, 'activo_id' => $activo->id,
                    'infraestructura_id' => $activo->infraestructura_id, 'estado' => $ticket->estado->value]);

            return $ticket;
        }));
    }

    /** El Supervisor toma el ticket para evaluarlo. */
    public function evaluar(User $actor, Ticket $ticket): Ticket
    {
        return DB::transaction(function () use ($actor, $ticket) {
            $actual = $this->bloquearParaDecidir($actor, $ticket);
            if ($actual->estado === EstadoTicket::Registrado) {
                $actual->forceFill(['estado' => EstadoTicket::EnEvaluacion, 'evaluado_por_id' => $actor->id, 'evaluado_at' => now(),
                    'version' => $actual->version + 1])->save();
                $this->auditar('ticket.en_evaluacion', $actual, $actor);
            }

            return $actual;
        });
    }

    /**
     * Genera el correctivo sobre el activo del ticket (Planificado, con la prioridad y el responsable indicados).
     *
     * @param  array{fecha_programada: string, prioridad?: ?string, responsable_id?: ?int}  $datos
     */
    public function generarCorrectivo(User $actor, Ticket $ticket, array $datos): Mantenimiento
    {
        return DB::transaction(function () use ($actor, $ticket, $datos) {
            $actual = $this->bloquearParaDecidir($actor, $ticket);
            $mantenimiento = $this->mantenimientos->crear($actor, [
                'activo_id' => $actual->activo_id, 'tipo' => 'correctivo', 'nombre' => mb_substr('Correctivo · '.$actual->titulo, 0, 150),
                'descripcion' => $actual->descripcion, 'fecha_programada' => $datos['fecha_programada'],
                'prioridad' => $datos['prioridad'] ?? null, 'responsable_id' => $datos['responsable_id'] ?? null,
            ]);
            $actual->forceFill(['estado' => EstadoTicket::ConMantenimiento, 'mantenimiento_id' => $mantenimiento->id,
                'prioridad' => isset($datos['prioridad']) ? Prioridad::from($datos['prioridad']) : $actual->prioridad,
                'evaluado_por_id' => $actual->evaluado_por_id ?? $actor->id, 'evaluado_at' => $actual->evaluado_at ?? now(),
                'version' => $actual->version + 1])->save();
            $this->auditar('ticket.con_mantenimiento', $actual, $actor, ['mantenimiento_id' => $mantenimiento->id]);

            return $mantenimiento;
        });
    }

    public function descartar(User $actor, Ticket $ticket, string $motivo): Ticket
    {
        return DB::transaction(function () use ($actor, $ticket, $motivo) {
            $actual = $this->bloquearParaDecidir($actor, $ticket);
            $actual->forceFill(['estado' => EstadoTicket::Descartado, 'motivo_descarte' => $motivo, 'descartado_at' => now(),
                'evaluado_por_id' => $actual->evaluado_por_id ?? $actor->id, 'evaluado_at' => $actual->evaluado_at ?? now(),
                'cerrado_at' => now(), 'version' => $actual->version + 1])->save();
            // El motivo no se copia a la bitácora (solo el nombre del campo).
            $this->auditoria->registrarTicket('ticket.descartado', $actual, $actor, ['estado', 'motivo'], ['estado' => $actual->estado->value]);

            return $actual;
        });
    }

    /**
     * Al cerrar el correctivo, su ticket queda resuelto; si se cancela, vuelve a evaluación para decidir de nuevo.
     * Se llama dentro de la transacción del mantenimiento.
     */
    public function alTerminarCorrectivo(User $actor, Mantenimiento $mantenimiento, bool $cerrado): void
    {
        $ticket = Ticket::query()->where('mantenimiento_id', $mantenimiento->id)->lockForUpdate()->first();
        if (! $ticket || $ticket->estado !== EstadoTicket::ConMantenimiento) {
            return;
        }
        if ($cerrado) {
            $ticket->forceFill(['estado' => EstadoTicket::Resuelto, 'resuelto_at' => now(), 'cerrado_at' => now(), 'version' => $ticket->version + 1])->save();
            $this->auditar('ticket.resuelto', $ticket, $actor, ['mantenimiento_id' => $mantenimiento->id]);
        } else {
            $ticket->forceFill(['estado' => EstadoTicket::EnEvaluacion, 'mantenimiento_id' => null, 'version' => $ticket->version + 1])->save();
            $this->auditar('ticket.correctivo_cancelado', $ticket, $actor, ['mantenimiento_id' => $mantenimiento->id]);
        }
    }

    private function bloquearParaDecidir(User $actor, Ticket $ticket): Ticket
    {
        $actual = Ticket::query()->with('activo')->lockForUpdate()->findOrFail($ticket->id);
        if (! $actual->estado->pendienteDeDecision()) {
            throw ValidationException::withMessages(['ticket' => 'El ticket ya tiene una decisión («'.$actual->estado->etiqueta().'»).']);
        }
        Gate::forUser($actor)->authorize('decidir', $actual);

        return $actual;
    }

    private function auditar(string $accion, Ticket $ticket, User $actor, array $extra = []): void
    {
        $this->auditoria->registrarTicket($accion, $ticket, $actor, array_merge(['estado'], array_keys($extra)),
            ['estado' => $ticket->estado->value] + $extra);
    }
}
