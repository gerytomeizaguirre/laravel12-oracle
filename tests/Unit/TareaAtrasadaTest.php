<?php

namespace Tests\Unit;

use App\Enums\EstadoTareaTrabajo;
use App\Models\TareaTrabajo;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Una tarea de hoy no está atrasada a ninguna hora del día en Honduras (la fecha se guarda sin zona). */
class TareaAtrasadaTest extends TestCase
{
    public function test_la_tarea_de_hoy_no_esta_atrasada_y_la_de_ayer_si(): void
    {
        foreach ([0, 9, 23] as $hora) {
            $this->travelTo(CarbonImmutable::create(2026, 12, 7, $hora, 30, 0, Zona::ZONA));
            $tarea = (new TareaTrabajo)->forceFill(['estado' => EstadoTareaTrabajo::Pendiente, 'fecha_prevista' => '2026-12-07']);
            $this->assertFalse($tarea->atrasada(), "a las {$hora}:30");
            $this->assertTrue($tarea->forceFill(['fecha_prevista' => '2026-12-06'])->atrasada(), "a las {$hora}:30");
            $this->assertFalse($tarea->forceFill(['estado' => EstadoTareaTrabajo::Completada])->atrasada());
        }
    }
}
