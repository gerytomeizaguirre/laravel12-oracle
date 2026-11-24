<?php

namespace App\Models;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\Rol;
use App\Enums\TipoRecurso;
use Database\Factories\RecursoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recurso extends Model
{
    /** @use HasFactory<RecursoFactory> */
    use HasFactory;

    protected $table = 'recursos';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados explícitos. */
    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'categoria' => CategoriaRecurso::class,
            'tipo' => TipoRecurso::class,
            'estado' => EstadoRecurso::class,
            'cantidad_total' => 'integer',
        ];
    }

    /** @return BelongsTo<Area, $this> */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** @return HasMany<Reserva, $this> */
    public function reservas(): HasMany
    {
        return $this->hasMany(Reserva::class, 'recurso_id');
    }

    /**
     * Limita la consulta a lo que la cuenta puede ver (mismo criterio que RecursoPolicy::view).
     * Administrador y Auditor: todos. Supervisor: los custodiados por sus áreas a cargo.
     * Operador: los reservados para actividades de las que es responsable.
     */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $rol = $usuario->tienePermiso('recursos.consultar') ? $usuario->rolDefinido() : null;

        match ($rol) {
            Rol::Administrador, Rol::Auditor => null,
            Rol::Supervisor => $consulta->whereIn($this->qualifyColumn('area_id'), $usuario->idsAreasSupervisadas() ?: [0]),
            Rol::Operador => $consulta->whereIn($this->qualifyColumn('id'), Reserva::query()->select('recurso_id')
                ->whereIn('actividad_id', Actividad::query()->select('id')->where('responsable_id', $usuario->id))),
            default => $consulta->whereRaw('1 = 0'),
        };
    }

    public function esIndividual(): bool
    {
        return $this->tipo === TipoRecurso::Individual;
    }

    /** Cantidad con su unidad («3 de 10 m», «1 de 1»). */
    public function formatearCantidad(int $cantidad): string
    {
        return $cantidad.($this->unidad && ! $this->esIndividual() ? ' '.$this->unidad : '');
    }
}
