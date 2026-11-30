<?php

namespace App\Models;

use App\Enums\EstadoLectura;
use App\Enums\TipoVariableMedicion;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * D-03 §2.1: medidor de un activo (uso acumulado o condición). Sin asignación masiva; nunca se elimina. Una sustitución
 * retira el medidor y crea otro que lo reemplaza, de modo que el uso acumulado se calcula por tramos.
 */
class Medidor extends Model
{
    protected $table = 'medidores';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'base_valor' => 'decimal:3', 'base_acumulado' => 'decimal:3',
            'umbral_minimo' => 'decimal:3', 'umbral_maximo' => 'decimal:3', 'retirado_at' => 'datetime', 'instalado_at' => 'datetime'];
    }

    /** @return BelongsTo<Activo, $this> */
    public function activoMedido(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** @return BelongsTo<VariableMedicion, $this> */
    public function variable(): BelongsTo
    {
        return $this->belongsTo(VariableMedicion::class, 'variable_medicion_id');
    }

    /** @return HasMany<LecturaMedidor, $this> */
    public function lecturas(): HasMany
    {
        return $this->hasMany(LecturaMedidor::class);
    }

    /** @return BelongsTo<Medidor, $this> */
    public function reemplaza(): BelongsTo
    {
        return $this->belongsTo(Medidor::class, 'reemplaza_medidor_id');
    }

    /** @return HasOne<Medidor, $this> */
    public function reemplazadoPor(): HasOne
    {
        return $this->hasOne(Medidor::class, 'reemplaza_medidor_id');
    }

    public function esUso(): bool
    {
        return $this->variable->tipo === TipoVariableMedicion::UsoAcumulado;
    }

    /** Uso equivalente continuo entre medidores sustituidos (D-03 §2.1). */
    public function equivalente(string $valor): string
    {
        return (string) BigDecimal::of((string) $this->base_acumulado)->plus(BigDecimal::of($valor))
            ->minus(BigDecimal::of((string) $this->base_valor))->toScale(3);
    }

    public function ultimaValida(): ?LecturaMedidor
    {
        return $this->lecturas()->where('estado', EstadoLectura::Valida->value)->orderByDesc('medido_at')->orderByDesc('id')->first();
    }
}
