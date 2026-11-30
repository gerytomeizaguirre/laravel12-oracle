<?php

namespace App\Models;

use App\Enums\TipoVariableMedicion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** D-03 §2.2: catálogo cerrado. Una variable en uso se desactiva; no se borra ni cambia de unidad, tipo o código. */
class VariableMedicion extends Model
{
    protected $table = 'variables_medicion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['tipo' => TipoVariableMedicion::class, 'activo' => 'boolean', 'decimales' => 'integer'];
    }

    /** @return HasMany<Medidor, $this> */
    public function medidores(): HasMany
    {
        return $this->hasMany(Medidor::class);
    }

    public function enUso(): bool
    {
        return $this->medidores()->exists()
            || PlanMantenimiento::query()->where('uso_unidad', $this->codigo)->exists()
            || VersionCatalogoActividad::query()->where('uso_unidad', $this->codigo)->exists();
    }

    public function etiqueta(): string
    {
        return "{$this->nombre} ({$this->unidad})";
    }
}
