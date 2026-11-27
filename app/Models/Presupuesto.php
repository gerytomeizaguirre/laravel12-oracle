<?php

namespace App\Models;

use App\Enums\EstadoVersionPresupuesto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * M10.1 (RF-079): presupuesto único de una orden de trabajo. Mantenimientos (M6) y proyectos (M8) usan el de su
 * orden. Estado, versión vigente y monto autorizado se derivan de sus versiones (sin columnas duplicadas).
 */
class Presupuesto extends Model
{
    protected $table = 'presupuestos';

    protected $fillable = [];

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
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

    /** @return HasMany<VersionPresupuesto, $this> */
    public function versiones(): HasMany
    {
        return $this->hasMany(VersionPresupuesto::class, 'presupuesto_id');
    }

    /** M10.2: compromisos económicos (solo los activos consumen disponibilidad). @return HasMany<CompromisoPresupuestario, $this> */
    public function compromisos(): HasMany
    {
        return $this->hasMany(CompromisoPresupuestario::class, 'presupuesto_id');
    }

    /** Versión vigente: la de mayor número (puede estar en borrador o pendiente). @return HasOne<VersionPresupuesto, $this> */
    public function versionVigente(): HasOne
    {
        return $this->hasOne(VersionPresupuesto::class, 'presupuesto_id')->ofMany('numero', 'max');
    }

    /** Versión autorizada: la aprobada de mayor número; una propuesta posterior no la sustituye hasta aprobarse. @return HasOne<VersionPresupuesto, $this> */
    public function versionAutorizada(): HasOne
    {
        return $this->hasOne(VersionPresupuesto::class, 'presupuesto_id')->ofMany(['numero' => 'max'],
            fn ($q) => $q->where('estado', EstadoVersionPresupuesto::Aprobada->value));
    }
}
