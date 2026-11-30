<?php

namespace App\Support\Medicion;

use App\Models\Operacion;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Fase 4: normalización exacta de valores medidos (sin float, con brick/math) y de instantes de medición.
 * - Uso acumulado: cero o positivo, hasta 12 enteros y 3 decimales.
 * - Condición: admite negativos (p. ej., temperaturas bajo cero).
 * Formato: dígitos con punto decimal; sin exponentes, separadores de miles ni comas.
 */
final class Medida
{
    private const POSITIVO = '/^\d{1,12}(\.\d{1,3})?$/';

    private const CON_SIGNO = '/^-?\d{1,12}(\.\d{1,3})?$/';

    public static function valor(mixed $valor, bool $admiteNegativo): ?string
    {
        $texto = is_string($valor) ? trim($valor) : (is_int($valor) ? (string) $valor : null);
        if ($texto === null || preg_match($admiteNegativo ? self::CON_SIGNO : self::POSITIVO, $texto) !== 1) {
            return null;
        }

        return (string) BigDecimal::of($texto)->toScale(3);
    }

    public static function comparar(string $a, string $b): int
    {
        return BigDecimal::of($a)->compareTo(BigDecimal::of($b));
    }

    public static function restar(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->minus(BigDecimal::of($b))->toScale(3);
    }

    public static function sumar(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus(BigDecimal::of($b))->toScale(3);
    }

    /** Hitos completos alcanzados: floor((uso − referencia) / intervalo), nunca negativo. */
    public static function hitos(string $uso, string $referencia, int $intervalo): int
    {
        $avance = BigDecimal::of($uso)->minus(BigDecimal::of($referencia));
        if ($avance->isNegativeOrZero() || $intervalo < 1) {
            return 0;
        }

        return $avance->dividedBy($intervalo, 0, RoundingMode::DOWN)->toInt();
    }

    /** Horas reales transcurridas entre dos instantes, con 3 decimales (redondeo hacia arriba: favorece al registro). */
    public static function horasEntre(CarbonImmutable $desde, CarbonImmutable $hasta): string
    {
        return (string) BigDecimal::of((int) $desde->diffInSeconds($hasta, true))->dividedBy(3600, 3, RoundingMode::UP);
    }

    /** Instante local «AAAA-MM-DDTHH:MM» (zona de presentación) a UTC; null si no es válido. */
    public static function instante(?string $local): ?CarbonImmutable
    {
        if ($local === null || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $local) !== 1) {
            return null;
        }
        $instante = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $local, Operacion::ZONA);

        return $instante === false || $instante->format('Y-m-d\TH:i') !== $local ? null : $instante->utc();
    }

    public static function mostrar(?string $valor, int $decimales): string
    {
        if ($valor === null) {
            return '—';
        }

        return number_format((float) (string) BigDecimal::of($valor)->toScale($decimales, RoundingMode::HALF_UP), $decimales, ',', '.');
    }
}
