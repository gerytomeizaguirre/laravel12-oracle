<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Expediente documental preparatorio: no constituye una decisión ni libera obligaciones. */
class ActuacionContractual extends Model
{
    public $timestamps = false;

    protected $table = 'actuaciones_contractuales';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La actuación contractual histórica es inmutable.'));
        static::deleting(fn () => throw new LogicException('La actuación contractual histórica no se elimina.'));
    }

    protected function casts(): array
    {
        return ['version_contrato' => 'integer', 'importe_declarado' => 'decimal:2', 'created_at' => 'datetime'];
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function documento(): BelongsTo
    {
        return $this->belongsTo(DocumentoContrato::class, 'documento_contrato_id');
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function compromiso(): BelongsTo
    {
        return $this->belongsTo(CompromisoPresupuestario::class, 'compromiso_presupuestario_id');
    }
}
