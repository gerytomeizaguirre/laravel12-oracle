<?php

namespace App\Policies;

use App\Enums\EstadoOrdenCompra;
use App\Enums\Rol;
use App\Models\OrdenCompra;
use App\Models\SolicitudCompra;
use App\Models\User;

/** Adquisiciones (etapa 1): consulta, recepción, cierre y anulación de órdenes de compra. */
class OrdenCompraPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function view(User $actor, OrdenCompra $orden): bool
    {
        if ($actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && $actor->supervisor_financiero) {
            return true; // Versión reducida: el Supervisor financiero confirma los pagos de todas las compras.
        }

        return match ($actor->puedeAcceder() ? $actor->rolDefinido() : null) {
            Rol::Administrador => true,
            Rol::Auditor => $actor->tieneProcesoAsignado((int) $orden->proceso_id),
            Rol::Supervisor => $actor->supervisaArea((int) $orden->area_id) && $actor->tieneProcesoAsignado((int) $orden->proceso_id),
            Rol::Operador => (int) $orden->solicitud?->solicitante_id === $actor->id,
            default => false,
        };
    }

    /** Recibe un Supervisor del área distinto de quien emitió la orden. */
    public function recibir(User $actor, OrdenCompra $orden): bool
    {
        return $orden->estado->abierta() && (int) $orden->emitida_por_id !== $actor->id
            && SolicitudCompra::supervisa($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }

    public function anular(User $actor, OrdenCompra $orden): bool
    {
        return $orden->estado === EstadoOrdenCompra::Emitida && ! $orden->recepciones()->exists()
            && SolicitudCompra::supervisa($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }

    public function cerrar(User $actor, OrdenCompra $orden): bool
    {
        return $orden->estado === EstadoOrdenCompra::RecibidaParcial
            && SolicitudCompra::supervisa($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }

    /** Etapa 2: factura del proveedor, cuando ya hay algo recibido (no se factura lo no recibido). */
    public function facturar(User $actor, OrdenCompra $orden): bool
    {
        return in_array($orden->estado, [EstadoOrdenCompra::RecibidaParcial, EstadoOrdenCompra::Recibida, EstadoOrdenCompra::Cerrada], true)
            && SolicitudCompra::supervisa($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }

    public function verCostos(User $actor, OrdenCompra $orden): bool
    {
        return SolicitudCompraPolicy::veCostos($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }
}
