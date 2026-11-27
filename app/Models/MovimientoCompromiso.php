<?php

namespace App\Models;

use App\Enums\TipoMovimientoCompromiso;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** M10.2: movimiento inmutable del historial de un compromiso (importe del movimiento e importe resultante). */
class MovimientoCompromiso extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'movimientos_compromiso';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoCompromiso::class,
            'importe' => 'decimal:2',
            'importe_resultante' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<VersionPresupuesto, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionPresupuesto::class, 'version_presupuesto_id');
    }
}
