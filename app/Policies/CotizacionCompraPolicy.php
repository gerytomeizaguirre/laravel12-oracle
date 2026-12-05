<?php

namespace App\Policies;

use App\Enums\EstadoCotizacion;
use App\Enums\EstadoSolicitudCompra;
use App\Models\CotizacionCompra;
use App\Models\SolicitudCompra;
use App\Models\User;

/**
 * Adquisiciones, etapa 2: las cotizaciones llevan precios, así que solo las consulta quien ve costos de la compra
 * (Supervisor del área y Auditor del proceso; nunca Administrador ni Operador). Las registra o descarta un Supervisor
 * del área mientras la solicitud está aprobada y sin orden.
 */
class CotizacionCompraPolicy
{
    public function view(User $actor, CotizacionCompra $cotizacion): bool
    {
        $solicitud = $cotizacion->solicitud;

        return $solicitud !== null && SolicitudCompraPolicy::veCostos($actor, (int) $solicitud->area_id, (int) $solicitud->proceso_id);
    }

    public function descartar(User $actor, CotizacionCompra $cotizacion): bool
    {
        $solicitud = $cotizacion->solicitud;

        return $cotizacion->estado === EstadoCotizacion::Vigente && $solicitud?->estado === EstadoSolicitudCompra::Aprobada
            && SolicitudCompra::supervisa($actor, (int) $solicitud->area_id, (int) $solicitud->proceso_id);
    }
}
