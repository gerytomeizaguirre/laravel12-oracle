<?php

namespace Tests\Unit\Presupuestos;

use App\Support\Presupuestos\Dinero;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** M10.1: aritmética monetaria exacta, sin float, con validación estricta del formato de entrada. */
class DineroTest extends TestCase
{
    public function test_importe_exacto_con_redondeo_half_up_a_dos_decimales(): void
    {
        $this->assertSame('0.30', Dinero::importe('3.000', '0.1000'));
        $this->assertSame('0.01', Dinero::importe('1.000', '0.0050'));
        $this->assertSame('0.00', Dinero::importe('1.000', '0.0049'));
        $this->assertSame('2.68', Dinero::importe('2.675', '1.0000'));
        $this->assertSame('1234567.90', Dinero::importe('3.000', '411522.6333'));
        // 0.1 + 0.2 en float no es 0.3; aquí la suma es exacta.
        $this->assertSame('0.30', Dinero::sumar(['0.10', '0.20']));
        $this->assertSame('800.00', Dinero::sumar(['500.00', '300.00']));
        $this->assertSame('0.00', Dinero::sumar([]));
    }

    public function test_normaliza_cantidades_y_precios_validos(): void
    {
        $this->assertSame('2.500', Dinero::cantidad('2.5'));
        $this->assertSame('0.001', Dinero::cantidad(' 0.001 '));
        $this->assertSame('7.000', Dinero::cantidad(7));
        $this->assertSame('0.0000', Dinero::precio('0'));
        $this->assertSame('99999999999.9999', Dinero::precio('99999999999.9999'));
    }

    /** @return array<string, array{mixed}> */
    public static function invalidos(): array
    {
        return [
            'vacío' => [''], 'espacios' => ['  '], 'negativo' => ['-1'], 'signo positivo' => ['+1'], 'NaN' => ['NaN'], 'INF' => ['INF'],
            'infinito' => ['Infinity'], 'exponente' => ['1e3'], 'coma decimal' => ['1,5'], 'miles' => ['1,000.00'], 'texto' => ['diez'],
            'hexadecimal' => ['0x10'], 'demasiados decimales' => ['1.00001'], 'fuera de rango' => ['999999999999'], 'float' => [1.5],
            'float NaN' => [NAN], 'float INF' => [INF], 'nulo' => [null], 'arreglo' => [['1']], 'punto final' => ['1.'], 'solo punto' => ['.5'],
        ];
    }

    #[DataProvider('invalidos')]
    public function test_rechaza_entradas_no_validas(mixed $valor): void
    {
        $this->assertNull(Dinero::cantidad($valor));
        $this->assertNull(Dinero::precio($valor));
    }

    public function test_cantidad_cero_no_es_valida_y_precio_cero_si(): void
    {
        $this->assertNull(Dinero::cantidad('0'));
        $this->assertNull(Dinero::cantidad('0.000'));
        $this->assertSame('0.0000', Dinero::precio('0.00'));
    }

    public function test_limites_y_formato(): void
    {
        $this->assertTrue(Dinero::excedeMaximo('10000000000000.00'));
        $this->assertFalse(Dinero::excedeMaximo(Dinero::MAXIMO));
        $this->assertSame('1,234,567.89', Dinero::formatear('1234567.89'));
        $this->assertSame('0.00', Dinero::formatear(null));
        $this->assertSame('150.0000', Dinero::formatear('150', 4));
        $this->assertSame('2.5', Dinero::formatearCantidad('2.500'));
        $this->assertSame('1,000', Dinero::formatearCantidad('1000.000'));
        // Negativos (ajuste por factura final): el signo no se agrupa con los miles.
        $this->assertSame('-100.00', Dinero::formatear('-100'));
        $this->assertSame('-1,234,567.89', Dinero::formatear('-1234567.89'));
        // Valores REAL que SQLite puede devolver para DECIMAL se normalizan a 2 decimales exactos.
        $this->assertSame('900.10', (string) Dinero::normalizar(900.1));
        $this->assertTrue(Dinero::iguales('800', 800.0));
    }
}
