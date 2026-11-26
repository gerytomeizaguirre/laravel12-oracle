<?php

namespace App\Models;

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

    /**
     * Mismo criterio que ProyectoPolicy::view. Administrador y Auditor: todos. Supervisor: proyectos cuya orden es
     * de un área a su cargo, que supervisa o que coordina. Operador: solo los que coordina. En ambos casos, además,
     * con asignación vigente al proceso de la orden. Ver la orden no da acceso al proyecto, ni a la inversa.
     *
     * @param  Builder<Proyecto>  $consulta
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('proyectos.consultar') ? $usuario->rolDefinido() : null;
        $alcance = fn (Builder $orden) => $orden->conProcesoAlAlcance($usuario);

        match ($rol) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $consulta->where(fn (Builder $q) => $q
                ->whereHas('operacion', fn (Builder $o) => $o->where(fn (Builder $w) => $w
                    ->whereIn('operaciones.area_id', $usuario->idsAreasSupervisadas() ?: [0])
                    ->orWhere('operaciones.supervisor_id', $usuario->id)))
                ->orWhere($this->qualifyColumn('coordinador_id'), $usuario->id))
                ->whereHas('operacion', $alcance),
            Rol::Operador => $consulta->where($this->qualifyColumn('coordinador_id'), $usuario->id)->whereHas('operacion', $alcance),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
