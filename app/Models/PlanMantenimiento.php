<?php

namespace App\Models;

use App\Casts\UnidadUsoCast;
use App\Enums\CombinacionPeriodicidad;
use App\Enums\Periodicidad;
use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Enums\UnidadTiempo;
use App\Models\Concerns\DescribePeriodicidad;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M6.1 (RF-048): plan de mantenimiento preventivo. Vincula un alcance (proceso, subárea opcional, activo opcional),
 * una plantilla del catálogo con su versión fijada, un responsable y una periodicidad estructurada propia.
 * M6.2: configuración explícita de generación (supervisor, ejecutor, prioridad, plazo) y ocurrencias; las órdenes
 * las crea el programador (ProgramarMantenimiento). Sin asignación masiva; nunca se elimina desde la aplicación.
 */
class PlanMantenimiento extends Model
{
    use DescribePeriodicidad;

    protected $table = 'planes_mantenimiento';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'periodicidad' => Periodicidad::class,
            'tiempo_unidad' => UnidadTiempo::class,
            'tiempo_intervalo' => 'integer',
            'uso_unidad' => UnidadUsoCast::class,
            'uso_intervalo' => 'integer',
            'combinacion' => CombinacionPeriodicidad::class,
            'fecha_inicio' => 'date',
            'proxima_fecha' => 'date',
            'prioridad' => Prioridad::class,
            'plazo_dias' => 'integer',
        ];
    }

    /** @return BelongsTo<Medidor, $this> Fase 4: medidor de uso del activo. */
    public function medidor(): BelongsTo
    {
        return $this->belongsTo(Medidor::class);
    }

    /** @return HasMany<CicloMantenimiento, $this> */
    public function ciclos(): HasMany
    {
        return $this->hasMany(CicloMantenimiento::class, 'plan_mantenimiento_id');
    }

    /** Ciclo no cerrado (abierto o pendiente de referencia); a lo sumo uno por plan. */
    public function cicloVigente(): ?CicloMantenimiento
    {
        return CicloMantenimiento::query()->where('abierto_plan_id', $this->id)->first();
    }

    /** @return BelongsTo<User, $this> M6.2: supervisor a cargo de las órdenes generadas. */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    /** @return BelongsTo<User, $this> M6.2: operador responsable de la actividad de cada orden generada. */
    public function ejecutor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ejecutor_id');
    }

    /** @return HasMany<OcurrenciaMantenimiento, $this> */
    public function ocurrencias(): HasMany
    {
        return $this->hasMany(OcurrenciaMantenimiento::class, 'plan_mantenimiento_id');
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
    public function activoIndividual(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** @return BelongsTo<CatalogoActividad, $this> */
    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(CatalogoActividad::class, 'catalogo_actividad_id');
    }

    /** @return BelongsTo<VersionCatalogoActividad, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionCatalogoActividad::class, 'version_catalogo_actividad_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /**
     * Mismo alcance que los procesos (F1.1): el Administrador consulta todos; los demás roles, los planes de
     * procesos con asignación explícita vigente. Un ID ajeno nunca da acceso.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        if (! $actor->tienePermiso('mantenimiento.consultar')) {
            $consulta->whereRaw('1 = 0');

            return;
        }
        if ($actor->rolDefinido() !== Rol::Administrador) {
            $consulta->whereHas('proceso', fn (Builder $q) => $q->visiblePara($actor));
        }
    }
}
