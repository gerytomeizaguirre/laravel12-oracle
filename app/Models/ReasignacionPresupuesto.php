<?php

namespace App\Models;

use App\Enums\EstadoReasignacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reasignación de presupuesto de una infraestructura a otra. */
class ReasignacionPresupuesto extends Model
{
    protected $table = 'reasignaciones_presupuesto';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoReasignacion::class, 'monto_propuesto' => 'decimal:2', 'monto_aprobado' => 'decimal:2',
            'decidido_at' => 'datetime', 'ejecutado_at' => 'datetime'];
    }

    public function origen(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'origen_infraestructura_id');
    }

    public function destino(): BelongsTo
    {
        return $this->belongsTo(InfraestructuraCritica::class, 'destino_infraestructura_id');
    }

    public function propuestoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'propuesto_por_id');
    }

    public function decididoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }
}
