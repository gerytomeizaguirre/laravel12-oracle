<?php

namespace App\Models;

use App\Enums\ResultadoInspeccion;
use App\Enums\Rol;
use App\Models\Concerns\RegistroInmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Fase 5 (mejora 2): inspección registrada y confirmada en un solo paso. Conserva la versión de plantilla usada, su
 * contexto y la confirmación autenticada (actor, instante y huella SHA-256). Inmutable.
 */
class Inspeccion extends Model
{
    use RegistroInmutable;

    protected $table = 'inspecciones';

    protected $guarded = ['*'];

    protected $hidden = ['token_envio'];

    protected function casts(): array
    {
        return ['resultado' => ResultadoInspeccion::class, 'firmada_at' => 'datetime'];
    }

    /**
     * Mismo alcance que los procesos (asignación explícita activa; Administrador global). El Operador solo consulta
     * las inspecciones que registró, dentro de procesos a los que conserva acceso.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if (! $actor->tienePermiso('inspecciones.consultar')) {
            $consulta->whereRaw('1 = 0');

            return;
        }
        if ($actor->rolDefinido() !== Rol::Administrador) {
            $consulta->whereIn('inspecciones.proceso_id', Proceso::query()->visiblePara($actor)->select('procesos.id'));
        }
        if ($actor->rolDefinido() === Rol::Operador) {
            $consulta->where('inspecciones.creado_por_id', $actor->id);
        }
    }

    /** @return BelongsTo<PlantillaInspeccion, $this> */
    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(PlantillaInspeccion::class, 'plantilla_inspeccion_id');
    }

    /** @return BelongsTo<VersionPlantillaInspeccion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionPlantillaInspeccion::class, 'version_plantilla_inspeccion_id');
    }

    /** @return BelongsTo<Proceso, $this> */
    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class);
    }

    /** @return BelongsTo<Subarea, $this> */
    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class);
    }

    /** @return BelongsTo<Activo, $this> */
    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class);
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    /** @return BelongsTo<Actividad, $this> */
    public function actividad(): BelongsTo
    {
        return $this->belongsTo(Actividad::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return HasMany<RespuestaInspeccion, $this> */
    public function respuestas(): HasMany
    {
        return $this->hasMany(RespuestaInspeccion::class);
    }

    /** @return HasMany<FotoInspeccion, $this> */
    public function fotos(): HasMany
    {
        return $this->hasMany(FotoInspeccion::class);
    }

    /** @return HasMany<HallazgoInspeccion, $this> */
    public function hallazgos(): HasMany
    {
        return $this->hasMany(HallazgoInspeccion::class);
    }
}
