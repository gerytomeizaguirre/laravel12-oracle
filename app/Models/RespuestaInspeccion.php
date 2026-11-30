<?php

namespace App\Models;

use App\Enums\TipoPreguntaInspeccion;
use App\Models\Concerns\RegistroInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Fase 5 (mejora 2): respuesta a una pregunta de la versión usada, con su evaluación de conformidad. Inmutable. */
class RespuestaInspeccion extends Model
{
    use RegistroInmutable;

    protected $table = 'respuestas_inspeccion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['valor_si_no' => 'boolean', 'valor_numero' => 'decimal:4', 'conforme' => 'boolean'];
    }

    /** @return BelongsTo<Inspeccion, $this> */
    public function inspeccion(): BelongsTo
    {
        return $this->belongsTo(Inspeccion::class);
    }

    /** @return BelongsTo<PreguntaInspeccion, $this> */
    public function pregunta(): BelongsTo
    {
        return $this->belongsTo(PreguntaInspeccion::class, 'pregunta_inspeccion_id');
    }

    /** @return HasMany<FotoInspeccion, $this> */
    public function fotos(): HasMany
    {
        return $this->hasMany(FotoInspeccion::class);
    }

    public function valorLegible(): string
    {
        return match ($this->pregunta->tipo) {
            TipoPreguntaInspeccion::SiNo => $this->valor_si_no === null ? 'Sin respuesta' : ($this->valor_si_no ? 'Sí' : 'No'),
            TipoPreguntaInspeccion::Medicion => $this->valor_numero === null ? 'Sin respuesta'
                : trim(PreguntaInspeccion::numero($this->valor_numero).' '.$this->pregunta->unidad),
            TipoPreguntaInspeccion::Texto => $this->valor_texto ?? 'Sin respuesta',
        };
    }
}
