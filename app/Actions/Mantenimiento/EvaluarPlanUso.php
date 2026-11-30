<?php

namespace App\Actions\Mantenimiento;

use App\Enums\EstadoCicloMantenimiento;
use App\Enums\EstadoLectura;
use App\Enums\EstadoOcurrencia;
use App\Enums\Periodicidad;
use App\Models\CicloMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Support\Mantenimiento\CalendarioPreventivo;
use App\Support\Medicion\Medida;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Fase 4 (D-08 §3.1): evalúa los hitos del ciclo abierto de un plan por uso.
 *
 * - Referencia: lectura inicial aprobada (ciclo 1) o lectura de la última intervención conforme. Nunca cero.
 * - Hito k del uso: referencia + k·N, con la última lectura VÁLIDA del medidor del plan (uso equivalente, continuo
 *   aunque el medidor se haya sustituido).
 * - «Lo que ocurra primero»: el hito k vence también por fecha, base del ciclo + (k − 1)·T, con la misma ventana de
 *   anticipación que la serie por fechas. El criterio que llegue primero genera la orden; el segundo encuentra la misma
 *   clave (`ciclo:c{n}:h{k}`) y no genera otra.
 * - «Independientes»: aquí solo el criterio de uso (`uso:c{n}:h{k}`); el de tiempo sigue la serie por fechas.
 * - Sin trabajo retroactivo: si una lectura ya superó un hito siguiente, los hitos intermedios quedan «vencidos» sin
 *   orden; un hito por fecha ya pasada también. Crear una orden NO reinicia el ciclo: solo la intervención conforme.
 * Cada hito se procesa en su propia transacción (GenerarOcurrencia::generarHito); se puede repetir sin duplicar.
 */
class EvaluarPlanUso
{
    public function __construct(
        private GenerarOcurrencia $generar,
        private CalendarioPreventivo $calendario,
    ) {}

    /** @return array<string, int> recuentos por resultado */
    public function ejecutar(int $planId, ?CarbonImmutable $hoy = null, ?string $lote = null, string $origen = 'programador'): array
    {
        $hoy = ($hoy ?? CarbonImmutable::now(Operacion::ZONA))->setTimezone(Operacion::ZONA)->startOfDay();
        $lote ??= (string) Str::uuid();
        $resumen = [];
        foreach ($this->hitos($planId, $hoy) as $hito) {
            $paso = $this->generar->generarHito($planId, $hito, $lote, $origen);
            $resumen[$paso['resultado']] = ($resumen[$paso['resultado']] ?? 0) + 1;
            if (in_array($paso['resultado'], ['inactivo', 'sin_pendientes'], true)) {
                break;
            }
        }

        return $resumen;
    }

