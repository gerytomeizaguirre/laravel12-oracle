<?php

namespace Tests\Unit\Mantenimiento;

use App\Models\PlanMantenimiento;
use App\Support\Mantenimiento\CalendarioPreventivo;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** M6.1: periodicidades admitidas, casos pendientes de D-08 y fechas sobre el calendario real (sin base de datos). */
class CalendarioPreventivoTest extends TestCase
{
    private function plan(array $atributos): PlanMantenimiento
    {
        return (new PlanMantenimiento)->forceFill($atributos + ['periodicidad' => 'tiempo', 'fecha_inicio' => '2027-01-15']);
    }

    #[DataProvider('fechas')]
    public function test_fechas_previstas_por_unidad(int $n, string $unidad, string $inicio, array $esperadas): void
    {
        $plan = $this->plan(['tiempo_intervalo' => $n, 'tiempo_unidad' => $unidad, 'fecha_inicio' => $inicio]);
        $calendario = new CalendarioPreventivo;
        $this->assertNull($calendario->impedimento($plan));
        $this->assertSame($esperadas, array_map(fn ($f) => $f->toDateString(), $calendario->fechasPrevistas($plan)));
    }

    public static function fechas(): array
    {
        return [
            'días' => [10, 'dias', '2027-02-25', ['2027-02-25', '2027-03-07', '2027-03-17', '2027-03-27']],
            'semanas' => [2, 'semanas', '2027-12-20', ['2027-12-20', '2028-01-03', '2028-01-17', '2028-01-31']],
            'meses sin deriva' => [1, 'meses', '2027-01-28', ['2027-01-28', '2027-02-28', '2027-03-28', '2027-04-28']],
            'trimestres' => [3, 'meses', '2027-11-15', ['2027-11-15', '2028-02-15', '2028-05-15', '2028-08-15']],
            'años' => [1, 'anios', '2027-02-28', ['2027-02-28', '2028-02-28', '2029-02-28', '2030-02-28']],
        ];
    }

    public function test_casos_no_admitidos_o_pendientes(): void
    {
        $calendario = new CalendarioPreventivo;
        $this->assertNotNull($calendario->impedimento($this->plan(['periodicidad' => 'bajo_demanda'])));
        $this->assertStringContainsString('horómetro', $calendario->impedimento($this->plan(['periodicidad' => 'uso', 'uso_intervalo' => 500, 'uso_unidad' => 'horas_funcionamiento'])));
        $this->assertNotNull($calendario->impedimento($this->plan(['periodicidad' => 'tiempo_y_uso', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses',
            'uso_intervalo' => 500, 'uso_unidad' => 'horas_funcionamiento', 'combinacion' => 'lo_que_ocurra_primero'])));
        $this->assertNotNull($calendario->impedimento($this->plan(['tiempo_intervalo' => null, 'tiempo_unidad' => 'meses'])));
        foreach (['meses', 'anios'] as $unidad) {
            $plan = $this->plan(['tiempo_intervalo' => 1, 'tiempo_unidad' => $unidad, 'fecha_inicio' => '2027-01-31']);
            $this->assertStringContainsString('D-08', $calendario->impedimento($plan));
            $this->assertSame([], $calendario->fechasPrevistas($plan));
        }
        // Días y semanas no dependen del día del mes.
        $this->assertNull($calendario->impedimento($this->plan(['tiempo_intervalo' => 30, 'tiempo_unidad' => 'dias', 'fecha_inicio' => '2027-01-31'])));
        // Próxima fecha: solo por tiempo.
        $this->assertSame('2027-01-15', $calendario->proximaFecha($this->plan(['tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses']))->toDateString());
        $this->assertNull($calendario->proximaFecha($this->plan(['periodicidad' => 'uso'])));
    }
}
