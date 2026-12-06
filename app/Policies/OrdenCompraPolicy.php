<?php

namespace App\Policies;

use App\Enums\EstadoOrdenCompra;
use App\Enums\Rol;
use App\Models\OrdenCompra;
use App\Models\SolicitudCompra;
use App\Models\User;
use App\Support\Organizacion\AlcanceInfraestructura;

/** Adquisiciones: consulta, recepción, cierre y anulación de órdenes de compra, por el Supervisor de la infraestructura. */
class OrdenCompraPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function view(User $actor, OrdenCompra $orden): bool
    {
        return match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => true,
            // El Supervisor financiero (visibles = todas) confirma los pagos de todas las compras.
            Rol::Supervisor => app(AlcanceInfraestructura::class)->puedeVer($actor, (int) $orden->infraestructura_id),
            Rol::Operador => (int) $orden->solicitud?->solicitante_id === $actor->id,
            default => false,
        };
    }

    public function recibir(User $actor, OrdenCompra $orden): bool
    {
        return $orden->estado->abierta() && SolicitudCompra::supervisa($actor, (int) $orden->infraestructura_id);
    }

    public function anular(User $actor, OrdenCompra $orden): bool
    {
        return $orden->estado === EstadoOrdenCompra::Emitida && ! $orden->recepciones()->exists()
            && SolicitudCompra::supervisa($actor, (int) $orden->infraestructura_id);
    }

    /** Cerrar una compra incompleta requiere la autorización del Supervisor. */
    public function cerrar(User $actor, OrdenCompra $orden): bool
    {
        return $orden->estado === EstadoOrdenCompra::RecibidaParcial
            && SolicitudCompra::supervisa($actor, (int) $orden->infraestructura_id);
    }

    /** Factura del proveedor, cuando ya hay algo recibido (no se factura lo no recibido). */
    public function facturar(User $actor, OrdenCompra $orden): bool
    {
        return in_array($orden->estado, [EstadoOrdenCompra::RecibidaParcial, EstadoOrdenCompra::Recibida, EstadoOrdenCompra::Cerrada], true)
            && SolicitudCompra::supervisa($actor, (int) $orden->infraestructura_id);
    }

    public function verCostos(User $actor, OrdenCompra $orden): bool
    {
        return SolicitudCompraPolicy::veCostos($actor, (int) $orden->infraestructura_id);
    }
}
