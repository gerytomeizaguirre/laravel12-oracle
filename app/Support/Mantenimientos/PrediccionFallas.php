<?php

namespace App\Support\Mantenimientos;

use App\Enums\TipoMantenimiento;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;

/**
 * Invoca el script Python con el historial de correctivos del activo. Nunca bloquea la aplicación: ante cualquier
 * fallo (intérprete ausente, tiempo agotado, salida no válida) devuelve estado «servicio_no_disponible».
 */
class PrediccionFallas
{
    public const ESTADOS = ['suficiente', 'insuficiente', 'no_aplicable'];

    /** @return array<string, mixed> */
    public function predecir(Activo $activo): array
    {
        $fechas = Mantenimiento::query()->where('activo_id', $activo->id)->where('tipo', TipoMantenimiento::Correctivo->value)
            ->where('estado', 'finalizado')->whereNotNull('finalizado_at')->orderBy('finalizado_at')
            ->pluck('finalizado_at')->map(fn ($f) => CarbonImmutable::parse($f, 'UTC')->setTimezone(Operacion::ZONA)->toDateString())
            ->values()->all();

        try {
            // Directorio de trabajo explícito: heredar uno inaccesible (p. ej. al invocarse desde consola) impedía lanzar Python.
            $resultado = Process::path(base_path())->timeout((int) config('prediccion.timeout', 5))
                ->input(json_encode(['fechas' => $fechas]))
                ->run([(string) config('prediccion.python'), '-I', (string) config('prediccion.script')]);
            $datos = $resultado->successful() ? json_decode($resultado->output(), true) : null;
        } catch (\Throwable $e) {
            report($e);
            $datos = null;
        }
        if (! is_array($datos) || ! in_array($datos['estado'] ?? null, self::ESTADOS, true)) {
            return ['estado' => 'servicio_no_disponible', 'observaciones' => count($fechas),
                'detalle' => 'El servicio predictivo no está disponible en este momento. El resto del sistema funciona con normalidad.'];
        }

        return $datos + ['historial' => $fechas];
    }
}
