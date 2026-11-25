<?php

namespace App\Http\Requests\Operaciones;

use App\Enums\TipoAutorizacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Estado de la orden, planificación y solicitudes previas se validan en SolicitarAutorizacion con la fila bloqueada. */
class SolicitarAutorizacionSolicitud extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['_formulario' => 'autorizacion']);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('solicitarAutorizacion', $this->route('operacion')) ?? false;
    }

    public function rules(): array
    {
        return [
            // Solicitante, fecha, huella y alcance los fija el servidor; nunca se aceptan del formulario.
            'tipo' => ['required', 'string', Rule::enum(TipoAutorizacion::class)],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'solicitada_por_id' => ['prohibited'], 'huella' => ['prohibited'], 'estado' => ['prohibited'], 'numero' => ['prohibited'],
        ];
    }

    public function tipo(): TipoAutorizacion
    {
        return TipoAutorizacion::from($this->validated('tipo'));
    }

    public function observaciones(): ?string
    {
        $texto = trim((string) $this->validated('observaciones'));

        return $texto === '' ? null : $texto;
    }
}
