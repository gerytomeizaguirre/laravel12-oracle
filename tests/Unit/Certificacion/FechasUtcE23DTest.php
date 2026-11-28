<?php

namespace Tests\Unit\Certificacion;

use App\Casts\FechaCalendario;
use App\Models\Operacion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * E2.3D (P4) — reglas de fechas sin base de datos: fecha civil sin zona e instante mínimo de TIMESTAMP.
 * Lo que depende del motor (TIMESTAMP frente a DATETIME, zona de la sesión) se certifica en Percona (laboratorio).
 */
class FechasUtcE23DTest extends TestCase
{
    public function test_fecha_civil_no_se_desplaza_con_la_zona_por_defecto_del_proceso(): void
    {
        $cast = new FechaCalendario;
        $modelo = new class extends Model {};
        $original = date_default_timezone_get();
        try {
            foreach (['UTC', 'Pacific/Kiritimati', 'Pacific/Pago_Pago', Operacion::ZONA] as $zona) {
                date_default_timezone_set($zona);
                foreach (['2026-12-31', '2027-01-01', '2028-02-29', '1999-01-01'] as $dia) {
                    $this->assertSame($dia, $cast->get($modelo, 'fecha_inicio', $dia, [])->toDateString(), "{$dia} en {$zona}");
                    $this->assertSame($dia, $cast->set($modelo, 'fecha_inicio', $dia, []));
                }
                // Un instante con hora se guarda por su fecha local, sin convertirlo a UTC.
                $this->assertSame('2026-12-31', $cast->set($modelo, 'fecha_inicio', CarbonImmutable::create(2026, 12, 31, 23, 30, 0, Operacion::ZONA), []));
                // DATETIME heredado («Y-m-d H:i:s»): solo cuenta la parte de fecha.
                $this->assertSame('2027-01-01', $cast->get($modelo, 'fecha_inicio', '2027-01-01 00:00:00', [])->toDateString());
            }
        } finally {
            date_default_timezone_set($original);
        }
        $this->assertNull($cast->get($modelo, 'fecha_inicio', null, []));
    }

    public function test_fecha_civil_rechaza_formatos_con_hora_o_locales(): void
    {
        foreach (['31/12/2026', '2026-12-31T10:00', '2026-12-31 10:00:00', ''] as $valor) {
            try {
                (new FechaCalendario)->set(new class extends Model {}, 'fecha_inicio', $valor, []);
                $this->fail("Se aceptó {$valor}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_instante_minimo_de_timestamp_en_la_zona_de_presentacion(): void
    {
        $minimo = CarbonImmutable::parse(Operacion::INSTANTE_MINIMO_UTC, 'UTC');
        $local = fn (string $v) => CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $v, Operacion::ZONA)->utc();

        // Tegucigalpa es UTC-06:00 sin horario de verano: 18:00 local del 31/12/1969 es exactamente 1970-01-01 00:00 UTC.
        $this->assertSame('1970-01-01 00:00:00', $local('1969-12-31T18:00')->format('Y-m-d H:i:s'));
        $this->assertTrue($local('1969-12-31T18:00')->lessThan($minimo));
        $this->assertFalse($local('1969-12-31T18:01')->lessThan($minimo));
        // Medianoche local y cambio de año: el instante UTC cae al día siguiente.
        $this->assertSame('2027-01-01 05:30:00', $local('2026-12-31T23:30')->format('Y-m-d H:i:s'));
        $this->assertSame('2028-02-29 06:00:00', $local('2028-02-29T00:00')->format('Y-m-d H:i:s'));
        // Sin horario de verano: la diferencia es constante todo el año.
        foreach (['2027-03-14T02:30', '2027-07-01T12:00', '2027-11-07T01:30'] as $v) {
            $this->assertSame(6 * 3600, $local($v)->getTimestamp() - CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $v, 'UTC')->getTimestamp());
        }
    }
}
