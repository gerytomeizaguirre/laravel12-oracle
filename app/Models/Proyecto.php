<?php

namespace App\Models;

use App\Enums\EstadoActividad;
use App\Enums\EstadoPlanificacion;
use App\Enums\ModalidadProyecto;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * M8.1: ficha especializada de un proyecto. Proceso, subárea, activo, área, supervisor, nombre, objetivo, período y
 * estado operativo se leen de la orden central (operacion); aquí solo vive lo que M5 no representa.
 */
class Proyecto extends Model
{
    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (Proyecto $proyecto): void {
            // El código asignado al crear (desde null) es el único cambio admitido de estos campos.
            if (($proyecto->isDirty('codigo') && $proyecto->getRawOriginal('codigo') !== null)
                || $proyecto->isDirty(['operacion_id', 'token_envio', 'creado_por_id', 'created_at'])) {
                throw new LogicException('El código, la orden central y el autor del proyecto son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los proyectos se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return ['modalidad' => ModalidadProyecto::class, 'version' => 'integer'];
    }

    /** Fase 2: longitud mínima (sin espacios sobrantes) de la justificación de la ejecución mixta. */
    public const MINIMO_JUSTIFICACION = 30;

    /**
     * Fase 2: un proyecto mixto necesita explicar por qué participan personal institucional y proveedores externos antes
     * de planificarse o iniciarse. Una justificación vacía, de solo espacios o demasiado breve no cuenta. Interna y externa
     * no la requieren (devuelve true).
     */
    public function justificacionMixtaCompleta(): bool
    {
        return $this->modalidad !== ModalidadProyecto::Mixta
            || mb_strlen(trim((string) $this->justificacion_mixta)) >= self::MINIMO_JUSTIFICACION;
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    /** @return BelongsTo<User, $this> */
    public function coordinador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coordinador_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return HasMany<VersionProyecto, $this> */
    public function versiones(): HasMany
    {
        return $this->hasMany(VersionProyecto::class);
    }

    public function contratos(): HasMany
    {
        return $this->hasMany(Contrato::class);
    }

    public function vinculosTicket(): HasMany
    {
        return $this->hasMany(VinculoTicketProyecto::class);
    }

    /** M8.3: cronograma del proyecto. */
    public function hitos(): HasMany
    {
        return $this->hasMany(HitoProyecto::class);
    }

    public function entregables(): HasMany
    {
        return $this->hasMany(EntregableProyecto::class);
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionEjecutor::class);
    }

    /** Rutas anidadas (scopeBindings): {hito}, {entregable} y {asignacion} se resuelven solo dentro de este proyecto. */
    protected function childRouteBindingRelationshipName($childType): string
    {
        return $childType === 'asignacion' ? 'asignaciones' : parent::childRouteBindingRelationshipName($childType);
    }

    /** M8.3: ¿tiene el usuario una asignación interna activa en este proyecto? */
    public function tieneEjecutorInterno(User $usuario): bool
    {
        return $this->asignaciones()->where('usuario_id', $usuario->id)->where('activa', true)->exists()
            || $this->entregables()->where('estado', EstadoPlanificacion::Planificado->value)
                ->whereHas('actividad', fn (Builder $actividad) => $actividad->where('responsable_id', $usuario->id)
                    ->where('estado', '!=', EstadoActividad::Cancelada->value))->exists();
    }

    /**
     * Mismo criterio que ProyectoPolicy::view. Administrador: todos; Auditor: procesos asignados. Supervisor: proyectos cuya orden es
     * de un área a su cargo, que supervisa o que coordina. Operador: solo los que coordina. M8.3: ambos también los que
     * ejecutan con una asignación interna activa (la asignación queda en la historia aunque luego se retire). En ambos casos, además,
     * con asignación vigente al proceso de la orden. Ver la orden no da acceso al proyecto, ni a la inversa.
     *
     * @param  Builder<Proyecto>  $consulta
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('proyectos.consultar') ? $usuario->rolDefinido() : null;
        $alcance = fn (Builder $orden) => $orden->conProcesoAlAlcance($usuario);
        $asignado = fn (Builder $a) => $a->where('asignaciones_ejecutor.usuario_id', $usuario->id)->where('asignaciones_ejecutor.activa', true);

        match ($rol) {
            Rol::Administrador => null,
            Rol::Auditor => $consulta->whereHas('operacion', $alcance),
            Rol::Supervisor => $consulta->where(fn (Builder $q) => $q
                ->whereHas('operacion', fn (Builder $o) => $o->where(fn (Builder $w) => $w
                    ->whereIn('operaciones.area_id', $usuario->idsAreasSupervisadas() ?: [0])
                    ->orWhere('operaciones.supervisor_id', $usuario->id)))
                ->orWhere($this->qualifyColumn('coordinador_id'), $usuario->id)
                ->orWhereHas('asignaciones', $asignado)
                ->orWhereHas('entregables', fn (Builder $e) => $e->where('estado', EstadoPlanificacion::Planificado->value)
                    ->whereHas('actividad', fn (Builder $a) => $a->where('responsable_id', $usuario->id)
                        ->where('estado', '!=', EstadoActividad::Cancelada->value))))
                ->whereHas('operacion', $alcance),
            Rol::Operador => $consulta->where(fn (Builder $q) => $q->where($this->qualifyColumn('coordinador_id'), $usuario->id)
                ->orWhereHas('asignaciones', $asignado)
                ->orWhereHas('entregables', fn (Builder $e) => $e->where('estado', EstadoPlanificacion::Planificado->value)
                    ->whereHas('actividad', fn (Builder $a) => $a->where('responsable_id', $usuario->id)
                        ->where('estado', '!=', EstadoActividad::Cancelada->value))))->whereHas('operacion', $alcance),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
