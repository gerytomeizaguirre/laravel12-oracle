<?php

namespace App\Actions\Medicion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\TipoVariableMedicion;
use App\Models\Activo;
use App\Models\Medidor;
use App\Models\PlanMantenimiento;
use App\Models\User;
use App\Models\VariableMedicion;
use App\Support\Medicion\Medida;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.1: alta, edición y retiro de medidores de un activo (Administrador o Supervisor del proceso).
 * - Un activo puede tener o no cada variable; a lo sumo un medidor vigente por variable.
 * - La variable y la instalación son permanentes; los umbrales solo existen en medidores de condición.
 * - Retirar no borra: conserva lecturas e historial. No se retira un medidor de un plan activo; un cambio de equipo
 *   de medición en uso se registra como sustitución (SustituirMedidor).
 */
class GuardarMedidor
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function crear(User $actor, Activo $activo, array $datos): Medidor
    {
        return DB::transaction(function () use ($actor, $activo, $datos) {
            $activo = Activo::query()->lockForUpdate()->findOrFail($activo->id);
            Gate::forUser($actor)->authorize('crearEn', [Medidor::class, $activo]);
            $variable = VariableMedicion::query()->find((int) ($datos['variable_medicion_id'] ?? 0));
            if (! $variable || ! $variable->activo) {
                throw ValidationException::withMessages(['variable_medicion_id' => 'Elige una variable activa del catálogo de medición.']);
            }
            if (Medidor::query()->where('activo_id', $activo->id)->where('variable_medicion_id', $variable->id)->where('activo', true)->exists()) {
                throw ValidationException::withMessages(['variable_medicion_id' => 'El activo ya tiene un medidor vigente de esa variable. Si cambió el equipo de medición, registra una sustitución.']);
            }
            $instalado = Medida::instante($datos['instalado_at'] ?? null);
            if ($instalado === null || $instalado->greaterThan(CarbonImmutable::now()->addMinute())) {
                throw ValidationException::withMessages(['instalado_at' => 'Indica la fecha y hora de instalación (no futura).']);
            }
            [$minimo, $maximo] = $this->umbrales($variable, $datos);
            $medidor = (new Medidor)->forceFill([
                'activo_id' => $activo->id, 'variable_medicion_id' => $variable->id, 'nombre' => trim((string) $datos['nombre']),
                'activo' => true, 'instalado_at' => $instalado, 'umbral_minimo' => $minimo, 'umbral_maximo' => $maximo, 'creado_por_id' => $actor->id,
            ]);
            $medidor->save();
            $this->auditoria->registrarMedicion('medidor.creado', 'medidor', $medidor->id, $actor,
                ['activo_id', 'variable_medicion_id', 'nombre', 'instalado_at', ...($minimo !== null ? ['umbral_minimo'] : []), ...($maximo !== null ? ['umbral_maximo'] : [])], [
                    'activo_id' => $activo->id, 'variable_medicion_id' => $variable->id, 'instalado_at' => $instalado->format('Y-m-d H:i:s'),
                    'umbral_minimo' => $minimo, 'umbral_maximo' => $maximo,
                ]);

            return $medidor;
        });
    }

    public function actualizar(User $actor, Medidor $medidor, array $datos): Medidor
    {
        return DB::transaction(function () use ($actor, $medidor, $datos) {
            $medidor = Medidor::query()->with('variable')->lockForUpdate()->findOrFail($medidor->id);
            Gate::forUser($actor)->authorize('update', $medidor);
            if (! $medidor->activo) {
                throw ValidationException::withMessages(['nombre' => 'El medidor está retirado: se conserva sin cambios.']);
            }
            [$minimo, $maximo] = $this->umbrales($medidor->variable, $datos);
            $antes = ['umbral_minimo' => $medidor->umbral_minimo !== null ? (string) $medidor->umbral_minimo : null,
                'umbral_maximo' => $medidor->umbral_maximo !== null ? (string) $medidor->umbral_maximo : null];
            $medidor->forceFill(['nombre' => trim((string) $datos['nombre']), 'umbral_minimo' => $minimo, 'umbral_maximo' => $maximo]);
            $cambios = array_keys($medidor->getDirty());
            if ($cambios === []) {
                return $medidor;
            }
            $medidor->save();
            $valores = [];
            foreach (['umbral_minimo' => $minimo, 'umbral_maximo' => $maximo] as $campo => $valor) {
                if ($antes[$campo] !== $valor) {
                    $valores[$campo] = ['antes' => $antes[$campo], 'despues' => $valor];
                }
            }
            $this->auditoria->registrarMedicion('medidor.actualizado', 'medidor', $medidor->id, $actor, $cambios, $valores);

            return $medidor;
        });
    }

    public function retirar(User $actor, Medidor $medidor): Medidor
    {
        return DB::transaction(function () use ($actor, $medidor) {
            $medidor = Medidor::query()->lockForUpdate()->findOrFail($medidor->id);
            Gate::forUser($actor)->authorize('update', $medidor);
            if (PlanMantenimiento::query()->where('medidor_id', $medidor->id)->where('activo', true)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['medidor' => 'Un plan activo usa este medidor: desactiva el plan o registra la sustitución del medidor.']);
            }
            $afectadas = Medidor::query()->whereKey($medidor->id)->where('activo', true)
                ->update(['activo' => false, 'retirado_at' => now(), 'retirado_por_id' => $actor->id, 'updated_at' => now()]);
            if ($afectadas !== 1) {
                throw ValidationException::withMessages(['medidor' => 'El medidor ya estaba retirado.']);
            }
            $this->auditoria->registrarMedicion('medidor.retirado', 'medidor', $medidor->id, $actor, ['activo'], ['activo' => ['antes' => true, 'despues' => false]]);

            return $medidor->refresh();
        });
    }

    /** @return array{0: ?string, 1: ?string} */
    private function umbrales(VariableMedicion $variable, array $datos): array
    {
        $texto = fn (string $campo) => isset($datos[$campo]) && trim((string) $datos[$campo]) !== '' ? trim((string) $datos[$campo]) : null;
        if ($variable->tipo !== TipoVariableMedicion::Condicion) {
            if ($texto('umbral_minimo') !== null || $texto('umbral_maximo') !== null) {
                throw ValidationException::withMessages(['umbral_maximo' => 'Los umbrales solo se configuran en medidores de condición.']);
            }

            return [null, null];
        }
        $minimo = $texto('umbral_minimo') === null ? null : Medida::valor($texto('umbral_minimo'), true);
        $maximo = $texto('umbral_maximo') === null ? null : Medida::valor($texto('umbral_maximo'), true);
        if (($texto('umbral_minimo') !== null && $minimo === null) || ($texto('umbral_maximo') !== null && $maximo === null)) {
            throw ValidationException::withMessages(['umbral_maximo' => 'Indica umbrales numéricos con hasta 3 decimales (punto decimal).']);
        }
        if ($minimo !== null && $maximo !== null && Medida::comparar($minimo, $maximo) >= 0) {
            throw ValidationException::withMessages(['umbral_maximo' => 'El umbral máximo debe ser mayor que el mínimo.']);
        }

        return [$minimo, $maximo];
    }
}
