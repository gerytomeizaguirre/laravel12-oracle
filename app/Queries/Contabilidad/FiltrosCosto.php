<?php

namespace App\Queries\Contabilidad;

use App\Support\Zona;
use Carbon\CarbonImmutable;

/**
 * Plan v4: filtros comunes de costos (Contabilidad, paneles, comparación y reportes). Los IDs ya vienen resueltos contra
 * el alcance del usuario; aun así CostosOperacion vuelve a aplicar el alcance (AlcanceCostos) a cada línea.
 * Período en días civiles de America/Tegucigalpa; null = sin límite (ficha de un mantenimiento, tarea o proyecto).
 */
final readonly class FiltrosCosto
{
    public const CONCEPTOS = ['mano_obra' => 'Mano de obra interna', 'contratacion' => 'Contratación externa',
        'materiales' => 'Materiales', 'otros' => 'Otros costos', 'compras' => 'Compras recibidas'];

    /** Conceptos que forman el costo de operación (las compras van aparte: lo comprado entra al inventario y se cuenta al consumirse). */
    public const OPERATIVOS = ['mano_obra', 'contratacion', 'materiales', 'otros'];

    public function __construct(
        public ?string $desde = null,
        public ?string $hasta = null,
        public ?int $infraestructuraId = null,
        public ?int $activoId = null,
        public ?int $tipoActivoId = null,
        public ?string $tipoMantenimiento = null,
        public ?string $ejecucion = null,
        public ?int $personaId = null,
        public ?int $empresaId = null,
        public ?int $mantenimientoId = null,
        public ?int $proyectoId = null,
        public ?int $tareaId = null,
    ) {}

    public static function mesActual(): self
    {
        $hoy = CarbonImmutable::now(Zona::ZONA);

        return new self($hoy->startOfMonth()->toDateString(), $hoy->endOfMonth()->toDateString());
    }

    /** @param array<string, mixed> $cambios */
    public function con(array $cambios): self
    {
        return new self(...array_merge(get_object_vars($this), $cambios));
    }

    /** Límites UTC [inicio local de «desde», inicio local del día siguiente a «hasta»). @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable} */
    public function limitesUtc(): array
    {
        return [
            $this->desde ? CarbonImmutable::createFromFormat('!Y-m-d', $this->desde, Zona::ZONA)->utc() : null,
            $this->hasta ? CarbonImmutable::createFromFormat('!Y-m-d', $this->hasta, Zona::ZONA)->addDay()->utc() : null,
        ];
    }

    /** Parámetros de consulta equivalentes (enlaces de descarga y paginación). @return array<string, string|int> */
    public function consulta(): array
    {
        return array_filter([
            'desde' => $this->desde, 'hasta' => $this->hasta, 'infraestructura' => $this->infraestructuraId, 'activo' => $this->activoId,
            'tipo_activo' => $this->tipoActivoId, 'tipo_mantenimiento' => $this->tipoMantenimiento, 'ejecucion' => $this->ejecucion,
            'persona' => $this->personaId, 'empresa' => $this->empresaId, 'proyecto' => $this->proyectoId,
        ], fn ($v) => $v !== null && $v !== '');
    }
}
