<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoActividad;
use App\Enums\EstadoTarea;
use App\Enums\Prioridad;
use App\Enums\Rol;
use Carbon\CarbonImmutable;
use Database\Factories\ActividadFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Actividad extends Model
{
    /** @use HasFactory<ActividadFactory> */
    use HasFactory;

    protected $table = 'actividades';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados explícitos. */
    protected $fillable = [];

    /** M5.1: la plantilla y la versión del catálogo se fijan al crear la actividad; cambiarlas alteraría su historial. */
    protected static function booted(): void
    {
        static::updating(function (Actividad $actividad) {
            if ($actividad->isDirty(['catalogo_actividad_id', 'version_catalogo_actividad_id'])) {
                throw new \LogicException('La plantilla y la versión del catálogo de una actividad no se modifican después de crearla.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'estado' => EstadoActividad::class,
            'prioridad' => Prioridad::class,
            'avance_manual' => 'integer',
            'fecha_inicio' => FechaCalendario::class,
            'fecha_limite' => FechaCalendario::class,
            'fecha_completada' => 'datetime',
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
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
     * M5.1: plantilla del catálogo y versión INMUTABLE vigente al crear la actividad. Editar después la
     * plantilla publica otra versión y no altera esta ejecución. Anulables (actividades libres o anteriores).
     *
     * @return BelongsTo<CatalogoActividad, $this>
     */
    public function plantillaCatalogo(): BelongsTo
    {
        return $this->belongsTo(CatalogoActividad::class, 'catalogo_actividad_id');
    }

    /** @return BelongsTo<VersionCatalogoActividad, $this> */
    public function versionCatalogo(): BelongsTo
    {
        return $this->belongsTo(VersionCatalogoActividad::class, 'version_catalogo_actividad_id');
    }

    /** @return HasMany<Tarea, $this> */
    public function tareas(): HasMany
    {
        return $this->hasMany(Tarea::class, 'actividad_id');
    }

    /** @return HasMany<ActividadTransicion, $this> */
    public function transiciones(): HasMany
    {
        return $this->hasMany(ActividadTransicion::class, 'actividad_id');
    }

    /** @return HasMany<Reserva, $this> */
    public function reservas(): HasMany
    {
        return $this->hasMany(Reserva::class, 'actividad_id');
    }

    /** @return HasMany<ActividadReprogramacion, $this> */
    public function reprogramaciones(): HasMany
    {
        return $this->hasMany(ActividadReprogramacion::class, 'actividad_id');
    }

    /** @return HasMany<ActividadNota, $this> */
    public function notas(): HasMany
    {
        return $this->hasMany(ActividadNota::class, 'actividad_id');
    }

    /** @return HasMany<Evidencia, $this> */
    public function evidencias(): HasMany
    {
        return $this->hasMany(Evidencia::class, 'actividad_id');
    }

    /**
     * Limita la consulta a lo que la cuenta puede ver (mismo criterio que ActividadPolicy::view).
     * Administrador: todas; Auditor: operaciones de su alcance. Supervisor: las de operaciones de su alcance. Operador: las suyas.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('actividades.consultar') ? $usuario->rolDefinido() : null;

        match ($rol) {
            Rol::Administrador => null,
            Rol::Auditor => $consulta->whereIn(
                $this->qualifyColumn('operacion_id'),
                Operacion::query()
                    ->visiblePara($usuario)
                    ->select('operaciones.id')
            ),
            Rol::Supervisor => $consulta->whereIn($this->qualifyColumn('operacion_id'), Operacion::query()->visiblePara($usuario)->select('operaciones.id')),
            Rol::Operador => $consulta->where($this->qualifyColumn('responsable_id'), $usuario->id),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** Añade los conteos de tareas que necesita avance() sin consultas adicionales por fila. */
    public function scopeConAvance(Builder $consulta): void
    {
        $consulta->withCount([
            'tareas as tareas_vigentes_count' => fn (Builder $q) => $q->where('estado', '!=', EstadoTarea::Cancelada->value),
            'tareas as tareas_completadas_count' => fn (Builder $q) => $q->where('estado', EstadoTarea::Completada->value),
        ]);
    }

    public function scopeNoTerminales(Builder $consulta): void
    {
        $consulta->whereIn($this->qualifyColumn('estado'), EstadoActividad::valoresNoTerminales());
    }

    public function scopeAtrasadas(Builder $consulta): void
    {
        $consulta->noTerminales()->where($this->qualifyColumn('fecha_limite'), '<', Operacion::hoy());
    }

    /** @return array{vigentes: int, completadas: int} */
    public function conteoTareas(): array
    {
        if (array_key_exists('tareas_vigentes_count', $this->attributes)) {
            return ['vigentes' => (int) $this->tareas_vigentes_count, 'completadas' => (int) $this->tareas_completadas_count];
        }

        return [
            'vigentes' => $this->tareas()->where('estado', '!=', EstadoTarea::Cancelada->value)->count(),
            'completadas' => $this->tareas()->where('estado', EstadoTarea::Completada->value)->count(),
        ];
    }

    /**
     * Avance según la arquitectura: con tareas no canceladas, porcentaje de tareas completadas;
     * sin ellas, el avance manual. Se redondea hacia abajo para no mostrar 100 % con trabajo pendiente.
     */
    public function avance(): int
    {
        ['vigentes' => $vigentes, 'completadas' => $completadas] = $this->conteoTareas();

        return $vigentes > 0 ? intdiv($completadas * 100, $vigentes) : (int) $this->avance_manual;
    }

    public function usaAvanceManual(): bool
    {
        return $this->conteoTareas()['vigentes'] === 0;
    }

    public function esResponsable(User $usuario): bool
    {
        return (int) $this->responsable_id === $usuario->id;
    }

    public function atrasada(): bool
    {
        return ! $this->estado->terminal() && $this->fecha_limite->format('Y-m-d') < Operacion::hoy();
    }

    public function diasDeAtraso(): int
    {
        return (int) $this->fecha_limite->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', Operacion::hoy()), false);
    }
}
