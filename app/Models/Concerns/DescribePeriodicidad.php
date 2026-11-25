<?php

namespace App\Models\Concerns;

use App\Enums\CombinacionPeriodicidad;
use App\Enums\Periodicidad;

/**
 * Descripción legible de una periodicidad estructurada (F1.3). La usan las versiones del catálogo y los planes
 * preventivos (M6.1), que guardan las mismas columnas: periodicidad, tiempo_*, uso_* y combinacion.
 */
trait DescribePeriodicidad
{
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
}
