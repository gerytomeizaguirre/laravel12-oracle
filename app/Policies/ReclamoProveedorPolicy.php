<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\Material;
use App\Models\OrdenCompra;
use App\Models\ReclamoProveedor;
use App\Models\SolicitudCompra;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Reclamos al proveedor: los gestiona el Supervisor de la compra (o del material); el reembolso lo confirma el financiero. */
class ReclamoProveedorPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() !== null;
    }

    public function view(User $actor, ReclamoProveedor $reclamo): bool
    {
        return $this->gestionar($actor, $reclamo) || ($actor->puedeAcceder() && (in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor], true)
            || (bool) $actor->supervisor_financiero));
    }

    public function gestionar(User $actor, ReclamoProveedor $reclamo): bool
    {
        if (! $actor->puedeAcceder() || $actor->rolDefinido() !== Rol::Supervisor) {
            return false;
        }
        $orden = $reclamo->orden_compra_id ? OrdenCompra::query()->find($reclamo->orden_compra_id) : null;
        if ($orden !== null) {
            return SolicitudCompra::supervisa($actor, (int) $orden->area_id, (int) $orden->proceso_id);
        }
        $material = $reclamo->material_id ? Material::query()->find($reclamo->material_id) : null;

        return $material !== null && Gate::forUser($actor)->allows('gestiona', $material);
    }

    public function confirmarReembolso(User $actor, ReclamoProveedor $reclamo): bool
    {
        return $actor->puedeAcceder() && $actor->rolDefinido() === Rol::Supervisor && (bool) $actor->supervisor_financiero;
    }
}
