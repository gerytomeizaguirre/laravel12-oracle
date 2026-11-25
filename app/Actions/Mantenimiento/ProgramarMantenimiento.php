<?php

namespace App\Actions\Mantenimiento;

use App\Enums\Periodicidad;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * M6.2: recorre los planes activos por tiempo cuya próxima fecha cae dentro de la ventana de anticipación
 * (config mantenimiento.anticipacion_dias) y procesa sus ocurrencias, cada una en su propia transacción.
 * Un plan sin activo genera como máximo una orden por ocurrencia: nunca una por cada activo del proceso.
 * Se puede ejecutar varias veces o en paralelo sin duplicar órdenes (GenerarOcurrencia).
 */
class ProgramarMantenimiento
{
    public function __construct(private GenerarOcurrencia $generar) {}

    /**
     * @param  list<int>  $planes  limitar a estos planes (vacío: todos los elegibles)
     * @return array{lote: string, hoy: string, hasta: string, examinados: int, generadas: int, existentes: int, bloqueados: int, vencidas: int, errores: int}
     */
    public function ejecutar(?CarbonImmutable $hoy = null, array $planes = [], string $origen = 'programador'): array
    {
        $hoy = ($hoy ?? CarbonImmutable::now(Operacion::ZONA))->setTimezone(Operacion::ZONA)->startOfDay();
        $hasta = $hoy->addDays(max(0, (int) config('mantenimiento.anticipacion_dias', 14)));
        $maximo = max(1, (int) config('mantenimiento.maximo_por_plan', 31));
        $lote = (string) Str::uuid();
        $resumen = ['lote' => $lote, 'hoy' => $hoy->toDateString(), 'hasta' => $hasta->toDateString(),
            'examinados' => 0, 'generadas' => 0, 'existentes' => 0, 'bloqueados' => 0, 'vencidas' => 0, 'errores' => 0];

        $ids = PlanMantenimiento::query()->where('activo', true)->where('periodicidad', Periodicidad::Tiempo->value)
            ->whereNotNull('proxima_fecha')->whereDate('proxima_fecha', '<=', $hasta->toDateString())
            ->when($planes !== [], fn ($q) => $q->whereKey($planes))->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            $resumen['examinados']++;
            for ($i = 0; $i < $maximo; $i++) {
                $paso = $this->generar->ejecutar((int) $id, $hoy, $hasta, $lote, $origen);
                $clave = match ($paso['resultado']) {
                    'generada' => 'generadas',
                    'existente' => 'existentes',
                    'bloqueada' => 'bloqueados',
                    'vencida' => 'vencidas',
                    'fallida', 'conflicto' => 'errores',
                    default => null,
                };
                if ($clave !== null) {
                    $resumen[$clave]++;
                }
                if ($paso['resultado'] !== 'generada') {
                    break;
                }
            }
        }

        // Solo recuentos e identificador del lote: sin nombres, cuentas ni textos libres.
        Log::info('Programación preventiva ejecutada.', $resumen);

        return $resumen;
    }
}
