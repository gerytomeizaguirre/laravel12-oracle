<?php

namespace App\Queries\Contabilidad;

use App\Models\Activo;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Plan v4: panel de costos por día, semana o mes (fichas de proyecto e infraestructura y Contabilidad). Lee agrupación y
 * fechas de la consulta (lista permitida y rango acotado), calcula la serie y, si se pide, el desglose por activo.
 */
class PanelCostos
{
    public const AGRUPACIONES = ['dia' => 'Día', 'semana' => 'Semana', 'mes' => 'Mes'];

    /** Máximo de períodos por agrupación (evita series enormes por una URL manipulada). */
    private const LIMITE_DIAS = ['dia' => 92, 'semana' => 730, 'mes' => 3660];

    public function __construct(private CostosOperacion $costos) {}

    /**
     * Agrupación y período desde la consulta. Por defecto, el mes en curso.
     *
     * @return array{agrupacion: string, desde: string, hasta: string}
     */
    public static function periodo(Request $request, string $agrupacionDefecto): array
    {
        $agrupacion = array_key_exists((string) $request->query('agrupacion'), self::AGRUPACIONES) ? (string) $request->query('agrupacion') : $agrupacionDefecto;
        $hoy = CarbonImmutable::now(Zona::ZONA);
        $fecha = fn ($valor) => is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) && checkdate((int) substr($valor, 5, 2), (int) substr($valor, 8, 2), (int) substr($valor, 0, 4))
            ? CarbonImmutable::createFromFormat('!Y-m-d', $valor, Zona::ZONA) : null;
        $desde = $fecha($request->query('desde')) ?? $hoy->startOfMonth();
        $hasta = $fecha($request->query('hasta')) ?? $hoy->endOfMonth()->startOfDay();
        if ($hasta->lt($desde)) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        // Un período largo no se recorta: se pasa a la agrupación más pequeña que lo abarque completo (día → semana → mes).
        // Solo si ni por mes cabe (más de 10 años) se acorta el inicio.
        foreach (array_keys(self::AGRUPACIONES) as $mayor) {
            if ($desde->diffInDays($hasta) <= self::LIMITE_DIAS[$agrupacion]) {
                break;
            }
            if (self::LIMITE_DIAS[$mayor] > self::LIMITE_DIAS[$agrupacion]) {
                $agrupacion = $mayor;
            }
        }
        if ($desde->diffInDays($hasta) > self::LIMITE_DIAS[$agrupacion]) {
            $desde = $hasta->subDays(self::LIMITE_DIAS[$agrupacion]);
        }

        return ['agrupacion' => $agrupacion, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()];
    }

    /** Aviso cuando la agrupación pedida no alcanza para el período elegido y se usó una mayor (null si no cambió). */
    public static function avisoAgrupacion(Request $request, array $periodo): ?string
    {
        $pedida = (string) $request->query('agrupacion');
        if (! array_key_exists($pedida, self::AGRUPACIONES) || $pedida === $periodo['agrupacion']) {
            return null;
        }

        return 'La agrupación por '.mb_strtolower(self::AGRUPACIONES[$pedida]).' admite hasta '.(self::LIMITE_DIAS[$pedida] + 1)
            .' días; para mostrar el período completo se agrupó por '
            .mb_strtolower(self::AGRUPACIONES[$periodo['agrupacion']]).'.';
    }

    /**
     * @return array{agrupacion: string, desde: string, hasta: string, periodos: list<array<string, mixed>>, resumen: array<string, int|float>,
     *     maximo: int, porActivo: list<array{activo: ?Activo, conceptos: array<string, int|float>}>}
     */
    public function construir(User $actor, FiltrosCosto $base, Request $request, string $agrupacionDefecto, bool $porActivo = false): array
    {
        $p = self::periodo($request, $agrupacionDefecto);
        $lineas = $this->costos->lineas($actor, $base->con(['desde' => $p['desde'], 'hasta' => $p['hasta']]));
        $periodos = CostosOperacion::porPeriodo($lineas, $p['agrupacion'], $p['desde'], $p['hasta']);
        $activos = [];
        if ($porActivo) {
            $grupos = CostosOperacion::agrupar($lineas, 'activo_id');
            $modelos = Activo::query()->whereIn('id', $grupos->keys())->with('tipo:id,nombre')->get(['id', 'codigo', 'nombre', 'tipo_activo_id'])->keyBy('id');
            foreach ($grupos as $id => $g) {
                $activos[] = ['activo' => $modelos[$id] ?? null, 'conceptos' => $g['conceptos']];
            }
        }

        return $p + ['periodos' => $periodos, 'resumen' => CostosOperacion::resumen($lineas),
            'maximo' => max([1, ...array_column($periodos, 'operativo')]), 'porActivo' => $activos];
    }
}
