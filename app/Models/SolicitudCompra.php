<?php

namespace App\Models;

use App\Enums\EstadoSolicitudCompra;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Adquisiciones (etapa 1): necesidad de compra de un proceso, con sus líneas (material del inventario o descripción
 * libre). La aprueba un Supervisor del área distinto del solicitante; la atiende una orden de compra.
 */
class SolicitudCompra extends Model
{
    protected $table = 'solicitudes_compra';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoSolicitudCompra::class, 'decidida_at' => 'datetime', 'version' => 'integer'];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitante_id');
    }

    public function decididaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidida_por_id');
    }

    /** @return HasMany<LineaSolicitudCompra, $this> */
    public function lineas(): HasMany
    {
        return $this->hasMany(LineaSolicitudCompra::class)->orderBy('orden');
    }

    /** @return HasMany<OrdenCompra, $this> */
    public function ordenes(): HasMany
    {
        return $this->hasMany(OrdenCompra::class)->orderBy('id');
    }

    /**
     * Administrador: todas (consulta). Supervisor: sus áreas con el proceso asignado. Auditor: sus procesos asignados.
     * Operador: las que él solicitó.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        self::alcance($consulta, $usuario, $this, fn (Builder $q) => $q->where($this->qualifyColumn('solicitante_id'), $usuario->id));
    }

    /** Alcance compartido con OrdenCompra (columnas area_id y proceso_id). */
    /** @return HasMany<CotizacionCompra, $this> */
    public function cotizaciones(): HasMany
    {
        return $this->hasMany(CotizacionCompra::class)->orderBy('id');
    }

    public static function alcance(Builder $consulta, User $usuario, Model $modelo, callable $operador): void
    {
        $procesos = $usuario->consultaProcesosAsignados();
        match ($usuario->puedeAcceder() ? $usuario->rolDefinido() : null) {
            Rol::Administrador => null,
            Rol::Auditor => $consulta->whereIn($modelo->qualifyColumn('proceso_id'), $procesos),
            Rol::Supervisor => $consulta->whereIn($modelo->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0])
                ->whereIn($modelo->qualifyColumn('proceso_id'), $procesos),
            Rol::Operador => $operador($consulta),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** Supervisor del área con el proceso asignado (decide, compra y recibe). */
    public static function supervisa(User $usuario, int $areaId, int $procesoId): bool
    {
        return $usuario->puedeAcceder() && $usuario->rolDefinido() === Rol::Supervisor
            && $usuario->supervisaArea($areaId) && $usuario->tieneProcesoAsignado($procesoId);
    }
}
