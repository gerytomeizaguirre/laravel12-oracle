<?php

namespace App\Support\Reportes;

use App\Models\User;

/**
 * Definición única de un reporte M11.3. La vista previa, el PDF y el XLSX usan exactamente estos métodos (mismas filas,
 * mismo orden y mismos totales); ningún formato tiene una consulta propia. Cada implementación aplica primero el alcance
 * del usuario (scopes visiblePara) y después los filtros ya resueltos.
 */
abstract class DefinicionReporte
{
    /** Filtros admitidos por el sistema de reportes (lista permitida). */
    // Plan v4: filtros ampliados (activo, tipo de activo, tipo de mantenimiento, ejecución, persona, empresa y agrupación).
    // También proyecto (Gastos, Sueldos y Tiempo).
    public const FILTROS = ['infraestructura', 'estado', 'tipo', 'activo', 'tipo_activo', 'tipo_mantenimiento', 'ejecucion', 'persona', 'empresa', 'agrupacion', 'proyecto'];

    abstract public function clave(): string;

    abstract public function titulo(): string;

    abstract public function descripcion(): string;

    /** Autorización del reporte completo; se evalúa en cada solicitud (vista previa y cada exportación). */
    abstract public function autorizado(User $actor): bool;

    /** @return list<string> subconjunto de FILTROS */
    abstract public function filtros(): array;

    /**
     * Criterios temporales admitidos (el primero es el predeterminado). Cada uno explica qué columna filtra el período.
     * «aclaracion» (opcional) se imprime junto al período en la vista previa, el PDF y el XLSX.
     *
     * @return array<string, array{etiqueta: string, descripcion: string, aclaracion?: string}>
     */
    abstract public function fechas(): array;

    /** @return array<string, string> valor => etiqueta */
    public function estados(): array
    {
        return [];
    }

    /** @return array<string, string> valor => etiqueta */
    public function tipos(): array
    {
        return [];
    }

    /** @return list<Columna> columnas visibles para este usuario (las restringidas no se generan, ni ocultas) */
    abstract public function columnas(User $actor): array;

    /** Número de unidades del reporte (registros u órdenes) con el alcance y filtros indicados. */
    abstract public function contar(User $actor, FiltrosReporte $filtros): int;

    /**
     * Filas normalizadas en orden determinista. Cada fila es un arreglo clave de columna => valor escalar; la clave
     * opcional «_url» enlaza a la ficha autorizada en la vista previa y nunca se exporta.
     *
     * @return list<array<string, mixed>>
     */
    abstract public function filas(User $actor, FiltrosReporte $filtros, int $desde, int $cantidad): array;

    /**
     * Totales calculados sobre el conjunto completo (no sobre la página), en SQL o con las consultas originales.
     *
     * @return list<array{etiqueta: string, valor: int|string|null, tipo: string, moneda?: string}>
     */
    abstract public function totales(User $actor, FiltrosReporte $filtros): array;

    /**
     * E2.3C.2: true si el conteo, las filas y los totales de una misma solicitud (vista previa o exportación) deben
     * leerse bajo una sola fotografía (LecturaConsistente). El controlador materializa los datos dentro de ella y genera
     * HTML, PDF o XLSX después. Por omisión, false: los demás reportes conservan su comportamiento.
     */
    public function lecturaConsistente(): bool
    {
        return false;
    }

    /** @return list<string> notas de interpretación (se muestran en pantalla, PDF y XLSX) */
    public function notas(): array
    {
        return [];
    }

    /** Qué cuenta contar(): «registros» u «órdenes» (cuando una orden puede producir varias filas, una por moneda). */
    public function unidad(): string
    {
        return 'registros';
    }

    protected static function total(string $etiqueta, int|string|null $valor, string $tipo = 'entero', ?string $moneda = null): array
    {
        return array_filter(['etiqueta' => $etiqueta, 'valor' => $valor, 'tipo' => $tipo, 'moneda' => $moneda], fn ($v) => $v !== null)
            + ['valor' => null];
    }
}
