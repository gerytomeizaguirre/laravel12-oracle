<?php

namespace Database\Seeders;

use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\EstadoTareaTrabajo;
use App\Models\InfraestructuraCritica;
use App\Models\ProyectoInfraestructura;
use App\Models\TareaTrabajo;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Proyectos de infraestructura de la demostración (dentro de una infraestructura existente), con sus tareas de personal
 * propio. Idempotente por nombre: si el proyecto ya existe no se modifica.
 */
trait CreaProyectosDemo
{
    /** @param  list<array{0: string, 1: int}>  $tareas  descripción y días desde hoy */
    protected function proyectoDemo(User $supervisor, string $nombre, string $modalidad, InfraestructuraCritica $infraestructura,
        array $tareas, User $responsable, CarbonImmutable $hoy, EstadoProyectoInfraestructura $estado = EstadoProyectoInfraestructura::EnEjecucion): ProyectoInfraestructura
    {
        $existente = ProyectoInfraestructura::query()->where('nombre', $nombre)->first();
        if ($existente !== null) {
            return $existente;
        }
        $proyecto = (new ProyectoInfraestructura)->forceFill([
            'nombre' => $nombre, 'descripcion' => 'Proyecto demostrativo: '.mb_strtolower($nombre).'.', 'modalidad' => $modalidad,
            'alcance' => ProyectoInfraestructura::EXISTENTE, 'infraestructura_id' => $infraestructura->id, 'supervisor_id' => $supervisor->id,
            'estado' => $estado, 'creado_por_id' => $supervisor->id,
        ]);
        $proyecto->save();
        $proyecto->forceFill(['codigo' => sprintf('PRY-%05d', $proyecto->id)])->save();
        foreach ($tareas as [$descripcion, $dias]) {
            (new TareaTrabajo)->forceFill(['proyecto_infraestructura_id' => $proyecto->id, 'descripcion' => $descripcion,
                'responsable_id' => $responsable->id, 'fecha_prevista' => $hoy->addDays($dias)->toDateString(), 'estado' => EstadoTareaTrabajo::Pendiente,
                'creado_por_id' => $supervisor->id, 'ejecutor' => 'propio'])->save();
        }

        return $proyecto;
    }
}
