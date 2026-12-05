<?php

namespace App\Models;

use App\Enums\TipoAusencia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Equipos de campo, etapa 2: período (fechas civiles, ambos días incluidos) en que una persona no está disponible.
 * No se edita: un error se anula con motivo. El tipo solo lo ven la persona y sus supervisores (minimización de datos).
 */
class Ausencia extends Model
{
    protected $table = 'ausencias';

    protected $fillable = [];

    protected function casts(): array
    {
        return ['tipo' => TipoAusencia::class, 'desde' => 'date', 'hasta' => 'date', 'anulada_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por_id');
    }

    /** @param  Builder<Ausencia>  $consulta */
    public function scopeVigentes(Builder $consulta): void
    {
        $consulta->whereNull('ausencias.anulada_at');
    }

    /** Ausencias que tocan el rango [$desde, $hasta] (fechas civiles). @param  Builder<Ausencia>  $consulta */
    public function scopeEntre(Builder $consulta, string $desde, string $hasta): void
    {
        $consulta->whereDate('ausencias.desde', '<=', $hasta)->whereDate('ausencias.hasta', '>=', $desde);
    }

    public function cubre(string $fecha): bool
    {
        return $this->desde->toDateString() <= $fecha && $this->hasta->toDateString() >= $fecha;
    }
}
