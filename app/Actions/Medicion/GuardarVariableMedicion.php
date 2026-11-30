<?php

namespace App\Actions\Medicion;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\TipoVariableMedicion;
use App\Models\User;
use App\Models\VariableMedicion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.2: catálogo cerrado de variables y unidades, administrado por el Administrador. El código es permanente;
 * una variable en uso (medidores, planes o plantillas) no cambia de unidad ni de tipo: se desactiva y se crea otra.
 * Nunca se elimina.
 */
class GuardarVariableMedicion
{
    public function __construct(private RegistrarAuditoria $auditoria) {}

    public function ejecutar(User $actor, array $datos, ?VariableMedicion $actual = null): VariableMedicion
    {
        try {
            return DB::transaction(function () use ($actor, $datos, $actual) {
                if ($actual) {
                    $actual = VariableMedicion::query()->lockForUpdate()->findOrFail($actual->id);
                    Gate::forUser($actor)->authorize('update', $actual);
                } else {
                    Gate::forUser($actor)->authorize('create', VariableMedicion::class);
                }
                $variable = $actual ?? new VariableMedicion;
                $antes = $variable->getAttributes();
                if ($actual && $actual->enUso() && ($datos['unidad'] !== $actual->unidad || $datos['tipo'] !== $actual->tipo->value)) {
                    throw ValidationException::withMessages(['unidad' => 'La variable ya se usa en medidores, planes o plantillas: su unidad y su tipo no cambian de significado. Desactívala y crea una variable nueva.']);
                }
                $variable->forceFill([
                    'nombre' => $datos['nombre'], 'unidad' => $datos['unidad'], 'tipo' => TipoVariableMedicion::from($datos['tipo']),
                    'decimales' => (int) $datos['decimales'], 'descripcion' => $datos['descripcion'] ?? null,
                ]);
                if (! $actual) {
                    $variable->forceFill(['codigo' => $datos['codigo'], 'activo' => true, 'creado_por_id' => $actor->id]);
                }
                $cambios = array_keys($variable->getDirty());
                $variable->save();
                if ($cambios !== []) {
                    $valores = [];
                    foreach (array_intersect($cambios, ['codigo', 'unidad', 'tipo', 'decimales']) as $campo) {
                        $valores[$campo] = ['antes' => $antes[$campo] ?? null, 'despues' => $variable->getAttributes()[$campo]];
                    }
                    $this->auditoria->registrarMedicion($actual ? 'variable_medicion.actualizada' : 'variable_medicion.creada', 'variable_medicion', $variable->id, $actor, $cambios, $valores);
                }

                return $variable;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['codigo' => 'El código ya existe en el catálogo.']);
        }
    }

    public function cambiarEstado(User $actor, VariableMedicion $variable, bool $activo): VariableMedicion
    {
        return DB::transaction(function () use ($actor, $variable, $activo) {
            $variable = VariableMedicion::query()->lockForUpdate()->findOrFail($variable->id);
            Gate::forUser($actor)->authorize('update', $variable);
            if ($variable->activo === $activo) {
                return $variable;
            }
            $variable->forceFill(['activo' => $activo])->save();
            $this->auditoria->registrarMedicion($activo ? 'variable_medicion.activada' : 'variable_medicion.desactivada', 'variable_medicion', $variable->id, $actor,
                ['activo'], ['activo' => ['antes' => ! $activo, 'despues' => $activo]]);

            return $variable;
        });
    }
}
