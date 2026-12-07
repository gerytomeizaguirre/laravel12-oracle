<?php

namespace App\Policies;

use App\Enums\EstadoFacturaCompra;
use App\Enums\Rol;
use App\Models\FacturaCompra;
use App\Models\SolicitudCompra;
use App\Models\User;

/**
 * Adquisiciones, etapa 2: facturas y pagos. Consulta quien ve costos de la orden. Registra la factura el Supervisor de
 * la infraestructura (OrdenCompraPolicy::facturar); la paga el Supervisor de la infraestructura. Se anula solo sin pagos.
 */
class FacturaCompraPolicy
{
    public function view(User $actor, FacturaCompra $factura): bool
    {
        $orden = $factura->orden;

        return $orden !== null && SolicitudCompraPolicy::veCostos($actor, (int) $orden->infraestructura_id);
    }

    public function pagar(User $actor, FacturaCompra $factura): bool
    {
        $orden = $factura->orden;

        // Ajuste del asesor: el pago lo confirma el Supervisor de la infraestructura de la compra.
        return $factura->estado === EstadoFacturaCompra::Registrada && $orden !== null
            && SolicitudCompra::supervisa($actor, (int) $orden->infraestructura_id);
    }

    public function anular(User $actor, FacturaCompra $factura): bool
    {
        $orden = $factura->orden;

        return $factura->estado === EstadoFacturaCompra::Registrada && ! $factura->pagos()->exists()
            && $orden !== null && SolicitudCompra::supervisa($actor, (int) $orden->infraestructura_id);
    }
}
