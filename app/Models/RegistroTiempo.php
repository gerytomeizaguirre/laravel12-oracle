<?php

namespace App\Models;

use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Equipos de campo, etapa 1: tramo de tiempo trabajado por una persona en una tarea de trabajo o un mantenimiento.
 * Pausar cierra el tramo; reanudar abre otro. No se edita: un error se anula con motivo (GestionRegistrosTiempo).
 */
class RegistroTiempo extends Model
{
    protected $table = 'registros_tiempo';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['inicio' => 'datetime', 'fin' => 'datetime', 'anulado_at' => 'datetime', 'tarifa_hora' => 'decimal:2'];
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<TareaTrabajo, $this> */
    public function tarea(): BelongsTo
    {
        return $this->belongsTo(TareaTrabajo::class, 'tarea_trabajo_id')->withTrashed();
    }

    /** @return BelongsTo<Mantenimiento, $this> */
    public function mantenimiento(): BelongsTo
    {
        return $this->belongsTo(Mantenimiento::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por_id');
    }

    public function enCurso(): bool
    {
        return $this->fin === null && $this->anulado_at === null;
    }

    /** Minutos del tramo (en curso: hasta ahora). */
    public function minutos(): int
    {
        return (int) max(0, floor($this->inicio->diffInSeconds($this->fin ?? now(), true) / 60));
    }

    /** Infraestructura de la que depende el trabajo: la del activo del mantenimiento o la del proyecto. */
    public function infraestructuraId(): ?int
    {
        if ($this->mantenimiento !== null) {
            return $this->mantenimiento->infraestructuraId();
        }
        $infraestructura = $this->tarea?->proyectoInfraestructura?->infraestructura_id;

        return $infraestructura === null ? null : (int) $infraestructura;
    }

    /** @param  Builder<RegistroTiempo>  $consulta */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereNull('registros_tiempo.anulado_at');
    }

    /**
     * Cada persona ve sus tramos. Supervisor y Administrador ven además los del trabajo que pueden consultar
     * (Mantenimiento::visiblePara y las tareas de proyectos que puede consultar). El Operador ve solo los suyos.
     *
     * @param  Builder<RegistroTiempo>  $consulta
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): void
    {
        $rol = $actor->puedeAcceder() ? $actor->rolDefinido() : null;
        match ($rol) {
            Rol::Administrador => null,
            Rol::Supervisor => $consulta->where(fn (Builder $q) => $q->where('registros_tiempo.user_id', $actor->id)
                ->orWhereIn('registros_tiempo.mantenimiento_id', Mantenimiento::query()->withTrashed()->visiblePara($actor)->select('mantenimientos.id'))
                ->orWhere(fn (Builder $p) => $p->whereNull('registros_tiempo.mantenimiento_id')
                    ->whereIn('registros_tiempo.tarea_trabajo_id', TareaTrabajo::query()->whereNotNull('proyecto_infraestructura_id')
                        ->visiblePara($actor)->select('tareas_trabajo.id')))),
            Rol::Operador => $consulta->where('registros_tiempo.user_id', $actor->id),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
