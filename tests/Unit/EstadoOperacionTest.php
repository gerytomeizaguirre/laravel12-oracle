<?php

namespace Tests\Unit;

use App\Enums\EstadoOperacion as E;
use App\Enums\Prioridad;
use PHPUnit\Framework\TestCase;

class EstadoOperacionTest extends TestCase
{
    public function test_transiciones_permitidas_segun_la_arquitectura(): void
    {
        $esperado = [
            'borrador' => ['planificada', 'cancelada'],
            'planificada' => ['en_ejecucion', 'cancelada'],
            'en_ejecucion' => ['en_revision', 'cancelada'],
            'en_revision' => ['finalizada', 'en_ejecucion', 'cancelada'],
            'finalizada' => [],
            'cancelada' => [],
        ];
        foreach (E::cases() as $estado) {
            $this->assertSame($esperado[$estado->value], array_column($estado->siguientes(), 'value'), $estado->value);
        }
    }

    public function test_transiciones_ilegales_se_rechazan(): void
    {
        $this->assertFalse(E::Borrador->puedePasarA(E::EnEjecucion));
        $this->assertFalse(E::Borrador->puedePasarA(E::Finalizada));
        $this->assertFalse(E::Planificada->puedePasarA(E::Borrador));
        $this->assertFalse(E::EnEjecucion->puedePasarA(E::Finalizada));
        $this->assertFalse(E::Finalizada->puedePasarA(E::EnEjecucion));
        $this->assertFalse(E::Cancelada->puedePasarA(E::Borrador));
        $this->assertFalse(E::Planificada->puedePasarA(E::Planificada));
    }

    public function test_motivo_obligatorio_al_cancelar_y_al_devolver_a_ejecucion(): void
    {
        foreach ([E::Borrador, E::Planificada, E::EnEjecucion, E::EnRevision] as $origen) {
            $this->assertTrue($origen->requiereMotivo(E::Cancelada));
        }
        $this->assertTrue(E::EnRevision->requiereMotivo(E::EnEjecucion));
        $this->assertFalse(E::Planificada->requiereMotivo(E::EnEjecucion));
        $this->assertFalse(E::EnRevision->requiereMotivo(E::Finalizada));
        $this->assertSame('Devolver a ejecución', E::EnRevision->accionHacia(E::EnEjecucion));
        $this->assertSame('Iniciar ejecución', E::Planificada->accionHacia(E::EnEjecucion));
    }

    public function test_reprogramar_exige_motivo_solo_con_el_trabajo_iniciado(): void
    {
        $this->assertSame(
            ['en_ejecucion', 'en_revision'],
            array_column(array_values(array_filter(E::cases(), fn (E $e) => $e->reprogramarRequiereMotivo())), 'value')
        );
    }

    public function test_terminales_y_prioridades(): void
    {
        $this->assertSame(['borrador', 'planificada', 'en_ejecucion', 'en_revision'], E::valoresNoTerminales());
        $this->assertTrue(E::Finalizada->terminal());
        $this->assertTrue(E::Cancelada->terminal());
        $this->assertSame(['baja', 'media', 'alta', 'critica'], Prioridad::valores());
        $this->assertSame('Crítica', Prioridad::Critica->etiqueta());
        $this->assertLessThan(Prioridad::Alta->peso(), Prioridad::Critica->peso());
    }
}
