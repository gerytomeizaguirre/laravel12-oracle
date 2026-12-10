<?php

namespace App\Support\Reportes;

use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;

/**
 * Filtros ya validados y resueltos contra el alcance del usuario (ResolverFiltrosReporte). Las entidades se guardan
 * como modelos visibles, nunca como IDs del navegador; el período es de días civiles en America/Tegucigalpa.
 * Plan v4: también activo, tipo de activo, tipo de mantenimiento, ejecución (interna o externa), persona, empresa y
 * agrupación (día, semana o mes); cada reporte declara cuáles admite.
 */
final readonly class FiltrosReporte
{
    public const EJECUCIONES = ['interna' => 'Personal interno', 'externa' => 'Empresa externa'];

    public const AGRUPACIONES = ['dia' => 'Día', 'semana' => 'Semana', 'mes' => 'Mes'];

    public function __construct(
        public string $fecha,
        public string $desde,
        public string $hasta,
        public ?InfraestructuraCritica $infraestructura = null,
        public ?string $estado = null,
        public ?string $tipo = null,
        public ?Activo $activo = null,
        public ?TipoActivo $tipoActivo = null,
        public ?string $tipoMantenimiento = null,
        public ?string $ejecucion = null,
        public ?User $persona = null,
        public ?Proveedor $empresa = null,
        public ?string $agrupacion = null,
        public ?ProyectoInfraestructura $proyecto = null,
    ) {}

    /**
     * Límites en UTC para columnas de instante: [00:00 local de «desde», 00:00 local del día siguiente a «hasta»).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function limitesUtc(): array
    {
        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $this->desde, Zona::ZONA)->utc(),
            CarbonImmutable::createFromFormat('!Y-m-d', $this->hasta, Zona::ZONA)->addDay()->utc(),
        ];
    }

    /** Parámetros de consulta equivalentes (para paginar y exportar con los mismos filtros). */
    public function consulta(): array
    {
        return array_filter([
            'fecha' => $this->fecha, 'desde' => $this->desde, 'hasta' => $this->hasta,
            'infraestructura' => $this->infraestructura?->id, 'estado' => $this->estado,
            'tipo' => $this->tipo, 'activo' => $this->activo?->id, 'tipo_activo' => $this->tipoActivo?->id,
            'tipo_mantenimiento' => $this->tipoMantenimiento, 'ejecucion' => $this->ejecucion, 'persona' => $this->persona?->id,
            'empresa' => $this->empresa?->id, 'agrupacion' => $this->agrupacion, 'proyecto' => $this->proyecto?->id,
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
        $lineas[] = 'Infraestructura: '.($this->infraestructura ? "{$this->infraestructura->codigo} · {$this->infraestructura->nombre}" : 'todas las autorizadas');
        if ($this->estado !== null) {
            $lineas[] = 'Estado: '.$reporte->estados()[$this->estado];
        }
        if ($this->tipo !== null) {
            $lineas[] = 'Tipo: '.$reporte->tipos()[$this->tipo];
        }
        if ($this->activo !== null) {
            $lineas[] = 'Activo: '.$this->activo->codigo.' · '.$this->activo->nombre;
        }
        if ($this->tipoActivo !== null) {
            $lineas[] = 'Tipo de activo: '.$this->tipoActivo->nombre;
        }
        if ($this->tipoMantenimiento !== null) {
            $lineas[] = 'Tipo de mantenimiento: '.(TipoMantenimiento::tryFrom($this->tipoMantenimiento)?->etiqueta() ?? $this->tipoMantenimiento);
        }
        if ($this->ejecucion !== null) {
            $lineas[] = 'Ejecución: '.self::EJECUCIONES[$this->ejecucion];
        }
        if ($this->persona !== null) {
            $lineas[] = 'Persona: '.$this->persona->name;
        }
        if ($this->empresa !== null) {
            $lineas[] = 'Empresa: '.$this->empresa->nombre;
        }
        if ($this->proyecto !== null) {
            $lineas[] = 'Proyecto: '.trim($this->proyecto->codigo.' · '.$this->proyecto->nombre, ' ·');
        }
        if ($this->agrupacion !== null) {
            $lineas[] = 'Agrupado por: '.mb_strtolower(self::AGRUPACIONES[$this->agrupacion]);
        }

        return $lineas;
    }
}
