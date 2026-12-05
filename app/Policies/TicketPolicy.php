<?php

namespace App\Policies;

use App\Models\EncuestaTicket;
use App\Enums\EstadoTicket;
use App\Enums\Rol;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\Ticket;
use App\Models\User;
use App\Queries\Tickets\ContinuidadTicket;

class TicketPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->tienePermiso('tickets.consultar');
    }

    public function view(User $actor, Ticket $ticket): bool
    {
        if (! $this->viewAny($actor)) {
            return false;
        }
        if ($actor->rolDefinido() === Rol::Administrador) {
            return true;
        }
        if (! $ticket->proceso->tieneAccesoExplicito($actor)) {
            return false;
        }

        return $actor->rolDefinido() !== Rol::Operador
            || (int) $ticket->creado_por_id === $actor->id
            || (int) $ticket->responsable_id === $actor->id;
    }

    public function create(User $actor): bool
    {
        return $actor->tienePermiso('tickets.registrar');
    }

    public function classify(User $actor, Ticket $ticket): bool
    {
        return $this->gestiona($actor, $ticket);
    }

    public function assign(User $actor, Ticket $ticket): bool
    {
        return $this->gestiona($actor, $ticket);
    }

    public function derivarCorrectivo(User $actor, Ticket $ticket): bool
    {
        return $this->gestiona($actor, $ticket)
            && $actor->can('create', Operacion::class);
    }

    public function vincularProyecto(User $actor, Ticket $ticket, Proyecto $proyecto): bool
    {
        return $this->gestiona($actor, $ticket)
            && $actor->can('view', $proyecto)
            && $actor->can('create', Proyecto::class)
            && $actor->can('view', $ticket);
    }

    /**
     * B-13: asociar un ticket con una orden general o preventiva lo hace quien gestiona el ticket (Supervisor del proceso)
     * y puede consultar la orden y crear órdenes; la acción comprueba tipo, alcance y estado con filas bloqueadas.
     */
    public function vincularOrden(User $actor, Ticket $ticket, Operacion $operacion): bool
    {
        // D-07 §4.4.1 y A-03: el Administrador no gestiona incidencias por su rol; lo hace el Supervisor del proceso.
        return $actor->rolDefinido() === Rol::Supervisor
            && $this->gestiona($actor, $ticket)
            && $actor->can('view', $ticket)
            && $actor->can('view', $operacion)
            && $actor->can('create', Operacion::class);
    }

    public function iniciarAtencion(User $actor, Ticket $ticket): bool
    {
        return $ticket->estado === EstadoTicket::Asignado
            && $this->operadorResponsable($actor, $ticket);
    }

    public function agregarSeguimiento(User $actor, Ticket $ticket): bool
    {
        if ($ticket->estado !== EstadoTicket::EnAtencion || ! $this->continuidad()->operable($ticket)) {
            return false;
        }
        if ($this->operadorResponsable($actor, $ticket)) {
            return true;
        }
        if (! $ticket->proceso->activo) {
            // B-18: en continuidad solo el Supervisor del área con acceso vigente al proceso; el rol de
            // Administrador no concede este acto sobre un proceso inactivo.
            return $actor->tienePermiso('tickets.supervisar') && $actor->tienePermiso('tickets.gestionar')
                && $actor->rolDefinido() === Rol::Supervisor && $actor->supervisaArea((int) $ticket->proceso->area_id)
                && $ticket->proceso->tieneAccesoExplicito($actor);
        }

        return $actor->tienePermiso('tickets.supervisar') && $this->gestiona($actor, $ticket);
    }

    public function proponerResolucion(User $actor, Ticket $ticket): bool
    {
        return $this->operadorResponsable($actor, $ticket);
    }

    /**
     * Encuesta de satisfacción: la responde una vez quien registró el ticket, cerrado, dentro de los
     * EncuestaTicket::DIAS_PARA_RESPONDER días siguientes al cierre.
     */
    public function calificar(User $actor, Ticket $ticket): bool
    {
        return $actor->puedeAcceder() && (int) $ticket->creado_por_id === $actor->id && $ticket->estado === EstadoTicket::Cerrado
            && $ticket->cerrado_at !== null && $ticket->cerrado_at->gte(now()->subDays(EncuestaTicket::DIAS_PARA_RESPONDER))
            && ! $ticket->encuesta()->exists();
    }

    public function verificarResolucion(User $actor, Ticket $ticket): bool
    {
        return $actor->rolDefinido() === Rol::Supervisor
            && $actor->tienePermiso('operaciones.autorizar')
            && $this->continuidad()->operable($ticket)
            && $actor->supervisaArea((int) $ticket->proceso->area_id)
            && $actor->esAprobadorDeArea((int) $ticket->proceso->area_id)
            && $ticket->proceso->tieneAccesoExplicito($actor);
    }

    public function reabrirResolucion(User $actor, Ticket $ticket): bool
    {
        return $this->verificarResolucion($actor, $ticket);
    }

    /**
     * B-19 (D-07 §4.2): pide la reapertura de un ticket cerrado solo quien lo reportó, con la facultad de reportar y
     * acceso vigente al ticket. No es triage ni una facultad del rol: el Administrador solo la tiene sobre sus propios
     * reportes, como cualquier solicitante. Plazo, orden finalizada y proceso inactivo los comprueba ReaperturaSolicitante.
     */
    public function solicitarReapertura(User $actor, Ticket $ticket): bool
    {
        return $ticket->estado === EstadoTicket::Cerrado
            && (int) $ticket->creado_por_id === (int) $actor->id
            && $actor->tienePermiso('tickets.registrar')
            && $this->continuidad()->operable($ticket)
            && $this->view($actor, $ticket);
    }

    /** B-19: el solicitante de un ticket cerrado registra otro reporte vinculado a él (plazo vencido u orden finalizada). */
    public function registrarVinculado(User $actor, Ticket $anterior): bool
    {
        return $anterior->estado === EstadoTicket::Cerrado
            && (int) $anterior->creado_por_id === (int) $actor->id
            && $this->create($actor)
            && $this->view($actor, $anterior);
    }

    /**
     * B-20 (D-07 §4.4.2): desde «pendiente de clasificación», el Supervisor del proceso propone cerrar sin intervención.
     * Es un acto de triage: exige proceso activo como clasificar (B-18) y nunca lo tiene el Administrador (B-22).
     */
    public function proponerCierreSinIntervencion(User $actor, Ticket $ticket): bool
    {
        return $ticket->estado === EstadoTicket::PendienteClasificacion && $this->gestiona($actor, $ticket);
    }

    /**
     * B-28 (D-07 §4.4.8): el Supervisor del proceso (incluido el verificador original mientras lo sea) solicita la
     * rectificación de una verificación. Las condiciones del ticket las comprueba SolicitarRectificacionTicket.
     */
    public function solicitarRectificacion(User $actor, Ticket $ticket): bool
    {
        return $actor->rolDefinido() === Rol::Supervisor
            && $actor->tienePermiso('tickets.supervisar')
            && $this->continuidad()->operable($ticket)
            && $actor->supervisaArea((int) $ticket->proceso->area_id)
            && $ticket->proceso->tieneAccesoExplicito($actor);
    }

    public function decidirRectificacion(User $actor, Ticket $ticket): bool
    {
        return $this->verificarResolucion($actor, $ticket);
    }

    private function operadorResponsable(User $actor, Ticket $ticket): bool
    {
        return $actor->tienePermiso('tickets.atender')
            && $actor->rolDefinido() === Rol::Operador
            && $this->continuidad()->operable($ticket)
            && (int) $ticket->responsable_id === $actor->id
            && (int) $actor->area_id === (int) $ticket->proceso->area_id
            && $ticket->proceso->tieneAccesoExplicito($actor);
    }

    private function continuidad(): ContinuidadTicket
    {
        return app(ContinuidadTicket::class);
    }

    /**
     * Gestionar (clasificar, asignar, derivar, vincular) es trabajo nuevo: exige proceso activo también en B-18.
     * B-22 (D-07 §4.4.1, A-03): solo el Supervisor del proceso (supervisa su área y tiene asignación vigente); el
     * Administrador conserva la lectura, pero no gestiona incidencias por su rol. Las acciones lo reevalúan con el ticket
     * bloqueado, por lo que una revocación surte efecto en la siguiente petición.
     */
    private function gestiona(User $actor, Ticket $ticket): bool
    {
        if (! $actor->tienePermiso('tickets.gestionar') || $actor->rolDefinido() !== Rol::Supervisor) {
            return false;
        }

        if (! $ticket->proceso->activo) {
            return false;
        }

        return $actor->supervisaArea((int) $ticket->proceso->area_id)
            && $ticket->proceso->tieneAccesoExplicito($actor);
    }
}
