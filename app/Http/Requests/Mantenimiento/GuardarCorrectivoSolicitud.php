<?php

namespace App\Http\Requests\Mantenimiento;

use App\Enums\Prioridad;
use App\Models\Operacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M6.4: forma de los datos de una necesidad correctiva. Proceso, subárea, activo, supervisor y ejecutor se validan con
 * filas bloqueadas en RegistrarMantenimientoCorrectivo (vía CrearOperacion y CrearActividad). El autor del reporte,
 * el origen y la referencia a tickets se fijan en el servidor y no se aceptan del formulario.
 */
class GuardarCorrectivoSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Operacion::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['titulo', 'falla_reportada'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => trim($this->input($campo))]);
            }
        }
        foreach (['subarea_id', 'activo_id'] as $campo) {
            if ($this->input($campo) === '') {
                $this->merge([$campo => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'titulo' => ['required', 'string', 'min:3', 'max:150'],
            'falla_reportada' => ['required', 'string', 'min:10', 'max:5000'],
            'fecha_reporte' => ['required', 'date_format:Y-m-d\TH:i'],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'supervisor_id' => ['required', 'integer', 'min:1'],
            'ejecutor_id' => ['required', 'integer', 'min:1'],
            'prioridad' => ['required', 'string', Rule::enum(Prioridad::class)],
            'fecha_inicio' => ['required', 'date_format:Y-m-d'],
            'fecha_limite' => ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'token_envio' => ['nullable', 'uuid'],
            // Datos de control: los fija el servidor.
            'reportado_por_id' => ['prohibited'],
            'origen' => ['prohibited'],
            'ticket_id' => ['prohibited'],
            'estado' => ['prohibited'],
            'area_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'titulo.required' => 'Indica un título breve de la falla.',
            'falla_reportada.required' => 'Describe la falla reportada.',
            'falla_reportada.min' => 'Describe la falla con al menos 10 caracteres.',
            'fecha_reporte.required' => 'Indica la fecha y hora del reporte.',
            'fecha_reporte.date_format' => 'La fecha del reporte debe tener fecha y hora válidas.',
            'proceso_id.required' => 'Selecciona el proceso afectado.',
            'supervisor_id.required' => 'Selecciona el supervisor a cargo.',
            'ejecutor_id.required' => 'Selecciona el operador ejecutor.',
            'fecha_limite.after_or_equal' => 'La fecha límite debe ser igual o posterior a la fecha de inicio.',
            'area_id.prohibited' => 'El área responsable es la del proceso; no se elige en este formulario.',
            'reportado_por_id.prohibited' => 'El autor del reporte es la cuenta que lo registra.',
            'origen.prohibited' => 'El origen del correctivo lo fija el sistema.',
            'ticket_id.prohibited' => 'La vinculación con tickets se realiza desde la ficha del ticket, no desde el reporte manual.',
        ];
    }

    public function attributes(): array
    {
        return ['titulo' => 'título', 'falla_reportada' => 'falla reportada', 'fecha_reporte' => 'fecha del reporte'];
    }

    /** @return array{titulo: string, falla_reportada: string, fecha_reporte: string, proceso_id: int, subarea_id: ?int, activo_id: ?int, supervisor_id: int, ejecutor_id: int, prioridad: string, fecha_inicio: string, fecha_limite: string} */
    public function datos(): array
    {
        $entero = fn (string $campo) => $this->validated($campo) === null ? null : (int) $this->validated($campo);

        return [
            'titulo' => $this->validated('titulo'),
            'falla_reportada' => $this->validated('falla_reportada'),
            'fecha_reporte' => $this->validated('fecha_reporte'),
            'proceso_id' => (int) $this->validated('proceso_id'),
            'subarea_id' => $entero('subarea_id'),
            'activo_id' => $entero('activo_id'),
            'supervisor_id' => (int) $this->validated('supervisor_id'),
            'ejecutor_id' => (int) $this->validated('ejecutor_id'),
            'prioridad' => $this->validated('prioridad'),
            'fecha_inicio' => $this->validated('fecha_inicio'),
            'fecha_limite' => $this->validated('fecha_limite'),
        ];
    }

    public function token(): ?string
    {
        return $this->validated('token_envio') ?: null;
    }
}
