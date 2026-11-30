<?php

namespace Tests\Unit\Qr;

use App\Support\Qr\CodificadorQr;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fase 5 (D-09): el codificador QR propio se contrasta con vectores publicados de la norma ISO/IEC 18004 (Reed-Solomon,
 * información de formato y de versión) y con un decodificador escrito aparte en esta prueba, que lee la matriz por su
 * cuenta (zonas de función, recorrido en zigzag, máscara, bloques y corrección de errores). La lectura con un
 * escáner físico queda como validación de la Fase 6.
 */
class CodificadorQrTest extends TestCase
{
    public function test_reed_solomon_coincide_con_el_ejemplo_publicado_hello_world_1m(): void
    {
        $datos = [32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17];
        $this->assertSame([196, 35, 39, 119, 235, 215, 231, 226, 93, 23],
            CodificadorQr::restoReedSolomon($datos, CodificadorQr::divisorReedSolomon(10)));
    }

    public function test_bits_de_formato_del_nivel_m_coinciden_con_la_tabla_de_la_norma(): void
    {
        $tabla = ['101010000010010', '101000100100101', '101111001111100', '101101101001011',
            '100010111111001', '100000011001110', '100111110010111', '100101010100000'];
        foreach ($tabla as $mascara => $bits) {
            $this->assertSame($bits, str_pad(decbin(CodificadorQr::bitsFormato($mascara)), 15, '0', STR_PAD_LEFT), "máscara {$mascara}");
        }
    }

    public function test_bits_de_version_coinciden_con_la_tabla_de_la_norma(): void
    {
        $tabla = [7 => '000111110010010100', 8 => '001000010110111100', 9 => '001001101010011001', 10 => '001010010011010011'];
        foreach ($tabla as $version => $bits) {
            $this->assertSame($bits, str_pad(decbin(CodificadorQr::bitsVersion($version)), 18, '0', STR_PAD_LEFT), "versión {$version}");
        }
    }

    public function test_capacidad_por_version_en_modo_byte_nivel_m(): void
    {
        $this->assertSame(1, CodificadorQr::versionPara(14));
        $this->assertSame(2, CodificadorQr::versionPara(15));
        $this->assertSame(9, CodificadorQr::versionPara(180));
        $this->assertSame(10, CodificadorQr::versionPara(181));
        $this->assertSame(10, CodificadorQr::versionPara(213));
        $this->expectException(InvalidArgumentException::class);
        CodificadorQr::versionPara(214);
    }

    /** @return array<string, array{string}> */
    public static function contenidos(): array
    {
        return [
            'v1' => ['SIGO'],
            'v3 (URL corta)' => ['https://sigo.test/q/'.str_repeat('A', 20)],
            'v5 (URL de SIGO)' => ['https://sigo.example.org/q/'.'Zb3_9-kQ'.str_repeat('x', 35)],
            'v7 (información de versión)' => [str_repeat('0123456789', 12)],
            'v8 (dos grupos de bloques)' => [str_repeat('abcdefghij', 15)],
            'v10 (longitud de 16 bits)' => [str_repeat('Ñ', 100).'1'],
        ];
    }

    #[DataProvider('contenidos')]
    public function test_un_decodificador_independiente_recupera_el_contenido(string $contenido): void
    {
        $qr = CodificadorQr::codificar($contenido);

        $this->assertSame($contenido, $this->decodificar($qr));
    }

