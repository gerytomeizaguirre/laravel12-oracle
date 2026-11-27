<?php

namespace App\Support\Reportes;

use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use Carbon\CarbonImmutable;

/**
 * Filtros ya validados y resueltos contra el alcance del usuario (ResolverFiltrosReporte). Las entidades se guardan
 * como modelos visibles, nunca como IDs del navegador; el período es de días civiles en America/Tegucigalpa.
 */
final readonly class FiltrosReporte
{
    public function __construct(
        public string $fecha,
        public string $desde,
        public string $hasta,
        public ?Area $area = null,
        public ?Proceso $proceso = null,
        public ?string $estado = null,
        public ?string $tipo = null,
        public ?Proyecto $proyecto = null,
    ) {}

    /**
     * Límites en UTC para columnas de instante: [00:00 local de «desde», 00:00 local del día siguiente a «hasta»).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function limitesUtc(): array
    {
        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $this->desde, Operacion::ZONA)->utc(),
            CarbonImmutable::createFromFormat('!Y-m-d', $this->hasta, Operacion::ZONA)->addDay()->utc(),
        ];
    }

    /** Parámetros de consulta equivalentes (para paginar y exportar con los mismos filtros). */
    public function consulta(): array
    {
        return array_filter([
            'fecha' => $this->fecha, 'desde' => $this->desde, 'hasta' => $this->hasta,
            'area' => $this->area?->id, 'proceso' => $this->proceso?->id, 'estado' => $this->estado,
            'tipo' => $this->tipo, 'proyecto' => $this->proyecto?->id,
        ], fn ($v) => $v !== null);
    }

    /**
     * Descripción legible de los filtros aplicados (encabezado de la vista previa, del PDF y del XLSX).
     *
     * @return list<string>
     */
    public function descripcion(DefinicionReporte $reporte): array
    {
        $civil = fn (string $d) => CarbonImmutable::createFromFormat('!Y-m-d', $d)->format('d/m/Y');
        $criterio = $reporte->fechas()[$this->fecha];
        $lineas = [$criterio['etiqueta'].': del '.$civil($this->desde).' al '.$civil($this->hasta)
            .(isset($criterio['aclaracion']) ? ' ('.$criterio['aclaracion'].')' : '')];
        $lineas[] = 'Área: '.($this->area ? "{$this->area->codigo} · {$this->area->nombre}" : 'todas las autorizadas');
        $lineas[] = 'Proceso: '.($this->proceso ? "{$this->proceso->codigo} · {$this->proceso->nombre}" : 'todos los autorizados');
        if ($this->proyecto) {
            $lineas[] = 'Proyecto: '.$this->proyecto->codigo;
        }
        if ($this->estado !== null) {
            $lineas[] = 'Estado: '.$reporte->estados()[$this->estado];
        }
        if ($this->tipo !== null) {
            $lineas[] = 'Tipo: '.$reporte->tipos()[$this->tipo];
        }

        return $lineas;
    }
}
