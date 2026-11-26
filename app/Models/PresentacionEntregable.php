<?php

namespace App\Models;

use App\Enums\EstadoRecepcionEntregable;
use App\Enums\ResultadoVerificacionEntregable;
use App\Enums\TipoEjecucion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * M8.4: presentación de un entregable para verificación. Hecho histórico inmutable: una corrección es una presentación
 * nueva (numero + 1). Guarda por separado quién registró (usuario autenticado) y quién ejecutó (usuario interno o
 * proveedor con su contrato y el personal declarado), y las condiciones de vigencia comprobadas al presentar.
 */
class PresentacionEntregable extends Model
{
    public $timestamps = false;

    protected $table = 'presentaciones_entregable';

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las presentaciones son inmutables.'));
        static::deleting(fn () => throw new LogicException('Las presentaciones no se eliminan.'));
    }

    protected function casts(): array
    {
        return ['tipo_ejecucion' => TipoEjecucion::class, 'numero' => 'integer', 'entregable_version' => 'integer',
            'contrato_version' => 'integer', 'condiciones' => 'array', 'created_at' => 'datetime'];
    }

    public function entregable(): BelongsTo
    {
        return $this->belongsTo(EntregableProyecto::class, 'entregable_id');
    }

    public function asignacion(): BelongsTo
    {
        return $this->belongsTo(AsignacionEjecutor::class, 'asignacion_id');
    }

    public function registrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    public function ejecutor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ejecutor_usuario_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function evidencias(): HasMany
    {
        return $this->hasMany(EvidenciaEntregable::class, 'presentacion_id');
    }

    public function decision(): HasOne
    {
        return $this->hasOne(DecisionEntregable::class, 'presentacion_id');
    }

    /** Estado de recepción que esta presentación determina si es la última del entregable. */
    public function estadoRecepcion(): EstadoRecepcionEntregable
    {
        return match ($this->decision?->decision) {
            null => EstadoRecepcionEntregable::Presentado,
            ResultadoVerificacionEntregable::Conforme => EstadoRecepcionEntregable::Conforme,
            ResultadoVerificacionEntregable::Devuelta => EstadoRecepcionEntregable::Devuelto,
        };
    }

    /** Quién realizó el trabajo: el usuario institucional o el proveedor (con el personal declarado), nunca el registrador. */
    public function ejecutorDescrito(): string
    {
        if ($this->tipo_ejecucion === TipoEjecucion::Interna) {
            return (string) $this->ejecutor?->name;
        }

        return trim($this->proveedor?->razon_social.' · '.$this->contrato?->codigo.($this->personal_declarado ? ' · Personal: '.$this->personal_declarado : ''), ' ·');
    }
}
