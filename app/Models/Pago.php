<?php

namespace App\Models;

use App\Enums\EstadoPago;
use App\Enums\MetodoPago;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * M10.4 (RF-083): desembolso declarado sobre un gasto confirmado. Orden, presupuesto, compromiso, contrato y moneda se
 * copian del gasto al crear el borrador y se revalidan contra él al registrar; nunca se eligen en el formulario.
 */
class Pago extends Model
{
    protected $table = 'pagos';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['estado' => EstadoPago::class, 'metodo' => MetodoPago::class, 'importe' => 'decimal:2', 'fecha_pago' => 'date',
            'registrado_at' => 'datetime', 'cancelado_at' => 'datetime', 'anulado_at' => 'datetime', 'version' => 'integer',
            'corrige_pago_id' => 'integer', 'anulado_por_id' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $pago): void {
            if ($pago->getRawOriginal('estado') !== EstadoPago::Borrador->value) {
                throw new LogicException('Un pago registrado o cancelado es definitivo.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los pagos conservan historial.'));
    }

    /** Referencia visible sin permiso de gestión: solo los cuatro últimos caracteres. */
    public function referenciaEnmascarada(): ?string
    {
        if ($this->referencia === null) {
            return null;
        }

        return mb_strlen($this->referencia) <= 4 ? '••••' : '••••'.mb_substr($this->referencia, -4);
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function gasto(): BelongsTo
    {
        return $this->belongsTo(Gasto::class);
    }

    public function compromiso(): BelongsTo
    {
        return $this->belongsTo(CompromisoPresupuestario::class, 'compromiso_presupuestario_id');
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }

    public function canceladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelado_por_id');
    }

    public function comprobantes(): HasMany
    {
        return $this->hasMany(ComprobantePago::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoPago::class);
    }

    public function solicitudes(): HasMany
    {
        return $this->hasMany(SolicitudPago::class);
    }

    /** B-06 (D-03): pago anulado al que este sustituye. */
    public function corrige(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrige_pago_id');
    }

    /** B-06 (D-03): pagos que sustituyen a este (como máximo uno vigente). */
    public function sustitutos(): HasMany
    {
        return $this->hasMany(self::class, 'corrige_pago_id');
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por_id');
    }

    public function anulaciones(): HasMany
    {
        return $this->hasMany(SolicitudAnulacionPago::class);
    }

    public function reintegros(): HasMany
    {
        return $this->hasMany(ReintegroPago::class);
    }
}
