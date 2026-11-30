<?php

namespace App\Models;

use App\Models\Concerns\RegistroInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fase 5 (mejora 2): contenido inmutable de una plantilla de inspección (nombre, instrucciones y preguntas). */
class VersionPlantillaInspeccion extends Model
{
    use RegistroInmutable;

    protected $table = 'versiones_plantilla_inspeccion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['numero' => 'integer', 'version_base' => 'integer'];
    }

    /** @return BelongsTo<PlantillaInspeccion, $this> */
    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(PlantillaInspeccion::class, 'plantilla_inspeccion_id');
    }

    /** @return HasMany<PreguntaInspeccion, $this> */
    public function preguntas(): HasMany
    {
        return $this->hasMany(PreguntaInspeccion::class, 'version_plantilla_inspeccion_id')->orderBy('orden');
    }

    /** @return BelongsTo<User, $this> */
    public function publicadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'publicada_por_id');
    }
}
