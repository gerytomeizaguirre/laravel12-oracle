<?php

namespace App\Models;

use App\Enums\EstadoLote;
use App\Support\Zona;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Inventario, etapa 2: lote de un material con control de lotes. Su existencia solo cambia con movimientos (movimiento_lote). */
class LoteMaterial extends Model
{
    protected $table = 'lotes_material';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['vence' => 'date', 'estado' => EstadoLote::class, 'bloqueado_at' => 'datetime', 'decidido_at' => 'datetime'];
    }

    /** @return BelongsTo<Material, $this> */
    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function vencido(): bool
    {
        return $this->vence !== null && $this->vence->toDateString() < now(Zona::ZONA)->toDateString();
    }

    /** Vence dentro de los próximos $dias días (incluye hoy); no incluye los ya vencidos. */
    public function porVencer(int $dias = 30): bool
    {
        $hoy = now(Zona::ZONA);

        return $this->vence !== null && ! $this->vencido() && $this->vence->toDateString() <= $hoy->copy()->addDays($dias)->toDateString();
    }
}
