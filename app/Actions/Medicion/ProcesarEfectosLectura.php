<?php

namespace App\Actions\Medicion;

use App\Actions\Mantenimientos\GestionAvisosRiesgo;
use App\Enums\EstadoLectura;
use App\Enums\TipoVariableMedicion;
use App\Models\LecturaMedidor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Efectos de una lectura VÁLIDA, una sola vez (marca condicional `efectos_at`) y después del commit que la validó:
 * - condición: evaluación de la regla del medidor y alerta interna (EvaluarCondicion), en la misma transacción que la marca;
 * Un fallo aquí nunca revierte la lectura ya confirmada: queda registrado y el programador vuelve a evaluar los planes
 * por uso y las lecturas sin efectos procesados.
 */
class ProcesarEfectosLectura
{
    public function __construct(
        private EvaluarCondicion $condicion,
    ) {}

    public function despuesDelCommit(LecturaMedidor $lectura): void
    {
        if ($lectura->estado !== EstadoLectura::Valida) {
            return;
        }
        $id = $lectura->id;
        DB::afterCommit(fn () => $this->ejecutar($id));
    }

    public function ejecutar(int $lecturaId, string $origen = 'lectura'): void
    {
        try {
            $lectura = DB::transaction(function () use ($lecturaId) {
                $marcada = LecturaMedidor::query()->whereKey($lecturaId)->where('estado', EstadoLectura::Valida->value)
                    ->whereNull('efectos_at')->update(['efectos_at' => now()]);
                if ($marcada !== 1) {
                    return null;
                }
                $lectura = LecturaMedidor::query()->with('medidor.variable')->findOrFail($lecturaId);
                if ($lectura->medidor->variable->tipo === TipoVariableMedicion::Condicion) {
                    $this->condicion->evaluar($lectura);
                }

                return $lectura;
            });
        } catch (Throwable $error) {
            Log::warning('Lecturas: no se pudieron procesar los efectos de una lectura.', ['lectura_id' => $lecturaId, 'error' => class_basename($error)]);

            return;
        }
        // Plan v4: el mantenimiento predictivo reacciona en el momento: con cada lectura válida se reevalúa la tendencia
        // del medidor (umbral) y el límite de uso de sus planes. Un fallo aquí nunca revierte la lectura.
        if ($lectura === null) {
            return;
        }
        try {
            $avisos = app(GestionAvisosRiesgo::class);
            $medidor = $lectura->medidor;
            if ($medidor->umbral_maximo !== null || $medidor->umbral_minimo !== null) {
                $avisos->evaluar($medidor);
            }
            $avisos->evaluarUso($medidor);
        } catch (Throwable $error) {
            Log::warning('Predicción: no se pudo reevaluar el riesgo tras la lectura.', ['lectura_id' => $lecturaId, 'error' => class_basename($error)]);
        }
    }

    /** Red de seguridad del programador: lecturas válidas cuyos efectos no llegaron a procesarse. */
    public function pendientes(int $limite = 500): int
    {
        $ids = LecturaMedidor::query()->where('estado', EstadoLectura::Valida->value)->whereNull('efectos_at')
            ->where('updated_at', '<=', now()->subMinutes(5))->orderBy('id')->limit($limite)->pluck('id');
        foreach ($ids as $id) {
            $this->ejecutar((int) $id, 'programador');
        }

        return $ids->count();
    }
}
