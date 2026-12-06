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
 * Inventario de consumo (etapa 1): material que se gasta al trabajar (repuestos, filtros, aceite, cable). Lo custodia
 * un área (D-31: su Supervisor, con la misma regla que M9) y opcionalmente un proceso. La existencia solo cambia con un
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

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return BelongsTo<Proceso, $this> */
    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class, 'proceso_id');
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
     * Mismo criterio que MaterialPolicy::view. Administrador: todos (consulta). Auditor: procesos asignados.
     * Supervisor: sus áreas a cargo, y si el material tiene proceso, solo con asignación vigente. Operador: materiales
     * de sus procesos asignados o, sin proceso, de su propia área.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $procesos = $usuario->consultaProcesosAsignados();
        // Versión reducida: inventario por infraestructura (Supervisor: las suyas; Operador: donde trabaja; Auditor y
        // Supervisor financiero: todas). Transición: también la regla anterior por área y proceso.
        $infraestructuras = app(AlcanceInfraestructura::class)->visibles($usuario);
        $porInfraestructura = fn (Builder $q) => $q->whereIn($this->qualifyColumn('infraestructura_id'), $infraestructuras ?: [0]);
        match ($usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $infraestructuras === null ? null : $consulta->where(fn (Builder $w) => $porInfraestructura($w)
                ->orWhere(fn (Builder $t) => $t->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0])
                    ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('proceso_id'))->orWhereIn($this->qualifyColumn('proceso_id'), $procesos)))),
            Rol::Operador => $consulta->where(fn (Builder $w) => $porInfraestructura($w)
                ->orWhereIn($this->qualifyColumn('proceso_id'), $procesos)
                ->orWhere(fn (Builder $s) => $s->whereNull($this->qualifyColumn('proceso_id'))->where($this->qualifyColumn('area_id'), (int) $usuario->area_id))),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** Proceso al alcance (sin proceso decide el área). Restringe, nunca amplía. */
    public function procesoAlAlcance(User $usuario): bool
    {
        return $this->proceso_id === null || $usuario->tieneProcesoAsignado((int) $this->proceso_id);
    }

    /** Materiales que se pueden usar en el contexto de un área y un proceso (consumo desde actividad o mantenimiento). */
    public function scopeUtilizablesEn(Builder $consulta, int $areaId, ?int $procesoId, ?int $infraestructuraId = null): void
    {
        // Versión reducida: el material de la infraestructura del trabajo. Transición: también el del área (y proceso).
        $consulta->where($this->qualifyColumn('activo'), true)->where(fn (Builder $w) => $w
            ->when($infraestructuraId !== null, fn (Builder $i) => $i->where($this->qualifyColumn('infraestructura_id'), $infraestructuraId))
            ->orWhere(fn (Builder $a) => $a->where($this->qualifyColumn('area_id'), $areaId)
                ->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('proceso_id'))
                    ->when($procesoId !== null, fn (Builder $p) => $p->orWhere($this->qualifyColumn('proceso_id'), $procesoId)))));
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
