<?php

namespace App\Policies;

use App\Enums\EstadoSolicitudCompra;
use App\Enums\Rol;
use App\Models\SolicitudCompra;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/**
 * Adquisiciones (versión reducida). El Operador solicita la compra desde su trabajo en una infraestructura donde
 * trabaja; el Supervisor en funciones de esa infraestructura la autoriza, la devuelve o la rechaza, cotiza, emite la
 * orden, recibe y cierra (OrdenCompraPolicy); un Supervisor de la infraestructura confirma el pago. El Administrador
 * consulta sin importes (B-23) y no actúa (B-30).
 */
class SolicitudCompraPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function view(User $actor, SolicitudCompra $solicitud): bool
    {
        return match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Supervisor => app(AlcanceInfraestructura::class)->puedeVer($actor, (int) $solicitud->infraestructura_id),
            Rol::Operador => (int) $solicitud->solicitante_id === $actor->id,
            default => false,
        };
    }

    /** Solo el Operador, desde un trabajo de una infraestructura donde trabaja. */
    public function create(User $actor): bool
    {
        // Ajuste del asesor: el Operador la pide desde su trabajo y el Supervisor compra directamente para sus infraestructuras.
        return $actor->puedeAcceder() && match ($actor->rolDefinido()) {
            Rol::Operador => app(AlcanceInfraestructura::class)->deTrabajo($actor) !== [],
            Rol::Supervisor => app(AlcanceInfraestructura::class)->gestionadas($actor) !== [],
            default => false,
        };
    }

    /** Corregir y reenviar, o cancelar: solo quien la solicitó, mientras no esté decidida. */
    public function modificar(User $actor, SolicitudCompra $solicitud): bool
    {
        return $actor->puedeAcceder() && (int) $solicitud->solicitante_id === $actor->id && $solicitud->estado->editable();
    }

    public function decidir(User $actor, SolicitudCompra $solicitud): bool
    {
        return $solicitud->estado === EstadoSolicitudCompra::Enviada && (int) $solicitud->solicitante_id !== $actor->id
            && SolicitudCompra::supervisa($actor, (int) $solicitud->infraestructura_id);
    }

    public function emitirOrden(User $actor, SolicitudCompra $solicitud): bool
    {
        return $solicitud->estado === EstadoSolicitudCompra::Aprobada
            && SolicitudCompra::supervisa($actor, (int) $solicitud->infraestructura_id);
    }

    /** Registrar cotizaciones mientras la solicitud está aprobada (sin orden vigente). */
    public function cotizar(User $actor, SolicitudCompra $solicitud): bool
    {
        return $solicitud->estado === EstadoSolicitudCompra::Aprobada
            && SolicitudCompra::supervisa($actor, (int) $solicitud->infraestructura_id);
    }

    /** Importes: el Administrador (pone el presupuesto) y el Supervisor de la infraestructura. Nunca el Operador. */
    public static function veCostos(User $actor, ?int $infraestructuraId): bool
    {
        return $actor->puedeAcceder() && match ($actor->rolDefinido()) {
            Rol::Administrador => true,
            Rol::Supervisor => SolicitudCompra::supervisa($actor, $infraestructuraId),
            default => false,
        };
    }
}
