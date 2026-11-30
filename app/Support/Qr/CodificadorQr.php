<?php

namespace App\Support\Qr;

use InvalidArgumentException;

/**
 * Fase 5 (D-09): codificador QR propio (ISO/IEC 18004), sin dependencias nuevas. Modo byte, corrección de errores M
 * (~15 %), versiones 1–10 (hasta 213 bytes: suficiente para la URL opaca de SIGO) y selección de la máscara con menor
 * penalización. Produce la matriz de módulos y un SVG estático; no ejecuta ni incrusta datos ajenos al contenido.
 */
final class CodificadorQr
{
    /** Versión => [codewords EC por bloque, [[bloques, codewords de datos por bloque], ...]] para el nivel M. */
    private const BLOQUES_M = [
        1 => [10, [[1, 16]]],
        2 => [16, [[1, 28]]],
        3 => [26, [[1, 44]]],
        4 => [18, [[2, 32]]],
        5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]],
        7 => [18, [[4, 31]]],
        8 => [22, [[2, 38], [2, 39]]],
        9 => [22, [[3, 36], [2, 37]]],
        10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALINEACION = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34],
        7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** Bits de formato del nivel M (00). */
    private const NIVEL_M = 0;

    private int $version;

    private int $tamano;

    /** @var array<int, array<int, bool>> [fila][columna] */
    private array $modulos = [];

    /** @var array<int, array<int, bool>> */
    private array $funcion = [];

    private int $mascara;

    private function __construct(string $contenido)
    {
        $this->version = self::versionPara(strlen($contenido));
        $this->tamano = $this->version * 4 + 17;
        $fila = array_fill(0, $this->tamano, false);
        $this->modulos = array_fill(0, $this->tamano, $fila);
        $this->funcion = array_fill(0, $this->tamano, $fila);

        $this->dibujarPatronesDeFuncion();
        $this->dibujarCodewords($this->codewordsConCorreccion($this->codewordsDeDatos($contenido)));
        $this->mascara = $this->elegirMascara();
        $this->aplicarMascara($this->mascara);
        $this->dibujarFormato($this->mascara);
    }

    public static function codificar(string $contenido): self
    {
        return new self($contenido);
    }

    /** Menor versión (1–10) con capacidad para los bytes indicados en nivel M. */
    public static function versionPara(int $bytes): int
    {
        foreach (self::BLOQUES_M as $version => [, $grupos]) {
            $datos = array_sum(array_map(fn (array $g) => $g[0] * $g[1], $grupos));
            $bitsLongitud = $version < 10 ? 8 : 16;
            if (4 + $bitsLongitud + 8 * $bytes <= 8 * $datos) {
                return $version;
            }
        }

        throw new InvalidArgumentException('El contenido supera la capacidad admitida para el código QR (213 bytes).');
    }

    public function version(): int
    {
        return $this->version;
    }

    public function tamano(): int
    {
        return $this->tamano;
    }

    public function mascara(): int
    {
        return $this->mascara;
    }

    public function oscuro(int $columna, int $fila): bool
    {
        return $this->modulos[$fila][$columna];
    }

    /** SVG con zona de silencio de 4 módulos. El título es texto escapado, nunca marcado. */
    public function svg(int $modulo = 6, string $titulo = 'Código QR'): string
    {
        $margen = 4;
        $lado = $this->tamano + 2 * $margen;
        $trazo = '';
        for ($y = 0; $y < $this->tamano; $y++) {
            for ($x = 0; $x < $this->tamano; $x++) {
                if ($this->modulos[$y][$x]) {
                    $trazo .= 'M'.($x + $margen).' '.($y + $margen).'h1v1h-1z';
                }
            }
        }
        $px = $lado * $modulo;
        $titulo = htmlspecialchars($titulo, ENT_QUOTES | ENT_XML1, 'UTF-8');

        return '<svg xmlns="http://www.w3.org/2000/svg" role="img" width="'.$px.'" height="'.$px.'" viewBox="0 0 '.$lado.' '.$lado.'"'
            .' shape-rendering="crispEdges"><title>'.$titulo.'</title><rect width="100%" height="100%" fill="#fff"/>'
            .'<path fill="#000" d="'.$trazo.'"/></svg>';
    }

    // ------------------------------------------------------------------ Codificación de datos

    /** @return list<int> */
    private function codewordsDeDatos(string $contenido): array
    {
        $capacidad = $this->capacidadDatos() * 8;
        $bits = [];
        $agregar = function (int $valor, int $longitud) use (&$bits): void {
            for ($i = $longitud - 1; $i >= 0; $i--) {
                $bits[] = ($valor >> $i) & 1;
            }
        };
        $agregar(0b0100, 4);
        $agregar(strlen($contenido), $this->version < 10 ? 8 : 16);
        foreach (unpack('C*', $contenido) ?: [] as $byte) {
            $agregar($byte, 8);
        }
        $agregar(0, min(4, $capacidad - count($bits)));
        $agregar(0, (8 - count($bits) % 8) % 8);
        $codewords = [];
        foreach (array_chunk($bits, 8) as $octeto) {
            $codewords[] = (int) bindec(implode('', $octeto));
        }
        for ($relleno = 0xEC; count($codewords) < $this->capacidadDatos(); $relleno ^= 0xEC ^ 0x11) {
            $codewords[] = $relleno;
        }

        return $codewords;
    }

    private function capacidadDatos(): int
    {
        return array_sum(array_map(fn (array $g) => $g[0] * $g[1], self::BLOQUES_M[$this->version][1]));
    }

    /**
     * Divide en bloques, añade Reed-Solomon a cada uno e intercala datos y corrección.
     *
     * @param  list<int>  $datos
     * @return list<int>
     */
    private function codewordsConCorreccion(array $datos): array
    {
        [$longitudEc, $grupos] = self::BLOQUES_M[$this->version];
        $divisor = self::divisorReedSolomon($longitudEc);
        $bloques = [];
        $correcciones = [];
        $posicion = 0;
        foreach ($grupos as [$cantidad, $longitud]) {
            for ($b = 0; $b < $cantidad; $b++) {
                $bloque = array_slice($datos, $posicion, $longitud);
                $posicion += $longitud;
                $bloques[] = $bloque;
                $correcciones[] = self::restoReedSolomon($bloque, $divisor);
            }
        }
        $resultado = [];
        $maximo = max(array_map('count', $bloques));
        for ($i = 0; $i < $maximo; $i++) {
            foreach ($bloques as $bloque) {
                if ($i < count($bloque)) {
                    $resultado[] = $bloque[$i];
                }
            }
        }
        for ($i = 0; $i < $longitudEc; $i++) {
            foreach ($correcciones as $correccion) {
                $resultado[] = $correccion[$i];
            }
        }

        return $resultado;
    }

    /** @return list<int> coeficientes del polinomio generador (sin el término principal) */
    public static function divisorReedSolomon(int $grado): array
    {
        $resultado = array_fill(0, $grado, 0);
        $resultado[$grado - 1] = 1;
        $raiz = 1;
        for ($i = 0; $i < $grado; $i++) {
            for ($j = 0; $j < $grado; $j++) {
                $resultado[$j] = self::multiplicar($resultado[$j], $raiz);
                if ($j + 1 < $grado) {
                    $resultado[$j] ^= $resultado[$j + 1];
                }
            }
            $raiz = self::multiplicar($raiz, 0x02);
        }

        return $resultado;
    }

    /**
     * @param  list<int>  $datos
     * @param  list<int>  $divisor
     * @return list<int>
     */
    public static function restoReedSolomon(array $datos, array $divisor): array
    {
        $resultado = array_fill(0, count($divisor), 0);
        foreach ($datos as $byte) {
            $factor = $byte ^ array_shift($resultado);
            $resultado[] = 0;
            foreach ($divisor as $i => $coeficiente) {
                $resultado[$i] ^= self::multiplicar($coeficiente, $factor);
            }
        }

        return $resultado;
    }

    /** Producto en GF(2^8) con el polinomio 0x11D. */
    private static function multiplicar(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z & 0xFF;
    }

    // ------------------------------------------------------------------ Matriz

    private function fijar(int $x, int $y, bool $oscuro): void
    {
        $this->modulos[$y][$x] = $oscuro;
        $this->funcion[$y][$x] = true;
    }

    private function dibujarPatronesDeFuncion(): void
    {
        for ($i = 0; $i < $this->tamano; $i++) {
            $this->fijar(6, $i, $i % 2 === 0);
            $this->fijar($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->tamano - 4, 3], [3, $this->tamano - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $this->tamano && $y >= 0 && $y < $this->tamano) {
                        $distancia = max(abs($dx), abs($dy));
                        $this->fijar($x, $y, $distancia !== 2 && $distancia !== 4);
                    }
                }
            }
        }
        $posiciones = self::ALINEACION[$this->version];
        $n = count($posiciones);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->fijar($posiciones[$i] + $dx, $posiciones[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->dibujarFormato(0); // Reserva; se reescribe con la máscara elegida.
        $this->dibujarVersion();
    }

    /** Bits de formato (nivel y máscara) con BCH(15,5) y máscara 0x5412, en sus dos copias, y el módulo oscuro fijo. */
    public static function bitsFormato(int $mascara): int
    {
        $datos = (self::NIVEL_M << 3) | $mascara;
        $resto = $datos;
        for ($i = 0; $i < 10; $i++) {
            $resto = ($resto << 1) ^ (($resto >> 9) * 0x537);
        }

        return (($datos << 10) | $resto) ^ 0x5412;
    }

    private function dibujarFormato(int $mascara): void
    {
        $bits = self::bitsFormato($mascara);
        $bit = fn (int $i): bool => (($bits >> $i) & 1) !== 0;
        for ($i = 0; $i <= 5; $i++) {
            $this->fijar(8, $i, $bit($i));
        }
        $this->fijar(8, 7, $bit(6));
        $this->fijar(8, 8, $bit(7));
        $this->fijar(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->fijar(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->fijar($this->tamano - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->fijar(8, $this->tamano - 15 + $i, $bit($i));
        }
        $this->fijar(8, $this->tamano - 8, true);
    }

    /** Información de versión (7 o superior) con BCH(18,6). */
    public static function bitsVersion(int $version): int
    {
        $resto = $version;
        for ($i = 0; $i < 12; $i++) {
            $resto = ($resto << 1) ^ (($resto >> 11) * 0x1F25);
        }

        return ($version << 12) | $resto;
    }

    private function dibujarVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $bits = self::bitsVersion($this->version);
        for ($i = 0; $i < 18; $i++) {
            $oscuro = (($bits >> $i) & 1) !== 0;
            $a = $this->tamano - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->fijar($a, $b, $oscuro);
            $this->fijar($b, $a, $oscuro);
        }
    }

    /** @param  list<int>  $codewords */
    private function dibujarCodewords(array $codewords): void
    {
        $total = count($codewords) * 8;
        $i = 0;
        for ($derecha = $this->tamano - 1; $derecha >= 1; $derecha -= 2) {
            if ($derecha === 6) {
                $derecha = 5;
            }
            for ($vertical = 0; $vertical < $this->tamano; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $derecha - $j;
                    $subiendo = (($derecha + 1) & 2) === 0;
                    $y = $subiendo ? $this->tamano - 1 - $vertical : $vertical;
                    if (! $this->funcion[$y][$x] && $i < $total) {
                        $this->modulos[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) !== 0;
                        $i++;
                    }
                }
            }
        }
    }

    private static function invierte(int $mascara, int $x, int $y): bool
    {
        return match ($mascara) {
            0 => ($x + $y) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($x + $y) % 3 === 0,
            4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
            5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
            6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
            7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
        };
    }

    private function aplicarMascara(int $mascara): void
    {
        for ($y = 0; $y < $this->tamano; $y++) {
            for ($x = 0; $x < $this->tamano; $x++) {
                if (! $this->funcion[$y][$x] && self::invierte($mascara, $x, $y)) {
                    $this->modulos[$y][$x] = ! $this->modulos[$y][$x];
                }
            }
        }
    }

    private function elegirMascara(): int
    {
        $mejor = 0;
        $menor = PHP_INT_MAX;
        for ($mascara = 0; $mascara < 8; $mascara++) {
            $this->aplicarMascara($mascara);
            $this->dibujarFormato($mascara);
            $penalizacion = $this->penalizacion();
            if ($penalizacion < $menor) {
                $menor = $penalizacion;
                $mejor = $mascara;
            }
            $this->aplicarMascara($mascara); // XOR: deshace la máscara.
        }

        return $mejor;
    }

    /** Reglas de penalización N1–N4 de la norma. */
    private function penalizacion(): int
    {
        $n = $this->tamano;
        $total = 0;
        $lineas = [];
        for ($i = 0; $i < $n; $i++) {
            $fila = [];
            $columna = [];
            for ($j = 0; $j < $n; $j++) {
                $fila[] = $this->modulos[$i][$j];
                $columna[] = $this->modulos[$j][$i];
            }
            $lineas[] = $fila;
            $lineas[] = $columna;
        }
        $patron = [true, false, true, true, true, false, true];
        foreach ($lineas as $linea) {
            $racha = 1;
            for ($j = 1; $j <= $n; $j++) {
                if ($j < $n && $linea[$j] === $linea[$j - 1]) {
                    $racha++;

                    continue;
                }
                if ($racha >= 5) {
                    $total += 3 + $racha - 5;
                }
                $racha = 1;
            }
            for ($j = 0; $j + 7 <= $n; $j++) {
                if (array_slice($linea, $j, 7) !== $patron) {
                    continue;
                }
                $antes = $j - 4 >= 0 && ! in_array(true, array_slice($linea, $j - 4, 4), true);
                $despues = $j + 11 <= $n && ! in_array(true, array_slice($linea, $j + 7, 4), true);
                $bordeAntes = $j - 4 < 0 && ! in_array(true, array_slice($linea, 0, $j), true);
                $bordeDespues = $j + 11 > $n && ! in_array(true, array_slice($linea, $j + 7), true);
                if ($antes || $despues || $bordeAntes || $bordeDespues) {
                    $total += 40;
                }
            }
        }
        $oscuros = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $oscuros += $this->modulos[$y][$x] ? 1 : 0;
                if ($x + 1 < $n && $y + 1 < $n) {
                    $color = $this->modulos[$y][$x];
                    if ($color === $this->modulos[$y][$x + 1] && $color === $this->modulos[$y + 1][$x] && $color === $this->modulos[$y + 1][$x + 1]) {
                        $total += 3;
                    }
                }
            }
        }
        $total += intdiv(abs($oscuros * 100 - 50 * $n * $n), 5 * $n * $n) * 10;

        return $total;
    }
}
