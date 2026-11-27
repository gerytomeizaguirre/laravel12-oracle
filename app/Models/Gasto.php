<?php

namespace App\Models;

use App\Enums\EstadoGasto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class Gasto extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoGasto::class, 'importe' => 'decimal:2', 'fecha_incurrido' => 'date',
            'confirmado_at' => 'datetime', 'anulado_at' => 'datetime', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $gasto): void {
            if ($gasto->getRawOriginal('estado') !== 'borrador' && $gasto->isDirty(array_diff(array_keys($gasto->getAttributes()),
                ['estado', 'anulado_por_id', 'anulado_at', 'motivo_anulacion', 'updated_at']))) {
                throw new LogicException('Los datos económicos de un gasto confirmado son inmutables.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los gastos conservan historial.'));
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(Presupuesto::class);
    }

    public function compromiso(): BelongsTo
    {
        return $this->belongsTo(CompromisoPresupuestario::class, 'compromiso_presupuestario_id');
    }

    public function partida(): BelongsTo
    {
        return $this->belongsTo(PartidaPresupuesto::class, 'partida_presupuesto_id');
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function confirmadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmado_por_id');
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por_id');
    }

    /** Gasto anulado al que este expediente corrige. */
    public function corrige(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrige_gasto_id');
    }

    /** Expediente nuevo que corrige a este gasto anulado (como máximo uno: `corrige_gasto_id` es único). */
    public function correccion(): HasOne
    {
        return $this->hasOne(self::class, 'corrige_gasto_id');
    }

    /** M10.4: pagos (borradores, registrados y cancelados) que liquidan este gasto. */
    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class);
    }

    public function comprobantes(): HasMany
    {
        return $this->hasMany(ComprobanteGasto::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoGasto::class);
    }
}
