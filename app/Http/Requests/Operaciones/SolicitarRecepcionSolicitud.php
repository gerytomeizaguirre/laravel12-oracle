<?php

namespace App\Http\Requests\Operaciones;

use Illuminate\Foundation\Http\FormRequest;

/** M5.4: estado de la orden y requisitos de ejecución se validan en SolicitarRecepcion con la fila bloqueada. */
class SolicitarRecepcionSolicitud extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['_formulario' => 'recepcion']);
    }

    public function authorize(): bool
    {
        // Gestionar la orden basta para llegar a la acción; si ya pasó a revisión, la acción lo explica (doble envío).
        return $this->user()?->can('cambiarEstado', $this->route('operacion')) ?? false;
    }

    public function rules(): array
    {
        return [
            // Solicitante, fecha, número, huella y resumen los fija el servidor; nunca se aceptan del formulario.
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'solicitada_por_id' => ['prohibited'], 'huella' => ['prohibited'], 'estado' => ['prohibited'], 'numero' => ['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return ['observaciones' => 'observaciones'];
    }

    public function observaciones(): ?string
    {
        return $this->validated('observaciones');
    }
}
