<?php

namespace App\Models;

use App\Enums\CombinacionPeriodicidad;
use App\Enums\Periodicidad;
use App\Enums\UnidadTiempo;
use App\Enums\UnidadUso;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Versión inmutable del contenido de una plantilla: textos, evidencia, periodicidad y criterios.
 * Nunca se actualiza tras crearse; editar la plantilla crea la versión siguiente.
 */
class VersionCatalogoActividad extends Model
{
    protected $table = 'versiones_catalogo_actividad';

    protected $fillable = [];

    /** Campos que forman la definición (sin criterios, que se comparan aparte). */
    public const CAMPOS_DEFINICION = ['nombre', 'descripcion', 'objetivo', 'indicaciones', 'evidencia_requerida', 'evidencia_detalle',
        'periodicidad', 'tiempo_unidad', 'tiempo_intervalo', 'uso_unidad', 'uso_intervalo', 'combinacion'];

    /** M5.1: las actividades ejecutadas referencian versiones; modificarlas o borrarlas alteraría su historial. */
    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Las versiones del catálogo son inmutables: edita la plantilla para publicar una nueva.'));
        static::deleting(fn () => throw new \LogicException('Las versiones del catálogo no se eliminan.'));
    }

    protected function casts(): array
    {
        return [
            'numero' => 'integer', 'evidencia_requerida' => 'boolean', 'periodicidad' => Periodicidad::class,
            'tiempo_unidad' => UnidadTiempo::class, 'tiempo_intervalo' => 'integer', 'uso_unidad' => UnidadUso::class,
            'uso_intervalo' => 'integer', 'combinacion' => CombinacionPeriodicidad::class,
        ];
    }

    public function plantilla(): BelongsTo
    {
        return $this->belongsTo(CatalogoActividad::class, 'catalogo_actividad_id');
    }

    public function criterios(): HasMany
    {
        return $this->hasMany(CriterioCumplimiento::class, 'version_id')->orderBy('orden');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    /** Texto legible de la regla, derivado de las columnas estructuradas (nunca almacenado). */
    public function descripcionPeriodicidad(): string
    {
        $tiempo = $this->tiempo_unidad && $this->tiempo_intervalo
            ? ($this->tiempo_intervalo === 1 ? 'cada '.$this->tiempo_unidad->etiqueta(1) : 'cada '.$this->tiempo_intervalo.' '.$this->tiempo_unidad->etiqueta())
            : null;
        $uso = $this->uso_unidad && $this->uso_intervalo
            ? 'cada '.number_format($this->uso_intervalo, 0, ',', '.').' '.$this->uso_unidad->etiqueta($this->uso_intervalo)
            : null;

        return match ($this->periodicidad) {
            Periodicidad::BajoDemanda => 'Bajo demanda (sin periodicidad)',
            Periodicidad::Tiempo => ucfirst((string) $tiempo),
            Periodicidad::Uso => ucfirst((string) $uso),
            Periodicidad::TiempoYUso => $this->combinacion === CombinacionPeriodicidad::Independientes
                ? ucfirst((string) $tiempo).' y, por separado, '.$uso
                : ucfirst((string) $tiempo).' o '.$uso.', lo que ocurra primero',
        };
    }

    /** Definición normalizada para comparar si una edición cambia el contenido. */
    public function definicion(): array
    {
        $valores = [];
        foreach (self::CAMPOS_DEFINICION as $campo) {
            $valor = $this->getAttribute($campo);
            $valores[$campo] = $valor instanceof \BackedEnum ? $valor->value : $valor;
        }
        $valores['criterios'] = $this->criterios->map(fn (CriterioCumplimiento $c) => [
            'descripcion' => $c->descripcion, 'obligatorio' => (bool) $c->obligatorio,
        ])->all();

        return $valores;
    }
}
