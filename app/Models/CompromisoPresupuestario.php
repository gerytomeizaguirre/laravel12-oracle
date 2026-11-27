<?php

namespace App\Models;

use App\Enums\EstadoCompromiso;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M10.2 (RF-081): obligación económica de una orden. Importe original inmutable; importe vigente = estado actual,
 * reconstruible desde sus movimientos. Comprometer no es gastar ni pagar (M10.3/M10.4).
 */
class CompromisoPresupuestario extends Model
{
    protected $table = 'compromisos_presupuestarios';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'estado' => EstadoCompromiso::class,
            'importe_original' => 'decimal:2',
            'importe_vigente' => 'decimal:2',
            'contrato_version' => 'integer',
            'activado_at' => 'datetime',
            'cerrado_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Operacion, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class, 'operacion_id');
    }

    /** @return BelongsTo<Presupuesto, $this> */
    public function presupuesto(): BelongsTo
    {
        return $this->belongsTo(Presupuesto::class, 'presupuesto_id');
    }

    /** @return BelongsTo<PartidaPresupuesto, $this> */
    public function partida(): BelongsTo
    {
        return $this->belongsTo(PartidaPresupuesto::class, 'partida_presupuesto_id');
    }

    /** @return BelongsTo<Contrato, $this> */
    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class, 'contrato_id');
    }

    /** @return BelongsTo<Moneda, $this> */
    public function moneda(): BelongsTo
    {
        return $this->belongsTo(Moneda::class, 'moneda_id');
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** @return BelongsTo<VersionPresupuesto, $this> */
    public function versionAutorizada(): BelongsTo
    {
        return $this->belongsTo(VersionPresupuesto::class, 'version_autorizada_id');
    }

    /** @return HasMany<MovimientoCompromiso, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoCompromiso::class, 'compromiso_presupuestario_id')->orderBy('id');
    }
}
