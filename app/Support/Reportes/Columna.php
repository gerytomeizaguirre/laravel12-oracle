<?php

namespace App\Support\Reportes;

/**
 * Columna de un reporte M11.3. El tipo decide cómo se presenta y cómo se escribe en cada formato:
 * - texto / codigo: cadena (en XLSX siempre celda de texto: nunca fórmula ni número; conserva ceros iniciales);
 * - fecha: fecha civil «Y-m-d» (sin zona; no se desplaza); fecha_hora: «Y-m-d H:i» ya en America/Tegucigalpa;
 * - entero: int; porcentaje: texto decimal exacto («45.50»); moneda: texto decimal exacto de 2 decimales (Dinero);
 * - cantidad: texto decimal exacto de hasta 3 decimales (inventario; «12.5»).
 */
final readonly class Columna
{
    public const TIPOS = ['texto', 'codigo', 'fecha', 'fecha_hora', 'entero', 'porcentaje', 'moneda', 'cantidad'];

    public function __construct(
        public string $clave,
        public string $etiqueta,
        public string $tipo = 'texto',
        public float $ancho = 18,
    ) {
        if (! in_array($tipo, self::TIPOS, true)) {
            throw new \InvalidArgumentException("Tipo de columna no admitido: {$tipo}");
        }
    }

    public function numerica(): bool
    {
        return in_array($this->tipo, ['entero', 'porcentaje', 'moneda', 'cantidad'], true);
    }
}
