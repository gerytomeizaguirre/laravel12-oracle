<?php

namespace Tests\Unit\Mantenimiento;

use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Support\Mantenimiento\CalendarioPreventivo;
use Carbon\CarbonImmutable;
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

    public function test_serie_desde_el_inicio_y_proxima_tras_la_ultima_resuelta(): void
    {
        $calendario = new CalendarioPreventivo;
        $mensual = $this->plan(['tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses', 'fecha_inicio' => '2027-01-28']);
        $siguiente = fn (PlanMantenimiento $plan, string $fecha) => $calendario->siguienteDespuesDe($plan, CarbonImmutable::parse($fecha, Operacion::ZONA))->toDateString();
        // Siempre inicio + k·N: tras febrero (28) sigue marzo 28, sin deriva.
        $this->assertSame('2027-03-28', $siguiente($mensual, '2027-02-28'));
        $this->assertSame('2027-01-28', $siguiente($mensual, '2026-12-01'));
        $this->assertSame('2028-02-28', $siguiente($mensual, '2028-01-28'));
        $this->assertSame('2027-02-28', $siguiente($mensual, '2027-02-27'));
        $quincenal = $this->plan(['tiempo_intervalo' => 2, 'tiempo_unidad' => 'semanas', 'fecha_inicio' => '2027-01-04']);
        $this->assertSame('2027-03-01', $siguiente($quincenal, '2027-02-20'));
        $diario = $this->plan(['tiempo_intervalo' => 10, 'tiempo_unidad' => 'dias', 'fecha_inicio' => '2027-01-01']);
        $this->assertSame('2027-12-27', $siguiente($diario, '2027-12-26'));
        $anual = $this->plan(['tiempo_intervalo' => 2, 'tiempo_unidad' => 'anios', 'fecha_inicio' => '2027-06-15']);
        $this->assertSame('2031-06-15', $siguiente($anual, '2029-06-15'));

        $this->assertSame('2027-01-28', $calendario->proximaFecha($mensual)->toDateString());
        $this->assertSame('2027-04-28', $calendario->proximaFecha($mensual, CarbonImmutable::parse('2027-03-28'))->toDateString());
        // Una fecha resuelta fuera de la serie (tras editar el plan) lleva a la siguiente de la nueva serie.
        $this->assertSame('2027-04-28', $calendario->proximaFecha($mensual, CarbonImmutable::parse('2027-04-02'))->toDateString());
    }

    public function test_casos_no_admitidos_o_pendientes(): void
    {
        $calendario = new CalendarioPreventivo;
        $this->assertNotNull($calendario->impedimento($this->plan(['periodicidad' => 'bajo_demanda'])));
        // Fase 4 (D-08): la forma por uso y combinada es admisible; el medidor y la referencia aprobada los exige VigenciaPlan.
        $this->assertNull($calendario->impedimento($this->plan(['periodicidad' => 'uso', 'uso_intervalo' => 500, 'uso_unidad' => 'horas_funcionamiento'])));
        $this->assertNotNull($calendario->impedimento($this->plan(['periodicidad' => 'uso', 'uso_unidad' => 'horas_funcionamiento'])));
        $this->assertNull($calendario->impedimento($this->plan(['periodicidad' => 'tiempo_y_uso', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses',
            'uso_intervalo' => 500, 'uso_unidad' => 'horas_funcionamiento', 'combinacion' => 'lo_que_ocurra_primero'])));
        $this->assertNotNull($calendario->impedimento($this->plan(['periodicidad' => 'tiempo_y_uso', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses',
            'uso_intervalo' => 500, 'uso_unidad' => 'horas_funcionamiento'])));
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
