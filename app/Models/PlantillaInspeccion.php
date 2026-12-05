<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Fase 5 (mejora 2): identidad de una plantilla de inspección. El código es permanente; el contenido vive en versiones
 * inmutables y solo cambian el estado y el número de la versión actual.
 */
class PlantillaInspeccion extends Model
{
    protected $table = 'plantillas_inspeccion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['activa' => 'boolean', 'version_actual' => 'integer', 'permiso_trabajo' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $plantilla) {
            if ($plantilla->isDirty(['codigo', 'creado_por_id', 'created_at'])) {
                throw new LogicException('El código y el autor de una plantilla de inspección son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Las plantillas de inspección se desactivan; no se borran.'));
    }

    /** @return HasMany<VersionPlantillaInspeccion, $this> */
    public function versiones(): HasMany
    {
        return $this->hasMany(VersionPlantillaInspeccion::class)->orderByDesc('numero');
    }

    public function versionVigente(): VersionPlantillaInspeccion
    {
        return $this->versiones()->getQuery()->reorder()->where('numero', $this->version_actual)->firstOrFail();
    }

    /** @return BelongsTo<TipoActivo, $this> */
    public function tipoActivo(): BelongsTo
    {
        return $this->belongsTo(TipoActivo::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** Plantillas que se ofrecen para registrar: activas y, si exigen tipo, compatibles con el activo elegido. */
    public function scopeDisponiblesPara(Builder $consulta, ?Activo $activo): void
    {
        $consulta->where('activa', true)->where(fn (Builder $q) => $q->whereNull('tipo_activo_id')
            ->when($activo, fn (Builder $q) => $q->orWhere('tipo_activo_id', $activo->tipo_activo_id)));
    }
}
