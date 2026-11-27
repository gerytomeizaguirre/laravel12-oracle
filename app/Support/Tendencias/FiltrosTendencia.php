<?php

namespace App\Support\Tendencias;

use App\Models\Area;
use App\Models\Proceso;

/** M11.4: filtros ya resueltos y autorizados (área y proceso visibles para el actor; período validado). */
final class FiltrosTendencia
{
    public function __construct(
        public readonly Periodo $periodo,
        public readonly ?Area $area = null,
        public readonly ?Proceso $proceso = null,
    ) {}

    /** @return array<string, string|int> parámetros de consulta equivalentes (para enlaces y formularios) */
    public function consulta(): array
    {
        return array_filter([
            'granularidad' => $this->periodo->granularidad, 'desde' => $this->periodo->desde(), 'hasta' => $this->periodo->hasta(),
            'area' => $this->area?->id, 'proceso' => $this->proceso?->id,
        ], fn ($v) => $v !== null);
    }

    /** @return list<string> */
    public function descripcion(): array
    {
        return [
            'Período: '.$this->periodo->descripcion(),
            'Área: '.($this->area ? "{$this->area->codigo} · {$this->area->nombre}" : 'todas las autorizadas'),
            'Proceso: '.($this->proceso ? "{$this->proceso->codigo} · {$this->proceso->nombre}" : 'todos los autorizados'),
        ];
    }
}
