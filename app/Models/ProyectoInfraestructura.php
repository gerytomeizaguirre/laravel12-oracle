<?php

namespace App\Models;

use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\Rol;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Proyecto de infraestructura nueva o dentro de una existente (versión reducida). */
class ProyectoInfraestructura extends Model
{
    public const NUEVA = 'nueva';

    public const EXISTENTE = 'existente';

    public const MODALIDADES = ['interna' => 'Interno (personal propio)', 'externa' => 'Externo (contratista)', 'hibrida' => 'Híbrido'];

    protected $table = 'proyectos_infraestructura';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoProyectoInfraestructura::class, 'presupuesto_monto' => 'decimal:2', 'saldo_devuelto' => 'decimal:2', 'cerrado_at' => 'datetime'];
    }

    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    /** Columna anterior (un solo contratista): se conserva solo como historia; usar contratistas(). */
    public function contratista(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'contratista_id');
    }

    /** Contratistas del proyecto, cada uno con su número de contrato. */
    public function contratistas(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'contratistas_proyecto', 'proyecto_infraestructura_id', 'proveedor_id')
            ->withPivot('contrato')->withTimestamps()->orderBy('razon_social');
    }

    public function tareas(): HasMany
    {
        return $this->hasMany(TareaTrabajo::class, 'proyecto_infraestructura_id');
    }

    public function esNueva(): bool
    {
        return $this->alcance === self::NUEVA;
    }

    /**
     * Administrador: todos. Supervisor: los que dirige y los de sus infraestructuras.
     * Operador: aquellos en los que tiene tareas.
     */
    public function scopeVisiblePara(Builder $consulta, User $actor): Builder
    {
        if (! $actor->puedeAcceder()) {
            return $consulta->whereRaw('1 = 0');
        }

        return match ($actor->rolDefinido()) {
            Rol::Administrador => $consulta,
            Rol::Supervisor => $consulta->where(fn (Builder $q) => $q->where('supervisor_id', $actor->id)
                ->orWhereIn('infraestructura_id', app(AlcanceInfraestructura::class)->visibles($actor) ?: [0])),
            Rol::Operador => $consulta->whereHas('tareas', fn (Builder $t) => $t->asignadaA($actor->id)),
            default => $consulta->whereRaw('1 = 0'),
        };
    }
}
