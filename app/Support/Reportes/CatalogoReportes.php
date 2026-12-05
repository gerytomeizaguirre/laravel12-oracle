<?php

namespace App\Support\Reportes;

use App\Enums\Rol;
use App\Models\User;
use App\Queries\Reportes\ReporteActividades;
use App\Queries\Reportes\ReporteCompras;
use App\Queries\Reportes\ReporteConfiabilidad;
use App\Queries\Reportes\ReporteEconomico;
use App\Queries\Reportes\ReporteInventario;
use App\Queries\Reportes\ReporteMantenimiento;
use App\Queries\Reportes\ReporteOperaciones;
use App\Queries\Reportes\ReporteProyectos;
use App\Queries\Reportes\ReporteReservas;
use App\Queries\Reportes\ReporteSatisfaccion;
use App\Queries\Reportes\ReporteSla;
use App\Queries\Reportes\ReporteSlaMantenimientos;
use App\Queries\Reportes\ReporteTickets;
use App\Queries\Reportes\ReporteTiempo;

/**
 * Lista permitida de reportes M11.3: el navegador solo envía la clave; nunca un nombre de clase, tabla ni columna.
 * Límites de generación síncrona (sin colas): vista previa paginada; PDF y XLSX con topes distintos por su coste.
 */
class CatalogoReportes
{
    public const POR_PAGINA = 25;

    /**
     * Medido con dompdf en tablas de 100 filas: 500 filas ≈ 2,6 s y 146 MB de pico; 1000 filas ≈ 7,2 s y 246 MB.
     * Se fija en 500 para no depender de un memory_limit alto; el XLSX es la vía para volúmenes mayores.
     */
    public const LIMITE_PDF = 500;

    public const LIMITE_XLSX = 10000;

    /** Rango máximo del período (días civiles, ambos extremos incluidos). */
    public const MAX_DIAS = 366;

    private const REPORTES = [
        'operaciones' => ReporteOperaciones::class,
        'actividades' => ReporteActividades::class,
        'mantenimiento' => ReporteMantenimiento::class,
        'tickets' => ReporteTickets::class,
        'proyectos' => ReporteProyectos::class,
        'reservas' => ReporteReservas::class,
        'economico' => ReporteEconomico::class,
        'inventario' => ReporteInventario::class,
        'compras' => ReporteCompras::class,
        'tiempo' => ReporteTiempo::class,
        'confiabilidad' => ReporteConfiabilidad::class,
        'sla' => ReporteSla::class,
        'satisfaccion' => ReporteSatisfaccion::class,
        'sla_mantenimientos' => ReporteSlaMantenimientos::class,
    ];

    public function obtener(string $clave): ?DefinicionReporte
    {
        $clase = self::REPORTES[$clave] ?? null;

        return $clase === null ? null : app($clase);
    }

    /** @return array<string, DefinicionReporte> solo los reportes que este usuario puede generar ahora */
    public function disponiblesPara(User $actor): array
    {
        $disponibles = [];
        foreach (array_keys(self::REPORTES) as $clave) {
            $reporte = $this->obtener($clave);
            if ($reporte->autorizado($actor)) {
                $disponibles[$clave] = $reporte;
            }
        }

        return $disponibles;
    }

    public static function limite(string $formato): int
    {
        return $formato === 'pdf' ? self::LIMITE_PDF : self::LIMITE_XLSX;
    }

    /** Alcance que la consulta aplica a este usuario (texto informativo; la restricción real está en los scopes). */
    public static function alcance(User $actor): string
    {
        return match ($actor->rolDefinido()) {
            Rol::Administrador => 'Administrador: todas las áreas y procesos.',
            Rol::Auditor => 'Auditor: consulta de los procesos asignados explícitamente, sin modificar registros.',
            Rol::Supervisor => 'Supervisor: áreas a tu cargo y procesos asignados explícitamente.',
            Rol::Operador => 'Operador: registros vinculados a tu trabajo asignado, sin información económica.',
            default => 'Sin alcance.',
        };
    }
}
