<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\TipoEjecucion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * M8.3: asignación de ejecutor. Interna solo admite `usuario_id`; externa solo `contrato_proveedor` («contrato:proveedor»).
 * Un envío que mezcle ambos se rechaza aquí; la acción revalida pertenencia, vigencia y alcance sobre filas bloqueadas.
 */
class AsignarEjecutorSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true; // ProyectoPolicy::planificar se evalúa en el controlador y otra vez en la acción con filas bloqueadas.
    }

    public function rules(): array
    {
        return [
            'token_envio' => ['required', 'uuid'],
            'tipo' => ['required', Rule::enum(TipoEjecucion::class)],
            'usuario_id' => ['required_if:tipo,interna', 'prohibited_if:tipo,externa', 'nullable', 'integer', 'min:1'],
            'contrato_proveedor' => ['required_if:tipo,externa', 'prohibited_if:tipo,interna', 'nullable', 'string', 'regex:/^\d{1,18}:\d{1,18}$/'],
            'responsabilidad' => ['required', 'string', 'min:5', 'max:500'],
            'fecha_inicio' => ['nullable', 'date_format:Y-m-d'],
            'fecha_fin' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],
            'proveedor_id' => ['prohibited'], 'contrato_id' => ['prohibited'], 'entregable_id' => ['prohibited'], 'proyecto_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'usuario_id.required_if' => 'Selecciona la persona institucional que ejecutará el entregable.',
            'usuario_id.prohibited_if' => 'Una asignación externa no identifica usuarios internos.',
            'contrato_proveedor.required_if' => 'Selecciona el proveedor y el contrato con los que se ejecutará el entregable.',
            'contrato_proveedor.prohibited_if' => 'Una asignación interna no identifica proveedores ni contratos.',
            'contrato_proveedor.regex' => 'Selecciona una combinación de proveedor y contrato de la lista.',
            'responsabilidad.required' => 'Describe la responsabilidad concreta del ejecutor.',
            'responsabilidad.min' => 'Describe la responsabilidad con al menos 5 caracteres.',
            'fecha_fin.after_or_equal' => 'La participación no puede terminar antes de empezar.',
        ];
    }

    public function datos(): array
    {
        $datos = $this->validated();
        if (! empty($datos['contrato_proveedor'])) {
            [$datos['contrato_id'], $datos['proveedor_id']] = array_map('intval', explode(':', $datos['contrato_proveedor']));
        }
        if (! empty($datos['usuario_id'])) {
            $datos['usuario_id'] = (int) $datos['usuario_id'];
        }
        unset($datos['contrato_proveedor']);

        return $datos;
    }
}
