<?php

namespace App\Support\Tendencias;

/**
 * M11.4: una serie temporal con su definición verificable.
 * - tipo «hecho»: eventos ocurridos en cada intervalo (fecha inmutable del hecho). Admite comparación con el rango anterior.
 * - tipo «planificada»: registros cuya fecha planificada vigente (reprogramable) cae en el intervalo. Sin comparación.
 * - tipo «estado_actual»: registros agrupados por su fecha y desglosados por el estado que tienen HOY (no el que tenían).
 * - tipo «importe»: importes de hechos económicos por moneda (texto decimal exacto); nunca se suman monedas.
 * Una serie no disponible no tiene valores: se muestra «No disponible» con su motivo, nunca ceros.
 */
final class Serie
{
    /**
     * @param  array<string, int>  $valores  clave de intervalo => conteo (rango actual)
     * @param  array<string, array<string, int>>  $desglose  estado_actual: etiqueta de estado => [clave => conteo]
     * @param  array<string, array<string, string>>  $importes  importe: moneda => [clave => importe exacto]
     */
    public function __construct(
        public readonly string $clave,
        public readonly string $etiqueta,
        public readonly string $tipo,
        public readonly string $definicion,
        public readonly string $fuente,
        public readonly string $fecha,
        public readonly array $valores = [],
        public readonly ?int $total = null,
        public readonly ?int $totalAnterior = null,
        public readonly array $desglose = [],
        public readonly array $importes = [],
        public readonly ?string $noDisponible = null,
        public readonly string $unidad = 'registros',
    ) {}

    public static function noDisponible(string $clave, string $etiqueta, string $tipo, string $definicion, string $fuente, string $fecha, string $motivo): self
    {
        return new self($clave, $etiqueta, $tipo, $definicion, $fuente, $fecha, noDisponible: $motivo);
    }

    public function disponible(): bool
    {
        return $this->noDisponible === null;
    }

    public function comparable(): bool
    {
        return $this->disponible() && $this->tipo === 'hecho';
    }

    /** @return array{texto: string, porcentaje: ?string, explicacion: string} */
    public function variacion(): array
    {
        return Variacion::de($this->comparable() ? $this->total : null, $this->comparable() ? $this->totalAnterior : null);
    }

    public function maximo(): int
    {
        return max([0, ...array_values($this->valores)]);
    }
}
