<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** M10.1: partida de una versión. El importe lo calcula el servidor (cantidad × precio unitario, HALF_UP a 2 decimales). */
class PartidaPresupuesto extends Model
{
    protected $table = 'partidas_presupuesto';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:3',
            'precio_unitario' => 'decimal:4',
            'importe' => 'decimal:2',
            'orden' => 'integer',
        ];
    }

    /** @return BelongsTo<VersionPresupuesto, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionPresupuesto::class, 'version_presupuesto_id');
    }

    /** @return BelongsTo<CategoriaPresupuestaria, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaPresupuestaria::class, 'categoria_presupuestaria_id');
    }
}
