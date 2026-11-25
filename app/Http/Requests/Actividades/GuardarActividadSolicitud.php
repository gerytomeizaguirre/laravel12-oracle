<?php

namespace App\Http\Requests\Actividades;

use App\Enums\Prioridad;
use App\Enums\Rol;
use App\Models\Actividad;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Datos de una actividad. Las reglas que dependen de otras filas (operación gestionable, responsable
 * del área, fechas dentro de la operación) se revalidan con bloqueo en las acciones.
 */
class GuardarActividadSolicitud extends FormRequest
{
    public const MAXIMO_TAREAS = 30;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Actividad::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'descripcion', 'tareas'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'operacion_id' => ['required', 'integer', Rule::exists('operaciones', 'id')],
            // Lista inicial opcional: una tarea por línea; heredan responsable y fechas de la actividad.
            'tareas' => ['nullable', 'string', 'max:6000'],
            // M5.1: plantilla opcional; aplicabilidad y versión vigente se resuelven en ResolverPlantillaActividad.
            'catalogo_actividad_id' => ['nullable', 'integer', 'min:1'],
            // La versión la fija el servidor: nunca se acepta del formulario.
            'version_catalogo_actividad_id' => ['prohibited'],
            // M5.2: identificador de envío generado al mostrar el formulario (evita duplicados por reenvío).
            'token_envio' => ['nullable', 'uuid'],
            ...$this->reglasComunes(),
        ];
    }

    public function token(): ?string
    {
        return $this->validated('token_envio') ?: null;
    }

    /** @return array<string, list<mixed>> */
    protected function reglasComunes(): array
    {
        return [
            'nombre' => ['required', 'string', 'min:3', 'max:150'],
            'descripcion' => ['required', 'string', 'min:10', 'max:5000'],
            'responsable_id' => ['required', 'integer',
                Rule::exists('users', 'id')->where('rol', Rol::Operador->value)->where('activo', true)],
            'prioridad' => ['required', 'string', Rule::enum(Prioridad::class)],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            // Datos de control y conceptos fuera del MVP no se aceptan desde el formulario.
            'codigo' => ['prohibited'],
            'estado' => ['prohibited'],
            'avance_manual' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
            'cuadrilla' => ['prohibited'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->has('tareas')) {
                return;
            }
            $tareas = $this->tareas();
            if (count($tareas) > self::MAXIMO_TAREAS) {
                $validator->errors()->add('tareas', 'Registra como máximo '.self::MAXIMO_TAREAS.' tareas iniciales; podrás añadir más desde el detalle.');
            }
            foreach ($tareas as $titulo) {
                if (mb_strlen($titulo) < 3 || mb_strlen($titulo) > 150) {
                    $validator->errors()->add('tareas', 'Cada tarea debe tener entre 3 y 150 caracteres: «'.mb_strimwidth($titulo, 0, 40, '…').'».');
                    break;
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'operacion_id.exists' => 'Selecciona una operación válida.',
            'responsable_id.exists' => 'El responsable debe ser una cuenta activa con rol de operador.',
            'fecha_limite.after_or_equal' => 'La fecha límite debe ser igual o posterior a la fecha de inicio.',
            'codigo.prohibited' => 'El código se genera automáticamente y no puede modificarse.',
            'estado.prohibited' => 'El estado se cambia con las acciones del ciclo de vida, no desde este formulario.',
        ];
    }

    public function operacionId(): int
    {
        return (int) $this->validated('operacion_id');
    }

    /** @return list<string> */
    public function tareas(): array
    {
        $texto = (string) $this->input('tareas', '');

        return array_values(array_filter(array_map('trim', preg_split('/\R/u', $texto) ?: []), fn (string $l) => $l !== ''));
    }

    /** @return array{nombre: string, descripcion: string, responsable_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string, catalogo_actividad_id?: ?int} */
    public function datos(): array
    {
        $plantilla = $this->validated('catalogo_actividad_id');

        return ($plantilla === null ? [] : ['catalogo_actividad_id' => (int) $plantilla]) + [
            'nombre' => $this->validated('nombre'),
            'descripcion' => $this->validated('descripcion'),
            'responsable_id' => (int) $this->validated('responsable_id'),
            'prioridad' => $this->validated('prioridad'),
            'fecha_inicio' => $this->validated('fecha_inicio'),
            'fecha_limite' => $this->validated('fecha_limite'),
        ];
    }
}
