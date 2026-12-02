<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsignacionPresupuestoArea extends Model
{
    protected $table = 'asignaciones_presupuesto_area';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['porcentaje' => 'decimal:2'];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(PresupuestoAnual::class, 'presupuesto_anual_id');
    }
}
