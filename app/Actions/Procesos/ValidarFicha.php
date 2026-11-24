<?php

namespace App\Actions\Procesos;

use App\Enums\Rol;
use App\Models\Proceso;
use App\Models\Subarea;
use Illuminate\Validation\Rule;

class ValidarFicha
{
    public static function normalizar(array $datos): array
    {
        foreach (['codigo', 'nombre', 'descripcion'] as $campo) {
            if (isset($datos[$campo]) && is_string($datos[$campo])) {
                $datos[$campo] = trim($datos[$campo]);
            }
        }
        if (isset($datos['codigo']) && is_string($datos['codigo'])) {
            $datos['codigo'] = strtoupper($datos['codigo']);
        }

        return $datos;
    }

    public static function reglas(Proceso|Subarea|null $actual, ?Proceso $padre = null): array
    {
        $unico = $padre === null ? Rule::unique('procesos', 'codigo')
            : Rule::unique('subareas', 'codigo')->where('proceso_id', $padre->id);
        $reglas = [
            'codigo' => $actual ? ['prohibited'] : ['required', 'string', 'min:2', 'max:30', 'regex:/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/', $unico],
            'activo' => $actual ? ['prohibited'] : ['required', 'boolean'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            // Se permite conservar un responsable histórico inactivo; nunca asignarlo de nuevo.
            'responsable_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(function ($q) use ($actual) {
                $q->where(fn ($q) => $q->where('activo', true)->where('rol', Rol::Supervisor->value));
                if ($actual?->responsable_id) {
                    $q->orWhere('id', $actual->responsable_id);
                }
            })],
            'creado_por_id' => ['prohibited'], 'proceso_id' => ['prohibited'],
            'usuarios' => ['prohibited'], 'user_id' => ['prohibited'],
        ];
        $reglas['area_id'] = $padre !== null ? ['prohibited'] : ['nullable', 'integer',
            Rule::exists('areas', 'id')->where(function ($q) use ($actual) {
                $q->where('activo', true);
                if ($actual?->area_id) {
                    $q->orWhere('id', $actual->area_id);
                }
            })];

        return $reglas;
    }

    public static function mensajes(): array
    {
        return [
            'codigo.regex' => 'Usa letras sin tilde, números y guiones intermedios. El código se guarda en mayúsculas.',
            'codigo.prohibited' => 'El código es permanente y no se puede modificar.',
            'activo.prohibited' => 'Utiliza las acciones Activar o Desactivar.',
            'area_id.exists' => 'Selecciona un área administrativa activa o conserva la relación actual.',
            'responsable_id.exists' => 'Selecciona un supervisor activo o conserva el responsable actual.',
        ];
    }
}
