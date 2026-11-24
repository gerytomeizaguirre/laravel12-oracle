<?php

namespace Tests\Feature\Recursos;

use App\Enums\EstadoReserva;
use App\Models\Reserva;
use App\Queries\Recursos\OcupacionRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** Cálculo de ocupación simultánea por barrido (sin base de datos: reservas en memoria). */
class OcupacionRecursoTest extends TestCase
{
    private CarbonImmutable $ahora;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ahora = CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC');
    }

    private function t(string $hora, int $dia = 2): CarbonImmutable
    {
        return CarbonImmutable::parse(sprintf('2026-12-%02d %s:00', $dia, $hora), 'UTC');
    }

    /** @param list<array{0: string, 1: string, 2: int, 3?: EstadoReserva}> $filas */
    private function reservas(array $filas): Collection
    {
        return collect($filas)->map(fn (array $f, int $i) => (new Reserva)->forceFill([
            'id' => $i + 1, 'codigo' => 'R'.($i + 1), 'inicio' => $this->t($f[0]), 'fin' => $this->t($f[1]),
            'cantidad' => $f[2], 'estado' => $f[3] ?? EstadoReserva::Reservada,
        ]));
    }

    private function maxima(Collection $reservas, string $desde, string $hasta): int
    {
        return app(OcupacionRecurso::class)->maxima($reservas, $this->t($desde), $this->t($hasta), $this->ahora);
    }

    public function test_periodos_contiguos_no_se_suman(): void
    {
        $r = $this->reservas([['08:00', '10:00', 4], ['10:00', '12:00', 5]]);
        $this->assertSame(5, $this->maxima($r, '07:00', '13:00'));
        $this->assertSame(0, $this->maxima($r, '12:00', '13:00'));
        $this->assertSame(0, $this->maxima($r, '06:00', '08:00'));
    }

    public function test_maximo_simultaneo_y_no_suma_total(): void
    {
        // A [08,12) 4, B [10,14) 3, C [13,18) 5, D [11,11:30) 2 → máximo 9 (A+B+D a las 11:00).
        $r = $this->reservas([['08:00', '12:00', 4], ['10:00', '14:00', 3], ['13:00', '18:00', 5], ['11:00', '11:30', 2]]);
        $this->assertSame(9, $this->maxima($r, '00:00', '23:00'));
        $this->assertSame(8, $this->maxima($r, '12:00', '23:00')); // B + C entre 13:00 y 14:00.
        $this->assertSame(7, $this->maxima($r, '11:30', '12:00'));
        $this->assertSame(5, $this->maxima($r, '14:00', '23:00'));
    }

    public function test_el_periodo_consultado_recorta_las_reservas(): void
    {
        $r = $this->reservas([['08:00', '18:00', 6], ['17:00', '20:00', 3]]);
        $this->assertSame(6, $this->maxima($r, '09:00', '17:00'));
        $this->assertSame(9, $this->maxima($r, '09:00', '17:01'));
    }

    public function test_un_uso_vencido_ocupa_sin_limite_y_uno_vigente_hasta_su_fin(): void
    {
        $this->ahora = $this->t('09:00', 2);
        $vencido = $this->reservas([['06:00', '08:00', 2, EstadoReserva::EnUso]]);
        $this->assertSame(2, app(OcupacionRecurso::class)->maxima($vencido, $this->t('08:00', 20), $this->t('09:00', 20), $this->ahora));

        $vigente = $this->reservas([['08:00', '10:00', 2, EstadoReserva::EnUso]]);
        $this->assertSame(2, $this->maxima($vigente, '09:30', '11:00'));
        $this->assertSame(0, $this->maxima($vigente, '10:00', '11:00'));
    }
}
