<?php

namespace App\Actions\Tickets;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Actions\Seguridad\RegistrarEnvioUnico;
use App\Enums\EstadoTicket;
use App\Models\Activo;
use App\Models\Proceso;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegistrarTicket
{
    public function __construct(private RegistrarAuditoria $auditoria, private RegistrarEnvioUnico $envios) {}

    public function ejecutar(User $actor, array $datos): Ticket
    {
        return $this->envios->ejecutar(Ticket::class, $actor, $datos['token_envio'],
            fn () => DB::transaction(fn () => $this->registrar($actor, $datos)));
    }

    private function registrar(User $actor, array $datos): Ticket
    {
        Gate::forUser($actor)->authorize('create', Ticket::class);
        $proceso = Proceso::query()->seleccionablesPara($actor)->lockForUpdate()->find($datos['proceso_id']);
        if (! $proceso) {
            throw ValidationException::withMessages(['proceso_id' => 'Selecciona un proceso activo de tu alcance.']);
        }
        $subarea = null;
        if ($datos['subarea_id'] !== null) {
            $subarea = Subarea::query()->seleccionablesPara($actor, $proceso)->lockForUpdate()->find($datos['subarea_id']);
            if (! $subarea) {
                throw ValidationException::withMessages(['subarea_id' => 'La subárea no pertenece al proceso o está inactiva.']);
            }
        }
        $activo = null;
        if ($datos['activo_id'] !== null) {
            $activo = Activo::query()->seleccionablesPara($actor, $proceso)->lockForUpdate()->find($datos['activo_id']);
            if (! $activo || ($subarea && $activo->subarea_id !== null && (int) $activo->subarea_id !== (int) $subarea->id)) {
                throw ValidationException::withMessages(['activo_id' => 'El activo no está habilitado o no corresponde al proceso y la subárea.']);
            }
            if ($subarea === null && $activo->subarea_id !== null) {
                $subarea = Subarea::query()->seleccionablesPara($actor, $proceso)->find($activo->subarea_id);
                if (! $subarea) {
                    throw ValidationException::withMessages(['activo_id' => 'La subárea del activo no está disponible.']);
                }
            }
        }
        // B-19 (D-07 §4.2): el solicitante vincula el reporte nuevo a un ticket suyo ya cerrado; el anterior no cambia.
        $anterior = null;
        if (($datos['ticket_anterior_id'] ?? null) !== null) {
            $anterior = Ticket::query()->lockForUpdate()->find($datos['ticket_anterior_id']);
            if (! $anterior || Gate::forUser($actor)->denies('registrarVinculado', $anterior)) {
                throw ValidationException::withMessages(['ticket_anterior_id' => 'Solo puedes vincular el reporte a un ticket cerrado que tú registraste.']);
            }
        }

        $ticket = (new Ticket)->forceFill([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()),
            'token_envio' => $datos['token_envio'],
            'tipo' => $datos['tipo'], 'titulo' => $datos['titulo'], 'descripcion' => $datos['descripcion'],
            'proceso_id' => $proceso->id, 'subarea_id' => $subarea?->id, 'activo_id' => $activo?->id,
            'creado_por_id' => $actor->id, 'prioridad' => null, 'estado' => EstadoTicket::PendienteClasificacion,
            'responsable_id' => null, 'version' => 1, 'ticket_anterior_id' => $anterior?->id,
        ]);
        $ticket->save();
        $this->auditoria->registrarTicket('ticket.creado', $ticket, $actor,
            ['codigo', 'tipo', 'titulo', 'descripcion', 'proceso_id', 'subarea_id', 'activo_id', 'estado', ...($anterior ? ['ticket_anterior_id'] : [])],
            ['codigo' => $ticket->codigo, 'tipo' => $ticket->tipo->value, 'proceso_id' => $proceso->id,
                'subarea_id' => $subarea?->id, 'activo_id' => $activo?->id, 'estado' => $ticket->estado->value,
                ...($anterior ? ['ticket_anterior_id' => $anterior->id] : [])]);

        return $ticket;
    }
}
