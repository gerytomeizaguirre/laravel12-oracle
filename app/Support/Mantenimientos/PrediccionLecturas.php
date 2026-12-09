<?php

namespace App\Support\Mantenimientos;

use App\Enums\EstadoLectura;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;

/**
 * Invoca el script Python de regresión lineal con las lecturas válidas de un medidor y su umbral. Nunca bloquea la
 * aplicación: ante cualquier fallo devuelve el estado «servicio_no_disponible».
 */
class PrediccionLecturas
{
    public const ESTADOS = ['riesgo', 'sin_riesgo', 'insuficiente', 'no_aplicable'];

    /** @return array<string, mixed> */
    /**
     * Plan v4: en medidores de uso se proyecta el valor equivalente continuo (no se reinicia al sustituir el medidor).
     * Con $limiteUso se proyecta cuándo el uso alcanzará el límite del plan (referencia + intervalo) en lugar del umbral.
     */
    public function evaluar(Medidor $medidor, int $horizonteDias = 180, ?float $limiteUso = null): array
    {
        $referencia = CarbonImmutable::create(2000, 1, 1, 0, 0, 0, 'UTC');
        $dia = fn ($instante) => round(CarbonImmutable::parse($instante, 'UTC')->diffInSeconds($referencia, true) / 86400, 4);
        $puntos = LecturaMedidor::query()->where('medidor_id', $medidor->id)
            ->whereIn('estado', [EstadoLectura::Valida->value, EstadoLectura::Corregida->value])->orderBy('medido_at')
            ->get(['valor', 'valor_equivalente', 'medido_at'])->map(fn ($l) => [$dia($l->medido_at), UsoMedidor::valorProyectable($medidor, $l)])->values()->all();
        $entrada = ['puntos' => $puntos, 'hoy' => $dia(now()), 'horizonte_dias' => $horizonteDias,
            'umbral_maximo' => $limiteUso ?? ($medidor->umbral_maximo === null ? null : (float) $medidor->umbral_maximo),
            'umbral_minimo' => $limiteUso !== null || $medidor->umbral_minimo === null ? null : (float) $medidor->umbral_minimo];
        try {
            $resultado = Process::path(base_path())->timeout((int) config('prediccion.timeout', 5))->input(json_encode($entrada))
                ->run([(string) config('prediccion.python'), '-I', base_path('scripts/prediccion/regresion_lecturas.py')]);
            $datos = $resultado->successful() ? json_decode($resultado->output(), true) : null;
        } catch (\Throwable $e) {
            report($e);
            $datos = null;
        }
        if (! is_array($datos) || ! in_array($datos['estado'] ?? null, self::ESTADOS, true)) {
            return ['estado' => 'servicio_no_disponible', 'observaciones' => count($puntos)];
        }
        if ($datos['estado'] === 'riesgo') {
            $datos['fecha_estimada'] = $referencia->addSeconds((int) round($datos['dia_estimado'] * 86400))->setTimezone(Zona::ZONA)->toDateString();
        }

        return $datos;
    }
}
