<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Parte del presupuesto institucional asignada a una infraestructura por el Supervisor financiero. */
class AsignacionPresupuestoInfraestructura extends Model
{
    protected $table = 'asignaciones_presupuesto_infraestructura';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['monto' => 'decimal:2', 'saldo_devuelto' => 'decimal:2'];
    }

    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(PresupuestoAnual::class, 'presupuesto_anual_id');
    }

    public function infraestructura(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'infraestructura_id');
    }
}
