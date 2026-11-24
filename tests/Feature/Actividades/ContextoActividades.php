<?php

namespace Tests\Feature\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\User;

/**
 * Escenario común: área de Mantenimiento con su supervisora (Laura), un operador del área (Pedro)
 * y una operación en ejecución. Otro supervisor y otro operador pertenecen a un área distinta.
 */
trait ContextoActividades
{
    protected User $admin;

    protected User $laura;

    protected User $pedro;

    protected User $auditor;

    protected User $otroSupervisor;

    protected User $otroOperador;

    protected Area $area;

    protected Area $otraArea;

    protected Operacion $operacion;

    protected function prepararContexto(EstadoOperacion $estado = EstadoOperacion::EnEjecucion): void
    {
        $this->admin = User::factory()->administrador()->create(['name' => 'Carlos Mendoza']);
        $this->auditor = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        $this->area = Area::factory()->create(['codigo' => 'AREA-MNT', 'nombre' => 'Mantenimiento']);
        $this->otraArea = Area::factory()->create(['codigo' => 'AREA-LOG', 'nombre' => 'Logística']);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez']);
        $this->area->supervisores()->attach($this->laura->id);
        $this->otroSupervisor = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales']);
        $this->otraArea->supervisores()->attach($this->otroSupervisor->id);
        $this->pedro = User::factory()->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id, 'cargo' => 'Técnico']);
        $this->otroOperador = User::factory()->create(['name' => 'Marta Solís', 'area_id' => $this->otraArea->id]);
        $this->operacion = Operacion::factory()->en($this->area, $this->laura)->estado($estado)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
    }

    protected function actividad(EstadoActividad $estado = EstadoActividad::Pendiente, array $atributos = []): Actividad
    {
        return Actividad::factory()->en($this->operacion, $this->pedro)->estado($estado)->create($atributos);
    }

    /** @return array<string, mixed> */
    protected function datosActividad(array $cambios = []): array
    {
        return $cambios + [
            'operacion_id' => $this->operacion->id,
            'nombre' => 'Inspección termográfica de tableros',
            'descripcion' => 'Levantamiento termográfico de la sala eléctrica principal.',
            'responsable_id' => $this->pedro->id,
            'prioridad' => 'alta',
            'fecha_inicio' => '2026-12-05',
            'fecha_limite' => '2026-12-10',
        ];
    }
}
