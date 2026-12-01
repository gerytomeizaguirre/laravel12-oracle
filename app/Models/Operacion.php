<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Enums\Rol;
use Carbon\CarbonImmutable;
use Database\Factories\OperacionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Operacion extends Model
{
    /** @use HasFactory<OperacionFactory> */
    use HasFactory;

    /** Zona de presentación propuesta; las fechas de calendario se comparan con el día local. */
    public const ZONA = 'America/Tegucigalpa';

    /**
     * E2.3D (P4): rango de una columna TIMESTAMP de MySQL/Percona, en UTC:
     * - límite inferior: 1970-01-01 00:00:01 UTC (este valor);
     * - límite superior: 2038-01-19 03:14:07 UTC.
     * Los instantes que escribe el usuario (reporte de falla, inicio/fin real) se validan contra el límite inferior:
     * fuera de rango, Percona rechaza la escritura (error 1292) aunque SQLite la acepte. Por ahora, el límite superior
     * no afecta a los registros de mantenimiento examinados, porque rechazan fechas futuras. El riesgo general de 2038
     * para las columnas TIMESTAMP queda documentado para una revisión de arquitectura posterior.
     */
    public const INSTANTE_MINIMO_UTC = '1970-01-01 00:00:01';

    protected $table = 'operaciones';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados explícitos. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoOperacion::class,
            'prioridad' => Prioridad::class,
            'fecha_inicio' => FechaCalendario::class,
            'fecha_limite' => FechaCalendario::class,
            'fecha_cierre' => 'datetime',
        ];
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return BelongsTo<User, $this> */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /**
     * M5.1: contexto operativo de la orden (proceso → subárea opcional → activo opcional). Anulable para
     * los registros anteriores; la coherencia la imponen ResolverContextoOperacion y claves compuestas.
     *
     * @return BelongsTo<Proceso, $this>
     */
    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class, 'proceso_id');
    }

    /** @return BelongsTo<Subarea, $this> */
    public function subarea(): BelongsTo
    {
        return $this->belongsTo(Subarea::class, 'subarea_id');
    }

    /** @return BelongsTo<Activo, $this> */
    public function activo(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** @return HasMany<OperacionTransicion, $this> */
    public function transiciones(): HasMany
    {
        return $this->hasMany(OperacionTransicion::class, 'operacion_id');
    }

    /** @return HasMany<OperacionReprogramacion, $this> */
    public function reprogramaciones(): HasMany
    {
        return $this->hasMany(OperacionReprogramacion::class, 'operacion_id');
    }

    /** @return HasMany<Actividad, $this> */
    public function actividades(): HasMany
    {
        return $this->hasMany(Actividad::class, 'operacion_id');
    }

    /**
     * M5.3: solicitudes de autorización (todas las revisiones, con sus decisiones).
     *
     * @return HasMany<SolicitudAutorizacion, $this>
     */
    public function solicitudesAutorizacion(): HasMany
    {
        return $this->hasMany(SolicitudAutorizacion::class, 'operacion_id');
    }

    /** M6.2: ocurrencia preventiva que generó la orden (como máximo una, UNIQUE en la base). @return HasOne<OcurrenciaMantenimiento, $this> */
    public function ocurrenciaPreventiva(): HasOne
    {
        return $this->hasOne(OcurrenciaMantenimiento::class, 'operacion_id');
    }

    /** M6.4: necesidad correctiva que originó la orden (como máximo una, UNIQUE en la base). @return HasOne<OrdenCorrectiva, $this> */
    public function ordenCorrectiva(): HasOne
    {
        return $this->hasOne(OrdenCorrectiva::class, 'operacion_id');
    }

    /** M8.1: proyecto del que es orden central (como máximo uno, UNIQUE en la base). @return HasOne<Proyecto, $this> */
    public function proyecto(): HasOne
    {
        return $this->hasOne(Proyecto::class, 'operacion_id');
    }

    /** M6.3: última recepción técnica (mayor número), para listados. @return HasOne<RecepcionOrden, $this> */
    public function ultimaRecepcion(): HasOne
    {
        return $this->hasOne(RecepcionOrden::class, 'operacion_id')->ofMany('numero', 'max');
    }

    /** M6.3: registro técnico de la intervención (como máximo uno, UNIQUE en la base). @return HasOne<IntervencionMantenimiento, $this> */
    public function intervencion(): HasOne
    {
        return $this->hasOne(IntervencionMantenimiento::class, 'operacion_id');
    }

    /** M5.4: solicitudes de recepción técnica (conformidad), una por envío. @return HasMany<RecepcionOrden, $this> */
    public function recepciones(): HasMany
    {
        return $this->hasMany(RecepcionOrden::class, 'operacion_id');
    }

    /** @return HasMany<Reserva, $this> */
    public function reservas(): HasMany
    {
        return $this->hasMany(Reserva::class, 'operacion_id');
    }

    /** M10.1: presupuesto único de la orden (UNIQUE en la base); M6 y M8 usan este. @return HasOne<Presupuesto, $this> */
    public function presupuesto(): HasOne
    {
        return $this->hasOne(Presupuesto::class, 'operacion_id');
    }

    /**
     * M5.2: una orden con proceso exige, además del alcance por área, asignación explícita vigente a ese
     * proceso (F1.1). Las órdenes sin proceso conservan el alcance anterior. Administrador: todas.
     * Restringe, nunca amplía: se combina con el alcance de cada rol.
     */
    public function procesoAlAlcance(User $usuario): bool
    {
        return match ($usuario->rolDefinido()) {
            Rol::Administrador => true,
            Rol::Auditor => $this->proceso_id !== null
                && $usuario->tieneProcesoAsignado((int) $this->proceso_id),
            default => $this->proceso_id === null
                || $usuario->tieneProcesoAsignado((int) $this->proceso_id),
        };
    }

    /** Equivalente en consulta de procesoAlAlcance. */
    public function scopeConProcesoAlAlcance(Builder $consulta, User $usuario): void
    {
        if ($usuario->rolDefinido() === Rol::Auditor) {
            $consulta->whereIn(
                $this->qualifyColumn('proceso_id'),
                $usuario->consultaProcesosAsignados()
            );
        } elseif ($usuario->rolDefinido() !== Rol::Administrador) {
            $consulta->where(fn (Builder $q) => $q->whereNull($this->qualifyColumn('proceso_id'))
                ->orWhereIn($this->qualifyColumn('proceso_id'), $usuario->consultaProcesosAsignados()));
        }
    }

    /**
     * Limita la consulta a lo que la cuenta puede ver (mismo criterio que OperacionPolicy::view).
     * Administrador: todas; Auditor: procesos asignados. Supervisor: las de sus áreas a cargo y las que supervisa o supervisó,
     * y si tienen proceso, solo de procesos asignados (M5.2). Operador: solo las vinculadas a sus
     * asignaciones (actividades de las que es o fue responsable).
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('operaciones.consultar') ? $usuario->rolDefinido() : null;

        match ($rol) {
            Rol::Administrador => null,
            Rol::Auditor => $consulta->whereIn(
                $this->qualifyColumn('proceso_id'),
                $usuario->consultaProcesosAsignados()
            ),
            Rol::Supervisor => $consulta->where(fn (Builder $q) => $q
                ->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0])
                ->orWhere($this->qualifyColumn('supervisor_id'), $usuario->id))->conProcesoAlAlcance($usuario),
            Rol::Operador => $consulta->whereIn($this->qualifyColumn('id'),
                Actividad::query()->select('operacion_id')->where('responsable_id', $usuario->id)),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** D-04: la consulta de importes exige un alcance financiero; el alcance operativo no basta. */
    public function scopeFinanzasVisiblesPara(Builder $consulta, User $usuario): void
    {
        if (! $usuario->tienePermiso('presupuestos.consultar')) {
            $consulta->whereRaw('1 = 0');

            return;
        }
        match ($usuario->rolDefinido()) {
            Rol::Administrador => $consulta->whereRaw('1 = 0'),
            Rol::Auditor => $consulta->whereIn($this->qualifyColumn('proceso_id'), $usuario->consultaProcesosAsignados()),
            Rol::Supervisor => $consulta->whereExists(function ($q) use ($usuario) {
                $q->selectRaw('1')->from('designaciones_economicas as de')
                    ->whereColumn('de.area_id', $this->qualifyColumn('area_id'))
                    // D4: una designación excepcional nunca habilita listados; solo designaciones ordinarias.
                    ->where('de.user_id', $usuario->id)->where('de.activa', true)->where('de.excepcional', false)
                    ->whereIn('de.facultad', ['gestor', 'aprobador', 'conciliador'])
                    ->where('de.vigente_desde', '<=', now())
                    ->where(fn ($v) => $v->whereNull('de.vigente_hasta')->orWhere('de.vigente_hasta', '>', now()))
                    ->where(fn ($v) => $v->whereNull('de.proceso_id')->orWhereColumn('de.proceso_id', $this->qualifyColumn('proceso_id')))
                    ->where(fn ($v) => $v->whereNull('de.operacion_id')->orWhereColumn('de.operacion_id', $this->qualifyColumn('id')))
                    ->where(fn ($v) => $v->where('de.excepcional', true)
                        ->orWhere(fn ($normal) => $normal
                            ->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0])
                            ->whereIn($this->qualifyColumn('proceso_id'), $usuario->consultaProcesosAsignados())));
            }),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    /** @param  Builder<Operacion>  $consulta */
    public function scopeNoTerminales(Builder $consulta): void
    {
        $consulta->whereIn($this->qualifyColumn('estado'), EstadoOperacion::valoresNoTerminales());
    }

    /** Atraso: condición calculada (fecha límite vencida y estado no terminal), no un estado. */
    public function scopeAtrasadas(Builder $consulta): void
    {
        $consulta->noTerminales()->where($this->qualifyColumn('fecha_limite'), '<', self::hoy());
    }

    public function atrasada(): bool
    {
        return ! $this->estado->terminal() && $this->fecha_limite->format('Y-m-d') < self::hoy();
    }

    /** Días de atraso (positivo) o restantes (negativo o cero) respecto de la fecha límite. */
    public function diasDeAtraso(): int
    {
        // Ambas fechas como días de calendario en la misma zona, para no desplazar el resultado por horas.
        return (int) $this->fecha_limite->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', self::hoy()), false);
    }

    public function duracionDias(): int
    {
        return (int) $this->fecha_inicio->diffInDays($this->fecha_limite) + 1;
    }

    /**
     * Avance según la arquitectura: media simple de los avances de las actividades no canceladas;
     * sin actividades, 0 %. Se redondea hacia abajo para no presentar como completa una operación pendiente.
     */
    public function avance(): int
    {
        $avances = $this->actividades()->where('estado', '!=', EstadoActividad::Cancelada->value)
            ->conAvance()->get(['id', 'avance_manual'])->map(fn (Actividad $a) => $a->avance());

        return $avances->isEmpty() ? 0 : intdiv((int) $avances->sum(), $avances->count());
    }

    public static function hoy(): string
    {
        return now(self::ZONA)->toDateString();
    }
}
