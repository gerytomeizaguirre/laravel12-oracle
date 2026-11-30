<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * D-20: acto de reapertura de un cierre financiero confirmado. El gestor la solicita con motivo y evidencia; la
 * autoriza o deniega un conciliador independiente. Autorizada, el cierre original pierde validez operativa (sin
 * cambiar ninguno de sus datos) y la orden pasa a un ciclo de conciliación nuevo.
 * Estados: solicitada → autorizada | denegada | retirada. Contenido inmutable; sin borrado (restricciones en la base).
 */
class ReaperturaCierreFinanciero extends Model
{
    public const SOLICITADA = 'solicitada';

    public const AUTORIZADA = 'autorizada';

    public const DENEGADA = 'denegada';

    public const RETIRADA = 'retirada';

    protected $table = 'reaperturas_cierre_financiero';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['operacion_id' => 'integer', 'cierre_financiero_id' => 'integer', 'solicitado_por_id' => 'integer', 'decidido_por_id' => 'integer',
            'retirado_por_id' => 'integer', 'excluye_confirmador' => 'boolean',
            'solicitado_at' => 'datetime', 'decidido_at' => 'datetime', 'retirado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Una reapertura de cierre financiero no se elimina.'));
    }

    public function etiqueta(): string
    {
        return match ($this->estado) {
            self::SOLICITADA => 'Pendiente de decisión',
            self::AUTORIZADA => 'Autorizada',
            self::DENEGADA => 'Denegada',
            self::RETIRADA => 'Retirada',
            default => $this->estado,
        };
    }

    public function abierta(): bool
    {
        return $this->estado === self::SOLICITADA;
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(Operacion::class);
    }

    public function cierre(): BelongsTo
    {
        return $this->belongsTo(CierreFinanciero::class, 'cierre_financiero_id');
    }

    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por_id');
    }

    public function decisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidido_por_id');
    }

    public function evidencia(): HasOne
    {
        return $this->hasOne(EvidenciaCorreccionEconomica::class, 'reapertura_cierre_financiero_id');
    }
}
