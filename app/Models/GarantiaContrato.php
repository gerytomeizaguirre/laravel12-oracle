<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\VigenciaGarantia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * M8.4 (RF-070): garantía contractual documental de un contrato M8.2 (el proyecto se obtiene del contrato). No es pago,
 * gasto, retención ni obligación liquidada. Las fechas son las documentadas por quien registra; no se deducen del contrato
 * ni de un entregable. Cada cambio publica una versión con motivo; no se elimina.
 */
class GarantiaContrato extends Model
{
    protected $table = 'garantias_contrato';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(function (self $garantia): void {
            if (($garantia->isDirty('codigo') && $garantia->getRawOriginal('codigo') !== null)
                || $garantia->isDirty(['contrato_id', 'token_envio', 'creada_por_id', 'created_at'])) {
                throw new LogicException('La identidad y el contrato de la garantía son permanentes.');
            }
        });
        static::deleting(fn () => throw new LogicException('Las garantías se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return ['fecha_inicio' => FechaCalendario::class, 'fecha_vencimiento' => FechaCalendario::class,
            'version' => 'integer', 'version_contrato' => 'integer'];
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function creadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por_id');
    }

    public function versiones(): HasMany
    {
        return $this->hasMany(VersionGarantia::class, 'garantia_id');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(DocumentoGarantia::class, 'garantia_id');
    }

    /** Vigencia calculada hoy con las fechas documentadas; no depende del estado del contrato ni del proveedor. */
    public function vigencia(): VigenciaGarantia
    {
        return VigenciaGarantia::calcular($this->getRawOriginal('fecha_inicio'), $this->getRawOriginal('fecha_vencimiento'), Operacion::hoy());
    }
}
