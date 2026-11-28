<?php

namespace App\Support\Reportes;

use App\Models\Operacion;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Contenido común de una exportación: encabezado (sistema, reporte, generación, alcance, filtros), columnas, filas, totales y
 * notas. Lo construye el controlador una sola vez y lo consumen el generador PDF y el XLSX: ambos reciben las mismas filas.
 */
final class DocumentoReporte
{
    public const SISTEMA = 'SIGO · Sistema Integral de Gestión de Operaciones';

    /** @var list<array<string, mixed>> */
    public array $filas = [];

    /**
     * @param  list<Columna>  $columnas
     * @param  list<array>  $totales
     * @param  list<string>  $filtros
     * @param  list<string>  $notas
     */
    public function __construct(
        public readonly DefinicionReporte $reporte,
        public readonly array $columnas,
        public readonly array $totales,
        public readonly array $filtros,
        public readonly array $notas,
        public readonly string $alcance,
        public readonly CarbonImmutable $generado,
    ) {}

    public static function crear(DefinicionReporte $reporte, User $actor, FiltrosReporte $filtros): self
    {
        return new self($reporte, $reporte->columnas($actor), $reporte->totales($actor, $filtros), $filtros->descripcion($reporte),
            $reporte->notas(), CatalogoReportes::alcance($actor), CarbonImmutable::now(Operacion::ZONA));
    }

    /**
     * Carga por lotes las unidades contadas antes de exportar, con la misma definición que la vista previa. Si entre lotes
     * cambian los datos, el documento indica su fecha de generación; no se presenta como una fotografía transaccional,
     * salvo en los reportes con lecturaConsistente(), cuyo controlador carga totales y filas en una sola fotografía.
     */
    public function cargar(User $actor, FiltrosReporte $filtros, int $unidades, int $lote = 500): self
    {
        for ($desde = 0; $desde < $unidades; $desde += $lote) {
            $filas = $this->reporte->filas($actor, $filtros, $desde, min($lote, $unidades - $desde));
            if ($filas === []) {
                break;
            }
            array_push($this->filas, ...array_map(fn (array $f) => array_diff_key($f, ['_url' => true]), $filas));
        }

        return $this;
    }

    public function generadoTexto(): string
    {
        return $this->generado->format('d/m/Y H:i').' (America/Tegucigalpa)';
    }

    /** Nombre controlado por el servidor: solo la clave del catálogo y la fecha de generación. */
    public function nombreArchivo(string $formato): string
    {
        return 'SIGO_'.$this->reporte->clave().'_'.$this->generado->format('Y-m-d').'.'.$formato;
    }
}
