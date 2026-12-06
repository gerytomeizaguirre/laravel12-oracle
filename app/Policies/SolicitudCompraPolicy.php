<?php

namespace App\Policies;

use App\Enums\EstadoSolicitudCompra;
use App\Enums\Rol;
use App\Models\Proceso;
use App\Models\SolicitudCompra;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Adquisiciones (etapa 1). Separación de funciones: solicita un Operador o Supervisor del proceso; aprueba un Supervisor
 * del área distinto del solicitante; la orden de compra la emite un Supervisor distinto de quien aprobó; recibe uno
 * distinto de quien emitió (OrdenCompraPolicy). El Administrador consulta sin importes (B-23) y no actúa (B-30).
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
            Rol::Auditor => $actor->tieneProcesoAsignado((int) $solicitud->proceso_id),
            Rol::Supervisor => $actor->supervisaArea((int) $solicitud->area_id) && $actor->tieneProcesoAsignado((int) $solicitud->proceso_id),
            Rol::Operador => (int) $solicitud->solicitante_id === $actor->id,
            default => false,
        };
    }

    public function create(User $actor): bool
    {
        return in_array($actor->puedeAcceder() ? $actor->rolDefinido() : null, [Rol::Operador, Rol::Supervisor], true)
            && self::procesosSolicitables($actor)->exists();
    }

    /** Procesos activos (con área activa) donde el actor puede solicitar: asignados; para el Supervisor, de sus áreas. */
    public static function procesosSolicitables(User $actor): Builder
    {
        return Proceso::query()->where('activo', true)->whereIn('id', $actor->consultaProcesosAsignados())
            ->whereHas('area', fn ($q) => $q->where('activo', true))
            ->when($actor->rolDefinido() === Rol::Supervisor, fn ($q) => $q->whereIn('area_id', $actor->idsAreasSupervisadas() ?: [0]));
    }

    /** Corregir y reenviar, o cancelar: solo quien la solicitó, mientras no esté decidida. */
    public function modificar(User $actor, SolicitudCompra $solicitud): bool
    {
        return $actor->puedeAcceder() && (int) $solicitud->solicitante_id === $actor->id && $solicitud->estado->editable();
    }

    public function decidir(User $actor, SolicitudCompra $solicitud): bool
    {
        return $solicitud->estado === EstadoSolicitudCompra::Enviada && (int) $solicitud->solicitante_id !== $actor->id
            && SolicitudCompra::supervisa($actor, (int) $solicitud->area_id, (int) $solicitud->proceso_id);
    }

    public function emitirOrden(User $actor, SolicitudCompra $solicitud): bool
    {
        return $solicitud->estado === EstadoSolicitudCompra::Aprobada && (int) $solicitud->decidida_por_id !== $actor->id
            && SolicitudCompra::supervisa($actor, (int) $solicitud->area_id, (int) $solicitud->proceso_id);
    }

    /** Etapa 2: registrar cotizaciones mientras la solicitud está aprobada (sin orden vigente). */
    public function cotizar(User $actor, SolicitudCompra $solicitud): bool
    {
        return $solicitud->estado === EstadoSolicitudCompra::Aprobada
            && SolicitudCompra::supervisa($actor, (int) $solicitud->area_id, (int) $solicitud->proceso_id);
    }

    /** Importes: Supervisor del área y Auditor del proceso. Nunca el Administrador (B-23) ni el Operador. */
    public static function veCostos(User $actor, int $areaId, int $procesoId): bool
    {
        return $actor->puedeAcceder() && match ($actor->rolDefinido()) {
            Rol::Supervisor => $actor->supervisor_financiero || SolicitudCompra::supervisa($actor, $areaId, $procesoId),
            Rol::Auditor => $actor->tieneProcesoAsignado($procesoId),
            default => false,
        };
    }
}