    public function test_svg_es_estatico_y_escapa_el_titulo(): void
    {
        $svg = CodificadorQr::codificar('SIGO')->svg(4, '<script>alert(1)</script> & "x"');
        $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $svg);
        $this->assertStringNotContainsString('<script', $svg);
        $this->assertStringContainsString('&lt;script&gt;', $svg);
        $this->assertStringNotContainsString('SIGO', $svg); // El contenido va en los módulos, no como texto.
    }

    // ------------------------------------------------------------------ Decodificador de prueba (independiente)

    private const BLOQUES = [
        1 => [10, [16]], 2 => [16, [28]], 3 => [26, [44]], 4 => [18, [32, 32]], 5 => [24, [43, 43]],
        6 => [16, [27, 27, 27, 27]], 7 => [18, [31, 31, 31, 31]], 8 => [22, [38, 38, 39, 39]],
        9 => [22, [36, 36, 36, 37, 37]], 10 => [26, [43, 43, 43, 43, 44]],
    ];

    private function decodificar(CodificadorQr $qr): string
    {
        $n = $qr->tamano();
        $version = intdiv($n - 17, 4);
        $m = fn (int $x, int $y): int => $qr->oscuro($x, $y) ? 1 : 0;

        // Formato (primera copia, en el orden de la norma) y comprobación con la segunda copia.
        $posiciones = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
        $formato = 0;
        foreach ($posiciones as $i => [$x, $y]) {
            $formato |= $m($x, $y) << $i;
        }
        $segunda = 0;
        for ($i = 0; $i < 8; $i++) {
            $segunda |= $m($n - 1 - $i, 8) << $i;
        }
        for ($i = 8; $i < 15; $i++) {
            $segunda |= $m(8, $n - 15 + $i) << $i;
        }
        $this->assertSame($formato, $segunda, 'Las dos copias del formato deben coincidir.');
        $sinMascara = $formato ^ 0x5412;
        $this->assertSame(0, $sinMascara >> 13, 'Nivel de corrección M (00).');
        $mascara = ($sinMascara >> 10) & 7;
        $this->assertSame(1, $m(8, $n - 8), 'Módulo oscuro fijo.');

        // Zonas de función calculadas por separado.
        $funcion = array_fill(0, $n, array_fill(0, $n, false));
        $marcar = function (int $x0, int $y0, int $ancho, int $alto) use (&$funcion, $n): void {
            for ($y = max(0, $y0); $y < min($n, $y0 + $alto); $y++) {
                for ($x = max(0, $x0); $x < min($n, $x0 + $ancho); $x++) {
                    $funcion[$y][$x] = true;
                }
            }
        };
        $marcar(0, 0, 9, 9);
        $marcar($n - 8, 0, 8, 9);
        $marcar(0, $n - 8, 9, 8);
        $marcar(6, 0, 1, $n);
        $marcar(0, 6, $n, 1);
        if ($version >= 2) {
            $paso = [2 => 12, 3 => 16, 4 => 20, 5 => 24, 6 => 28];
            $centros = $version <= 6 ? [6, 6 + $paso[$version]] : [7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]][$version];
            $ultimo = end($centros);
            foreach ($centros as $cx) {
                foreach ($centros as $cy) {
                    $esquinaBuscador = ($cx === 6 && $cy === 6) || ($cx === 6 && $cy === $ultimo) || ($cx === $ultimo && $cy === 6);
                    if (! $esquinaBuscador) {
                        $marcar($cx - 2, $cy - 2, 5, 5);
                    }
                }
            }
        }
        if ($version >= 7) {
            $marcar($n - 11, 0, 3, 6);
            $marcar(0, $n - 11, 6, 3);
            $leida = 0;
            for ($i = 0; $i < 18; $i++) {
                $leida |= $m($n - 11 + $i % 3, intdiv($i, 3)) << $i;
            }
            $this->assertSame($version, $leida >> 12, 'Información de versión legible.');
        }

        // Recorrido en zigzag desde la esquina inferior derecha, saltando la columna de temporización.
        $bits = [];
        $columna = $n - 1;
        $subiendo = true;
        while ($columna > 0) {
            if ($columna === 6) {
                $columna--;
            }
            for ($k = 0; $k < $n; $k++) {
                $y = $subiendo ? $n - 1 - $k : $k;
                foreach ([$columna, $columna - 1] as $x) {
                    if ($funcion[$y][$x]) {
                        continue;
                    }
                    $invertir = match ($mascara) {
                        0 => ($y + $x) % 2 === 0, 1 => $y % 2 === 0, 2 => $x % 3 === 0, 3 => ($y + $x) % 3 === 0,
                        4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0, 5 => ($y * $x) % 2 + ($y * $x) % 3 === 0,
                        6 => ((($y * $x) % 2) + (($y * $x) % 3)) % 2 === 0, 7 => ((($y + $x) % 2) + (($y * $x) % 3)) % 2 === 0,
                    };
                    $bits[] = $m($x, $y) ^ ($invertir ? 1 : 0);
                }
            }
            $columna -= 2;
            $subiendo = ! $subiendo;
        }
        $codewords = [];
        for ($i = 0; $i + 8 <= count($bits); $i += 8) {
            $codewords[] = (int) bindec(implode('', array_slice($bits, $i, 8)));
        }

        // Desintercalado de bloques y verificación de la corrección de errores de cada uno.
        [$ec, $longitudes] = self::BLOQUES[$version];
        $bloques = array_fill(0, count($longitudes), []);
        $p = 0;
        for ($i = 0; $i < max($longitudes); $i++) {
            foreach ($longitudes as $b => $longitud) {
                if ($i < $longitud) {
                    $bloques[$b][] = $codewords[$p++];
                }
            }
        }
        $datos = [];
        foreach ($bloques as $b => $bloque) {
            $correccion = [];
            for ($i = 0; $i < $ec; $i++) {
                $correccion[] = $codewords[$p + $i * count($longitudes) + $b];
            }
            $this->assertSame(CodificadorQr::restoReedSolomon($bloque, CodificadorQr::divisorReedSolomon($ec)), $correccion, "Bloque {$b}");
            array_push($datos, ...$bloque);
        }

        // Modo byte, longitud (8 o 16 bits) y contenido.
        $flujo = implode('', array_map(fn (int $c) => str_pad(decbin($c), 8, '0', STR_PAD_LEFT), $datos));
        $this->assertSame('0100', substr($flujo, 0, 4));
        $bitsLongitud = $version < 10 ? 8 : 16;
        $longitud = (int) bindec(substr($flujo, 4, $bitsLongitud));
        $salida = '';
        for ($i = 0; $i < $longitud; $i++) {
            $salida .= chr((int) bindec(substr($flujo, 4 + $bitsLongitud + 8 * $i, 8)));
        }

        return $salida;
    }
}
