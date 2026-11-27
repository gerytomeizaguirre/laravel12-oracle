<?php

namespace App\Models;

use App\Enums\ResultadoConciliacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** M10.5: fotografía inmutable de una evaluación de conciliación económica (importes, comprobaciones y huella). */
class ConciliacionFinanciera extends Model
{
    protected $table = 'conciliaciones_financieras';

    public $timestamps = false;

    protected $fillable = [];

    protected function casts(): array
    {
        return ['resultado' => ResultadoConciliacion::class, 'comprobaciones' => 'array', 'created_at' => 'datetime',
            'autorizado' => 'decimal:2', 'comprometido' => 'decimal:2', 'gastado' => 'decimal:2', 'pagado' => 'decimal:2',
            'pendiente_pago' => 'decimal:2', 'remanente_compromisos' => 'decimal:2', 'desviacion' => 'decimal:2', 'desviacion_pct' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Una evaluación de conciliación no se modifica.'));
        static::deleting(fn () => throw new LogicException('Una evaluación de conciliación no se elimina.'));
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function evaluador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evaluado_por_id');
    }
}
