<?php

namespace App\Models;

use App\Enums\EstadoSolicitudCompra;
use App\Enums\Rol;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Adquisiciones: necesidad de compra que un Operador pide desde su trabajo (ticket o mantenimiento) en una
 * infraestructura crítica, con sus líneas (material del inventario o descripción libre). La autoriza el Supervisor en
 * funciones de esa infraestructura; la atiende una orden de compra.
 */
class SolicitudCompra extends Model
{
    protected $table = 'solicitudes_compra';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoSolicitudCompra::class, 'decidida_at' => 'datetime', 'version' => 'integer'];
    }

    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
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
     * Administrador y Auditor: todas (consulta). Supervisor: las de sus infraestructuras (el financiero, todas).
     * Operador: las que él solicitó.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        self::alcance($consulta, $usuario, $this, fn (Builder $q) => $q->where($this->qualifyColumn('solicitante_id'), $usuario->id));
    }

    /** @return HasMany<CotizacionCompra, $this> */
    public function cotizaciones(): HasMany
    {
        return $this->hasMany(CotizacionCompra::class)->orderBy('id');
    }

    /** Alcance compartido con OrdenCompra (columna infraestructura_id). */
    public static function alcance(Builder $consulta, User $usuario, Model $modelo, callable $operador): void
    {
        $visibles = app(AlcanceInfraestructura::class)->visibles($usuario);
        match ($usuario->puedeAcceder() ? $usuario->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $visibles === null ? null : $consulta->whereIn($modelo->qualifyColumn('infraestructura_id'), $visibles ?: [0]),
            Rol::Operador => $operador($consulta),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** Supervisor en funciones de la infraestructura (autoriza, emite, recibe y cierra). */
    public static function supervisa(User $usuario, ?int $infraestructuraId): bool
    {
        return $infraestructuraId !== null && $usuario->puedeAcceder() && $usuario->rolDefinido() === Rol::Supervisor
            && app(AlcanceInfraestructura::class)->gestiona($usuario, $infraestructuraId);
    }
}
