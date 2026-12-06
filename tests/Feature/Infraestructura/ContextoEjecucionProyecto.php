<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Proyecto;
use App\Models\User;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;

/**
 * Etapa 3: deja la orden central de un proyecto lista para ejecutar tareas (actividad en ejecución, orden en ejecución
 * y autorización técnica aprobada sobre el alcance vigente). Atajo para pruebas cuyo objeto no es la autorización; el
 * flujo real (solicitud y decisión) se prueba por HTTP en TareasProyectoAutorizacionEtapa3Test y AutorizacionOrdenesTest.
 */
trait ContextoEjecucionProyecto
{
    use ConAutorizacionTecnica;

    protected function prepararEjecucion(Proyecto $proyecto, User $responsable, array $actividad = []): Actividad
    {
        $orden = $proyecto->operacion()->firstOrFail();
        $creada = Actividad::factory()->en($orden, $responsable)->create($actividad + [
            'estado' => EstadoActividad::EnEjecucion, 'fecha_inicio' => '2026-03-01', 'fecha_limite' => '2026-05-30',
        ]);
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();

        return $creada;
    }
}
