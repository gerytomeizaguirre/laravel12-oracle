<?php

namespace App\Models;

use App\Enums\Rol;
use App\Support\Inventario\Cantidades;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Inventario de consumo: material que se gasta al trabajar (repuestos, filtros, aceite, cable). Pertenece al inventario
 * de una infraestructura crítica y lo custodia su Supervisor en funciones. La existencia solo cambia con un
 * movimiento registrado en la misma transacción, con la fila bloqueada; nunca se escribe a mano.
 */
class Material extends Model
{
    protected $table = 'materiales';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'controla_lotes' => 'boolean',
            'version' => 'integer',
            'inactivado_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Almacen, $this> */
    public function almacen(): BelongsTo
    {
        return $this->belongsTo(Almacen::class, 'almacen_id');
    }

    /** Lotes con existencia, en orden FEFO (vence primero lo que vence antes; sin fecha al final). @return HasMany<LoteMaterial, $this> */
    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    public function lotes(): HasMany
    {
        return $this->hasMany(LoteMaterial::class, 'material_id')->orderByRaw('vence is null')->orderBy('vence')->orderBy('id');
    }

    /** @return BelongsTo<Moneda, $this> */
    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class, 'moneda_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return HasMany<MovimientoMaterial, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoMaterial::class, 'material_id');
    }

    /**
     * Mismo criterio que MaterialPolicy::view. Administrador, Auditor y Supervisor financiero: todos (consulta).
     * Supervisor: el inventario de sus infraestructuras. Operador: el de las infraestructuras donde trabaja.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $infraestructuras = app(AlcanceInfraestructura::class)->visibles($usuario);
        match ($usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor, Rol::Operador => $infraestructuras === null ? null
                : $consulta->whereIn($this->qualifyColumn('infraestructura_id'), $infraestructuras ?: [0]),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** Materiales activos del inventario de la infraestructura de un trabajo (consumo, solicitudes y defectos). */
    public function scopeUtilizablesEn(Builder $consulta, ?int $infraestructuraId): void
    {
        $consulta->where($this->qualifyColumn('activo'), true)->where($this->qualifyColumn('infraestructura_id'), $infraestructuraId ?? 0);
    }

    public function bajoReorden(): bool
    {
        return $this->punto_reorden !== null && ! Cantidades::mayorQue($this->existencia, $this->punto_reorden);
    }

    public function bajoMinimo(): bool
    {
        return $this->stock_minimo !== null && Cantidades::mayorQue($this->stock_minimo, $this->existencia);
    }

    /** «12.5 litros». */
    public function cantidadConUnidad(string|int|float|null $cantidad): string
    {
        return Dinero::formatearCantidad($cantidad).' '.$this->unidad;
    }
}
