<?php

namespace App\Models;

use App\Enums\TipoPreguntaInspeccion;
use App\Models\Concerns\RegistroInmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Fase 5 (mejora 2): pregunta de una versión de plantilla (lista de chequeo, medición o texto). */
class PreguntaInspeccion extends Model
{
    use RegistroInmutable;

    protected $table = 'preguntas_inspeccion';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoPreguntaInspeccion::class,
            'orden' => 'integer',
            'valor_esperado' => 'boolean',
            'minimo' => 'decimal:4',
            'maximo' => 'decimal:4',
            'obligatoria' => 'boolean',
            'requiere_foto' => 'boolean',
        ];
    }

    /** @return BelongsTo<VersionPlantillaInspeccion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(VersionPlantillaInspeccion::class, 'version_plantilla_inspeccion_id');
    }

    /** Criterio legible de conformidad, o null si la pregunta no se evalúa. */
    public function criterio(): ?string
    {
        return match ($this->tipo) {
            TipoPreguntaInspeccion::SiNo => $this->valor_esperado === null ? null : 'Esperado: '.($this->valor_esperado ? 'Sí' : 'No'),
            TipoPreguntaInspeccion::Medicion => match (true) {
                $this->minimo !== null && $this->maximo !== null => 'Rango: '.self::numero($this->minimo).' a '.self::numero($this->maximo).' '.$this->unidad,
                $this->minimo !== null => 'Mínimo: '.self::numero($this->minimo).' '.$this->unidad,
                $this->maximo !== null => 'Máximo: '.self::numero($this->maximo).' '.$this->unidad,
                default => null,
            },
            TipoPreguntaInspeccion::Texto => null,
        };
    }

    /** Evalúa una respuesta normalizada; null cuando la pregunta no tiene criterio. */
    public function evaluar(bool|string|null $valor): ?bool
    {
        if ($valor === null) {
            return null;
        }

        return match ($this->tipo) {
            TipoPreguntaInspeccion::SiNo => $this->valor_esperado === null ? null : $valor === $this->valor_esperado,
            TipoPreguntaInspeccion::Medicion => $this->minimo === null && $this->maximo === null ? null
                // decimal(14,4): como máximo 14 cifras significativas, exactas al redondear a 4 decimales.
                : ($this->minimo === null || round((float) $valor, 4) >= round((float) $this->minimo, 4))
                    && ($this->maximo === null || round((float) $valor, 4) <= round((float) $this->maximo, 4)),
            TipoPreguntaInspeccion::Texto => null,
        };
    }

    public static function numero(string|float|null $valor): string
    {
        if ($valor === null) {
            return '';
        }
        $texto = rtrim(rtrim(number_format((float) $valor, 4, ',', '.'), '0'), ',');

        return $texto === '-0' ? '0' : $texto;
    }
}