    /**
     * Hitos alcanzados y aún no resueltos del ciclo abierto (consulta; la generación revalida con filas bloqueadas).
     *
     * @return list<array{clave: string, ciclo_id: int, hito: int, fecha: string, alcanzado: string, umbral: ?string, lectura_id: ?int, vencida: bool}>
     */
    public function hitos(int $planId, CarbonImmutable $hoy): array
    {
        $plan = PlanMantenimiento::query()->find($planId);
        if (! $plan || ! $plan->activo || ! $plan->periodicidad?->usaUso() || $plan->medidor_id === null || ! $plan->uso_intervalo) {
            return [];
        }
        $ciclo = CicloMantenimiento::query()->where('abierto_plan_id', $plan->id)->first();
        if (! $ciclo || $ciclo->estado !== EstadoCicloMantenimiento::Abierto || $ciclo->referencia_equivalente === null) {
            return [];
        }
        $porCiclos = $this->calendario->porCiclos($plan);
        $combinado = $porCiclos && $plan->periodicidad === Periodicidad::TiempoYUso;
        $prefijo = $porCiclos && $combinado ? 'ciclo' : 'uso';
        $n = (int) $plan->uso_intervalo;
        $referencia = (string) $ciclo->referencia_equivalente;

        $ultima = LecturaMedidor::query()->where('medidor_id', $plan->medidor_id)->where('estado', EstadoLectura::Valida->value)
            ->orderByDesc('medido_at')->orderByDesc('id')->first();
        $kUso = $ultima && $ultima->valor_equivalente !== null ? Medida::hitos((string) $ultima->valor_equivalente, $referencia, $n) : 0;
        $hasta = $hoy->addDays(max(0, (int) config('mantenimiento.anticipacion_dias', 14)));
        $base = $combinado && $ciclo->fecha_base ? CarbonImmutable::parse($ciclo->fecha_base->format('Y-m-d'), Operacion::ZONA) : null;

        $existentes = OcurrenciaMantenimiento::query()->where('ciclo_mantenimiento_id', $ciclo->id)->get(['hito', 'estado', 'operacion_id'])
            ->keyBy('hito');
        $maximo = max(1, (int) config('mantenimiento.maximo_por_plan', 31));
        $hitos = [];
        for ($k = 1; count($hitos) < $maximo; $k++) {
            $fechaTiempo = $base ? $this->calendario->fechaHito($plan, $base, $k) : null;
            $porUso = $kUso >= $k;
            $porTiempo = $fechaTiempo !== null && $fechaTiempo->lte($hasta);
            if (! $porUso && ! $porTiempo) {
                break;
            }
            $previa = $existentes->get($k);
            if ($previa && ($previa->estado->resuelta() || $previa->operacion_id !== null || $previa->estado === EstadoOcurrencia::Vencida)) {
                continue;
            }
            $superado = $kUso > $k;
            $alcanzado = $porUso ? 'uso' : 'tiempo';
            $fecha = $porUso ? $hoy : $fechaTiempo;
            if ($porTiempo && $fechaTiempo->lt($fecha)) {
                // El tiempo venció antes que el uso: la fecha del hito es la del criterio de tiempo.
                [$alcanzado, $fecha] = ['tiempo', $fechaTiempo];
            }
            $vencida = $superado || $fecha->lt($hoy);
            $hitos[] = [
                'clave' => "{$prefijo}:c{$ciclo->numero}:h{$k}", 'ciclo_id' => $ciclo->id, 'hito' => $k, 'fecha' => $fecha->toDateString(),
                'alcanzado' => $alcanzado, 'umbral' => Medida::sumar($referencia, (string) ($k * $n)),
                'lectura_id' => $porUso ? $ultima?->id : null, 'vencida' => $vencida,
            ];
        }

        return $hitos;
    }

    /**
     * Próximo hito pendiente, solo para consulta: uso objetivo, uso actual y fecha por tiempo (combinada).
     *
     * @return array{ciclo: ?CicloMantenimiento, objetivo: ?string, actual: ?string, fecha: ?CarbonImmutable, hito: ?int}
     */
    public function proximo(PlanMantenimiento $plan): array
    {
        $vacio = ['ciclo' => null, 'objetivo' => null, 'actual' => null, 'fecha' => null, 'hito' => null];
        $ciclo = $plan->id ? CicloMantenimiento::query()->where('abierto_plan_id', $plan->id)->first() : null;
        if (! $ciclo || $ciclo->referencia_equivalente === null || ! $plan->uso_intervalo) {
            return ['ciclo' => $ciclo] + $vacio;
        }
        $hecho = (int) OcurrenciaMantenimiento::query()->where('ciclo_mantenimiento_id', $ciclo->id)->max('hito');
        $k = $hecho + 1;
        $ultima = $plan->medidor_id ? LecturaMedidor::query()->where('medidor_id', $plan->medidor_id)->where('estado', EstadoLectura::Valida->value)
            ->orderByDesc('medido_at')->orderByDesc('id')->first() : null;
        $fecha = $this->calendario->porCiclos($plan) && $plan->periodicidad === Periodicidad::TiempoYUso && $ciclo->fecha_base
            ? $this->calendario->fechaHito($plan, CarbonImmutable::parse($ciclo->fecha_base->format('Y-m-d'), Operacion::ZONA), $k) : null;

        return ['ciclo' => $ciclo, 'objetivo' => Medida::sumar((string) $ciclo->referencia_equivalente, (string) ($k * (int) $plan->uso_intervalo)),
            'actual' => $ultima?->valor_equivalente !== null ? (string) $ultima->valor_equivalente : null, 'fecha' => $fecha, 'hito' => $k];
    }
}
