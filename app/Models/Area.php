<?php

namespace App\Models;

use Database\Factories\AreaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Area extends Model
{
    /** @use HasFactory<AreaFactory> */
    use HasFactory;

    protected $table = 'areas';

    /** Sin asignación masiva: las acciones usan forceFill con datos validados explícitos. */
    protected $fillable = [];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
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

    /** @return BelongsToMany<User, $this> */
    public function supervisores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'area_supervisor')->withTimestamps();
    }

    /**
     * M5.3: designaciones de aprobadores técnicos de órdenes (vigentes y revocadas). La capacidad solo
     * se ejerce si la cuenta sigue siendo supervisor activo del área (OperacionPolicy::decidirAutorizacion).
     *
     * @return BelongsToMany<User, $this>
     */
    public function aprobadores(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'aprobadores_area')
            ->withPivot(['activo', 'designado_por_id', 'revocado_por_id', 'revocado_at'])->withTimestamps();
    }

    /** @return HasMany<User, $this> */
    public function integrantes(): HasMany
    {
        return $this->hasMany(User::class, 'area_id');
    }

    /** @return HasMany<Operacion, $this> */
    public function operaciones(): HasMany
    {
        return $this->hasMany(Operacion::class, 'area_id');
    }

    public function procesos(): HasMany
    {
        return $this->hasMany(Proceso::class, 'area_id');
    }

    /** Limita la consulta al alcance organizacional del usuario; sin permiso, ningún resultado. */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $ids = $usuario->idsAreasVisibles();

        if ($ids !== null) {
            $consulta->whereIn($this->qualifyColumn('id'), $ids === [] ? [0] : $ids);
        }
    }

    public function etiqueta(): string
    {
        return $this->codigo.' · '.$this->nombre;
    }
}
