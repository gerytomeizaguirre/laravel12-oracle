<?php

namespace App\Policies;

use App\Enums\Rol;
use App\Models\ReportePublico;
use App\Models\User;

/** Reportes públicos por QR: los consulta el personal con acceso al activo; los atiende el Supervisor del activo. */
class ReportePublicoPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->puedeAcceder() && in_array($actor->rolDefinido(), [Rol::Administrador, Rol::Auditor, Rol::Supervisor], true);
    }

    public function view(User $actor, ReportePublico $reporte): bool
    {
        return $this->viewAny($actor) && ReportePublico::query()->visiblePara($actor)->whereKey($reporte->id)->exists();
    }

    /** Aceptar, rechazar, marcar duplicado, crear el correctivo y verificar: Supervisor que gestiona el activo. */
    public function atender(User $actor, ReportePublico $reporte): bool
    {
        return $reporte->activo !== null && app(MantenimientoPolicy::class)->gestionaActivo($actor, $reporte->activo);
    }
}
