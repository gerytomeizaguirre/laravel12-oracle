<?php

namespace App\Support\Tendencias;

use App\Models\Operacion;
use Carbon\CarbonImmutable;

/**
 * M11.4: división del rango consultado en intervalos civiles (semana ISO de lunes a domingo, mes o trimestre) en la zona
 * de presentación (Operacion::ZONA). Las fechas civiles se tratan como texto Y-m-d, sin desplazamiento de zona horaria.
 * El rango anterior tiene el mismo número de intervalos y termina el día anterior al inicio del actual.
 */
final class Periodo
{
    public const GRANULARIDADES = ['semana' => 'Semanal', 'mes' => 'Mensual', 'trimestre' => 'Trimestral'];

    /** Máximo de intervalos por consulta (el rango anterior de comparación se consulta además). */
    public const MAXIMOS = ['semana' => 53, 'mes' => 24, 'trimestre' => 12];

    /** @var list<array{clave: string, etiqueta: string, inicio: string, fin: string}> */
    public readonly array $intervalos;

    /** @var list<array{clave: string, etiqueta: string, inicio: string, fin: string}> */
    public readonly array $anteriores;

    public function __construct(public readonly string $granularidad, string $desde, string $hasta)
    {
        $inicio = self::inicioDe($granularidad, CarbonImmutable::createFromFormat('!Y-m-d', $desde));
        $limite = CarbonImmutable::createFromFormat('!Y-m-d', $hasta);
        $intervalos = [];
        for ($i = $inicio; $i <= $limite; $i = self::siguiente($granularidad, $i)) {
            $intervalos[] = self::intervalo($granularidad, $i);
        }
        $anteriores = [];
        $i = $inicio;
        foreach ($intervalos as $_) {
            $i = self::anterior($granularidad, $i);
            array_unshift($anteriores, self::intervalo($granularidad, $i));
        }
        $this->intervalos = $intervalos;
        $this->anteriores = $anteriores;
    }

    /** Número de intervalos que produciría el rango (para validar antes de construir). */
    public static function contar(string $granularidad, string $desde, string $hasta): int
    {
        $inicio = self::inicioDe($granularidad, CarbonImmutable::createFromFormat('!Y-m-d', $desde));
        $limite = CarbonImmutable::createFromFormat('!Y-m-d', $hasta);
        $n = 0;
        for ($i = $inicio; $i <= $limite && $n <= 1000; $i = self::siguiente($granularidad, $i)) {
            $n++;
        }

        return $n;
    }

    public function desde(): string
    {
        return $this->intervalos[0]['inicio'];
    }

    public function hasta(): string
    {
        return $this->intervalos[array_key_last($this->intervalos)]['fin'];
    }

    public function desdeAnterior(): string
    {
        return $this->anteriores[0]['inicio'];
    }

    /** Límites UTC [inicio, fin) que cubren el rango anterior y el actual, para columnas de instante. */
    public function limitesUtc(): array
    {
        return [
            CarbonImmutable::createFromFormat('!Y-m-d', $this->desdeAnterior(), Operacion::ZONA)->utc()->toDateTimeString(),
            CarbonImmutable::createFromFormat('!Y-m-d', $this->hasta(), Operacion::ZONA)->addDay()->utc()->toDateTimeString(),
        ];
    }

    /** Clave del intervalo al que pertenece una fecha civil (actual o anterior), o null si queda fuera. */
    public function claveDe(string $fecha): ?string
    {
        if ($fecha < $this->desdeAnterior() || $fecha > $this->hasta()) {
            return null;
        }

        return self::intervalo($this->granularidad, self::inicioDe($this->granularidad, CarbonImmutable::createFromFormat('!Y-m-d', $fecha)))['clave'];
    }

    /** @return list<string> */
    public function clavesActuales(): array
    {
        return array_column($this->intervalos, 'clave');
    }

    /** @return list<string> */
    public function clavesAnteriores(): array
    {
        return array_column($this->anteriores, 'clave');
    }

    public function descripcion(): string
    {
        $f = fn (string $d) => CarbonImmutable::createFromFormat('!Y-m-d', $d)->format('d/m/Y');

        return self::GRANULARIDADES[$this->granularidad].', del '.$f($this->desde()).' al '.$f($this->hasta()).' ('.count($this->intervalos).' intervalos)';
    }

    public function descripcionAnterior(): string
    {
        $f = fn (string $d) => CarbonImmutable::createFromFormat('!Y-m-d', $d)->format('d/m/Y');

        return 'del '.$f($this->desdeAnterior()).' al '.$f($this->anteriores[array_key_last($this->anteriores)]['fin']);
    }

    public static function inicioDe(string $granularidad, CarbonImmutable $fecha): CarbonImmutable
    {
        return match ($granularidad) {
            'semana' => $fecha->startOfWeek(CarbonImmutable::MONDAY)->startOfDay(),
            'trimestre' => $fecha->firstOfQuarter()->startOfDay(),
            default => $fecha->startOfMonth()->startOfDay(),
        };
    }

    private static function siguiente(string $granularidad, CarbonImmutable $inicio): CarbonImmutable
    {
        return match ($granularidad) {
            'semana' => $inicio->addWeek(),
            'trimestre' => $inicio->addMonthsNoOverflow(3),
            default => $inicio->addMonthNoOverflow(),
        };
    }

    private static function anterior(string $granularidad, CarbonImmutable $inicio): CarbonImmutable
    {
        return match ($granularidad) {
            'semana' => $inicio->subWeek(),
            'trimestre' => $inicio->subMonthsNoOverflow(3),
            default => $inicio->subMonthNoOverflow(),
        };
    }

    /** @return array{clave: string, etiqueta: string, inicio: string, fin: string} */
    private static function intervalo(string $granularidad, CarbonImmutable $inicio): array
    {
        $fin = self::siguiente($granularidad, $inicio)->subDay();
        $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

        return match ($granularidad) {
            'semana' => ['clave' => sprintf('%d-S%02d', $inicio->isoWeekYear, $inicio->isoWeek),
                'etiqueta' => sprintf('Sem. %d · %d (%s–%s)', $inicio->isoWeek, $inicio->isoWeekYear, $inicio->format('d/m'), $fin->format('d/m')),
                'inicio' => $inicio->toDateString(), 'fin' => $fin->toDateString()],
            'trimestre' => ['clave' => sprintf('%d-T%d', $inicio->year, $inicio->quarter), 'etiqueta' => sprintf('T%d %d', $inicio->quarter, $inicio->year),
                'inicio' => $inicio->toDateString(), 'fin' => $fin->toDateString()],
            default => ['clave' => $inicio->format('Y-m'), 'etiqueta' => $meses[$inicio->month - 1].' '.$inicio->year,
                'inicio' => $inicio->toDateString(), 'fin' => $fin->toDateString()],
        };
    }
}
