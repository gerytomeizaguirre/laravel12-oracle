<?php

namespace App\Support\Tendencias;

use App\Models\User;
use App\Queries\Tendencias\TendenciasActividades;
use App\Queries\Tendencias\TendenciasEconomicas;
use App\Queries\Tendencias\TendenciasMantenimiento;
use App\Queries\Tendencias\TendenciasOperaciones;
use App\Queries\Tendencias\TendenciasProyectos;
use App\Queries\Tendencias\TendenciasReservas;
use App\Queries\Tendencias\TendenciasTickets;

/** M11.4: catálogo fijo de grupos de tendencias (T1–T7). La autorización se evalúa en cada solicitud. */
final class CatalogoTendencias
{
    public const GRUPOS = [
        'operaciones' => TendenciasOperaciones::class,
        'actividades' => TendenciasActividades::class,
        'tickets' => TendenciasTickets::class,
        'mantenimiento' => TendenciasMantenimiento::class,
        'proyectos' => TendenciasProyectos::class,
        'reservas' => TendenciasReservas::class,
        'economico' => TendenciasEconomicas::class,
    ];

    public function obtener(string $clave): ?GrupoTendencias
    {
        return isset(self::GRUPOS[$clave]) ? app(self::GRUPOS[$clave]) : null;
    }

    /** @return array<string, GrupoTendencias> */
    public function disponiblesPara(User $actor): array
    {
        $disponibles = [];
        foreach (self::GRUPOS as $clave => $clase) {
            $grupo = app($clase);
            if ($grupo->autorizado($actor)) {
                $disponibles[$clave] = $grupo;
            }
        }

        return $disponibles;
    }
}
