<?php

namespace App\Policies;

use App\Enums\EstadoFacturaCompra;
use App\Enums\Rol;
use App\Models\FacturaCompra;
use App\Models\SolicitudCompra;
use App\Models\User;

/**
 * Adquisiciones, etapa 2: facturas y pagos. Consulta quien ve costos de la orden. Registra la factura un Supervisor del
 * área (OrdenCompraPolicy::facturar); la paga un Supervisor del área distinto de quien la registró. Se anula solo sin pagos.
 */
class FacturaCompraPolicy
{
    public function view(User $actor, FacturaCompra $factura): bool
    {
        $orden = $factura->orden;

        return $orden !== null && SolicitudCompraPolicy::veCostos($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }

    public function pagar(User $actor, FacturaCompra $factura): bool
    {
        $orden = $factura->orden;

        // Versión reducida: el pago lo confirma por separado el Supervisor financiero (no quien registró la factura).
        return $factura->estado === EstadoFacturaCompra::Registrada && (int) $factura->registrada_por_id !== $actor->id
            && $orden !== null && $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && (bool) $actor->supervisor_financiero;
    }

    public function anular(User $actor, FacturaCompra $factura): bool
    {
        $orden = $factura->orden;

        return $factura->estado === EstadoFacturaCompra::Registrada && ! $factura->pagos()->exists()
            && $orden !== null && SolicitudCompra::supervisa($actor, (int) $orden->area_id, (int) $orden->proceso_id);
    }
}
