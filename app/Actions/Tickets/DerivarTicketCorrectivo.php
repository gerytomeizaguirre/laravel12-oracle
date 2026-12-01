<?php

namespace App\Actions\Tickets;

use App\Actions\Mantenimiento\RegistrarMantenimientoCorrectivo;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Enums\TipoSeguimientoTicket;
use App\Enums\TipoTicket;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DerivarTicketCorrectivo
{
    public function __construct(
        private RegistrarMantenimientoCorrectivo $registrar,
        private RegistrarAuditoria $auditoria,
    ) {}

    /** @param array{version: int, supervisor_id: int, fecha_inicio: string, fecha_limite: string} $datos */
    public function ejecutar(User $actor, Ticket $ticket, array $datos): Operacion
    {
        try {
            return DB::transaction(function () use ($actor, $ticket, $datos) {
                $ticket = Ticket::query()->lockForUpdate()->findOrFail($ticket->id);
                Gate::forUser($actor)->authorize('derivarCorrectivo', $ticket);

                $previa = OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->first();
                if ($previa) {
                    $operacion = $previa->operacion;
                    $operacion->wasRecentlyCreated = false;

                    return $operacion;
                }
                if ($ticket->proyectoVigente()->exists()) {
                    throw ValidationException::withMessages(['ticket' => 'El ticket ya está asociado a un proyecto; no puede generar además una orden correctiva.']);
                }
                // B-13: una sola relación principal por ticket.
                if ($ticket->ordenVigente()->exists()) {
                    throw ValidationException::withMessages(['ticket' => 'El ticket ya está asociado a una orden general o preventiva; retira esa asociación con motivo antes de derivarlo.']);
                }
                if ($ticket->version !== (int) $datos['version']) {
                    throw ValidationException::withMessages(['version' => 'El ticket cambió. Actualiza la página antes de derivarlo.']);
                }
                if ($ticket->tipo !== TipoTicket::Falla || $ticket->prioridad === null || $ticket->clasificado_at === null
                    || ! in_array($ticket->estado, [EstadoTicket::Asignado, EstadoTicket::EnAtencion], true)) {
                    throw ValidationException::withMessages(['ticket' => 'Solo una falla clasificada y asignada puede generar una orden correctiva.']);
                }
                $responsable = User::query()->whereKey($ticket->responsable_id)->where('activo', true)->lockForUpdate()->first();
                if (! $responsable || $responsable->rolDefinido() !== Rol::Operador
                    || (int) $responsable->area_id !== (int) $ticket->proceso->area_id
                    || ! $ticket->proceso->tieneAccesoExplicito($responsable)) {
                    throw ValidationException::withMessages(['ticket' => 'El responsable del ticket ya no está autorizado para este proceso.']);
                }
                if (($ticket->subarea_id && (! $ticket->subarea?->activo || (int) $ticket->subarea->proceso_id !== (int) $ticket->proceso_id))
                    || ($ticket->activo_id && (! $ticket->activo?->activo || (int) $ticket->activo->proceso_id !== (int) $ticket->proceso_id
                        || $ticket->activo->subarea_id !== $ticket->subarea_id))) {
                    throw ValidationException::withMessages(['ticket' => 'El activo o la subárea del ticket ya no tiene un contexto válido.']);
                }

                $afectadas = Ticket::query()->whereKey($ticket->id)->where('version', $datos['version'])->update([
                    'version' => $ticket->version + 1, 'updated_at' => now(),
                ]);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['version' => 'Otra persona modificó el ticket. Actualiza la página.']);
                }

                $operacion = $this->registrar->ejecutar($actor, [
                    'titulo' => $ticket->titulo,
                    'falla_reportada' => $ticket->descripcion,
                    'fecha_reporte' => $ticket->created_at->timezone(Operacion::ZONA)->format('Y-m-d\TH:i'),
                    'proceso_id' => $ticket->proceso_id,
                    'subarea_id' => $ticket->subarea_id,
                    'activo_id' => $ticket->activo_id,
                    'supervisor_id' => $datos['supervisor_id'],
                    'ejecutor_id' => $responsable->id,
                    'prioridad' => $ticket->prioridad->value,
                    'fecha_inicio' => $datos['fecha_inicio'],
                    'fecha_limite' => $datos['fecha_limite'],
                ], null, $ticket);

                $seguimiento = $ticket->seguimientos()->forceCreate([
                    'user_id' => $actor->id,
                    'token_envio' => (string) Str::uuid(),
                    'tipo' => TipoSeguimientoTicket::Derivacion,
                    'nota' => "Orden correctiva {$operacion->codigo} generada en borrador. Requiere planificación y autorización técnica.",
                ]);
                $this->auditoria->registrarTicket('ticket.derivado_correctivo', $ticket, $actor,
                    ['seguimiento'], ['seguimiento_id' => $seguimiento->id,
                        'orden_correctiva_id' => $operacion->ordenCorrectiva->id,
                        'operacion_id' => $operacion->id, 'version' => $ticket->version + 1]);

                return $operacion;
            });
        } catch (UniqueConstraintViolationException $error) {
            $previa = OrdenCorrectiva::query()->where('ticket_id', $ticket->id)->first();
            if ($previa && Gate::forUser($actor)->allows('derivarCorrectivo', $ticket->fresh())) {
                $operacion = $previa->operacion;
                $operacion->wasRecentlyCreated = false;

                return $operacion;
            }
            throw $error;
        } catch (\Throwable $error) {
            if (str_contains(strtolower($error->getMessage()), 'database is locked')) {
                throw ValidationException::withMessages(['version' => 'Otra persona está derivando el ticket. Actualiza la página.']);
            }
            throw $error;
        }
    }
}
