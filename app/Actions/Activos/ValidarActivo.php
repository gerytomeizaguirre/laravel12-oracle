<?php

namespace App\Actions\Activos;

use App\Enums\EstadoTecnico;
use App\Enums\Rol;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\TipoActivo;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;

/**
 * Reglas de forma compartidas por el Form Request y la acción. La coherencia proceso–subárea–tipo
 * se comprueba después, en la acción, con las filas bloqueadas.
 */
class ValidarActivo
{
    /** Igual que los códigos de F1.1: letras, números y guiones intermedios, guardado en mayúsculas. */
    public const PATRON_CODIGO = '/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/';

    public static function normalizar(array $datos): array
    {
        foreach (['codigo', 'nombre', 'descripcion', 'ubicacion', 'marca', 'modelo', 'numero_serie', 'especificaciones', 'responsable_nombre'] as $campo) {
            if (isset($datos[$campo]) && is_string($datos[$campo])) {
                $datos[$campo] = trim($datos[$campo]);
                if ($datos[$campo] === '' && $campo !== 'codigo' && $campo !== 'nombre') {
                    $datos[$campo] = null;
                }
            }
        }
        if (isset($datos['codigo']) && is_string($datos['codigo'])) {
            $datos['codigo'] = strtoupper($datos['codigo']);
        }

        return $datos;
    }

    public static function reglasTipo(?TipoActivo $actual): array
    {
        return [
            'codigo' => $actual ? ['prohibited'] : ['required', 'string', 'min:2', 'max:30', 'regex:'.self::PATRON_CODIGO, Rule::unique('tipos_activo', 'codigo')],
            'activo' => $actual ? ['prohibited'] : ['required', 'boolean'],
            'nombre' => ['required', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'creado_por_id' => ['prohibited'], 'procesos' => ['prohibited'], 'proceso_id' => ['prohibited'],
        ];
    }

    public static function reglasActivo(?Activo $actual, array $datos = []): array
    {
        $hoy = Date::now(Operacion::ZONA)->toDateString();

        return [
            'codigo' => $actual ? ['prohibited'] : ['required', 'string', 'min:2', 'max:30', 'regex:'.self::PATRON_CODIGO, Rule::unique('activos', 'codigo')],
            'activo' => $actual ? ['prohibited'] : ['required', 'boolean'],
            'nombre' => ['required', 'string', 'max:150'],
            'tipo_activo_id' => ['required', 'integer', 'min:1'],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'infraestructura_id' => ['nullable', 'integer', 'min:1'],
            'ubicacion' => ['nullable', 'string', 'max:200'],
            'marca' => ['nullable', 'string', 'max:100'],
            'modelo' => ['nullable', 'string', 'max:100'],
            'numero_serie' => ['nullable', 'string', 'max:100'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'especificaciones' => ['nullable', 'string', 'max:5000'],
            'estado_tecnico' => ['required', Rule::enum(EstadoTecnico::class)],
            'fecha_puesta_servicio' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$hoy],
            // Igual que en F1.1: supervisores activos; se permite conservar un responsable histórico.
            'responsable_nombre' => ['nullable', 'string', 'max:150', Rule::prohibitedIf(fn () => ! empty($datos['responsable_id']))],
            'responsable_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(function ($q) use ($actual) {
                $q->where(fn ($q) => $q->where('activo', true)->where('rol', Rol::Supervisor->value));
                if ($actual?->responsable_id) {
                    $q->orWhere('id', $actual->responsable_id);
                }
            })],
            'creado_por_id' => ['prohibited'], 'id' => ['prohibited'], 'recurso_id' => ['prohibited'],
        ];
    }

    public static function mensajes(): array
    {
        return [
            'codigo.regex' => 'Usa letras sin tilde, números y guiones intermedios. El código se guarda en mayúsculas.',
            'codigo.prohibited' => 'El código es permanente y no se puede modificar.',
            'activo.prohibited' => 'Utiliza las acciones Activar o Desactivar.',
            'responsable_id.exists' => 'Selecciona un supervisor activo o conserva el responsable actual.',
            'responsable_nombre.prohibited' => 'Indica un nombre externo o vincula una cuenta interna, no ambos.',
            'fecha_puesta_servicio.before_or_equal' => 'La fecha de adquisición o puesta en servicio no puede ser futura.',
        ];
    }
}
