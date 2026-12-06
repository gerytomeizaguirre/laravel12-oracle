<?php

namespace App\Models;

use App\Enums\EstadoTraslado;
use App\Enums\Rol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Inventario, etapa 2: traslado de un material hacia otra área (o almacén). Ver App\Actions\Inventario\GestionTraslados. */
class TrasladoMaterial extends Model
{
    protected $table = 'traslados_material';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoTraslado::class, 'recibido_at' => 'datetime', 'cancelado_at' => 'datetime', 'decidido_at' => 'datetime', 'version' => 'integer'];
    }

    /** @return BelongsTo<Material, $this> */
    public function origen(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_origen_id');
    }

    /** @return BelongsTo<Material, $this> */
    public function destino(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_destino_id');
    }

    /** @return BelongsTo<Area, $this> */
    public function areaDestino(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_destino_id');
    }

    /** @return BelongsTo<User, $this> */
    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enviado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recibidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recibido_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function canceladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelado_por_id');
    }

    /** @return HasMany<MovimientoMaterial, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoMaterial::class, 'traslado_material_id');
    }

    /** Visible si se ve el material de origen o si el usuario supervisa el área de destino (quien lo recibe). */
    public function scopeVisiblePara(Builder $consulta, User $usuario): void
    {
        $consulta->where(fn (Builder $q) => $q->whereIn($this->qualifyColumn('material_origen_id'), Material::query()->visiblePara($usuario)->select('materiales.id'))
            ->when($usuario->rolDefinido() === Rol::Supervisor,
                fn (Builder $s) => $s->orWhereIn($this->qualifyColumn('area_destino_id'), $usuario->idsAreasSupervisadas() ?: [0])));
    }
}
