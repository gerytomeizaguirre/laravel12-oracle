<?php

namespace Tests\Unit;

use App\Enums\EstadoActividad as E;
use App\Enums\EstadoTarea as T;
use PHPUnit\Framework\TestCase;

class EstadoActividadTest extends TestCase
{
    public function test_transiciones_validas_de_actividad(): void
    {
        $this->assertSame([E::EnEjecucion, E::Cancelada], E::Pendiente->siguientes());
        $this->assertSame([E::Completada, E::Cancelada], E::EnEjecucion->siguientes());
        $this->assertSame([], E::Completada->siguientes());
        $this->assertSame([], E::Cancelada->siguientes());
    }

    public function test_transiciones_ilegales_de_actividad(): void
    {
        $this->assertFalse(E::Pendiente->puedePasarA(E::Completada));
        $this->assertFalse(E::EnEjecucion->puedePasarA(E::Pendiente));
        $this->assertFalse(E::Completada->puedePasarA(E::EnEjecucion));
        $this->assertFalse(E::Cancelada->puedePasarA(E::Pendiente));
    }

    public function test_solo_cancelar_exige_motivo_y_los_terminales_son_completada_y_cancelada(): void
    {
        $this->assertTrue(E::EnEjecucion->requiereMotivo(E::Cancelada));
        $this->assertFalse(E::EnEjecucion->requiereMotivo(E::Completada));
        $this->assertSame(['completada', 'cancelada'], array_column(array_values(array_filter(E::cases(), fn (E $e) => $e->terminal())), 'value'));
        $this->assertSame(['pendiente', 'en_ejecucion'], E::valoresNoTerminales());
    }

    public function test_reprogramar_exige_motivo_solo_en_ejecucion(): void
    {
        $this->assertTrue(E::EnEjecucion->reprogramarRequiereMotivo());
        $this->assertFalse(E::Pendiente->reprogramarRequiereMotivo());
    }

    public function test_tareas_pendiente_completada_o_cancelada(): void
    {
        $this->assertSame(['pendiente', 'completada', 'cancelada'], T::valores());
        $this->assertFalse(T::Pendiente->terminal());
        $this->assertTrue(T::Completada->terminal());
        $this->assertTrue(T::Cancelada->terminal());
    }
}
