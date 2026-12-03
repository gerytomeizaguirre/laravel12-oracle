<?php

namespace App\Http\Requests\Activos;

use App\Enums\Criticidad;
use App\Enums\EstadoInfraestructura;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarInfraestructuraSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->tienePermiso('activos.administrar') ?? false;
    }

    public function rules(): array
    {
        $editando = $this->route('infraestructura') !== null;

        return [
            'codigo' => $editando ? ['prohibited'] : ['required', 'string', 'min:2', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('infraestructuras_criticas', 'codigo')],
            'nombre' => ['required', 'string', 'max:150'],
            'area_id' => ['required', 'integer', Rule::exists('areas', 'id')->where('activo', true)],
            'subarea_id' => ['nullable', 'integer', Rule::exists('subareas', 'id')],
            'ubicacion' => ['nullable', 'string', 'max:200'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'criticidad' => ['required', Rule::enum(Criticidad::class)],
            'estado' => ['required', Rule::enum(EstadoInfraestructura::class)->only(EstadoInfraestructura::editables())],
        ];
    }

    public function messages(): array
    {
        return ['codigo.regex' => 'Usa mayúsculas, números, guion o guion bajo (p. ej. INF-ELEC-01).',
            'estado.enum' => 'Selecciona un estado operativo. Para retirar la infraestructura usa «Dar de baja».'];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('codigo')) {
            $this->merge(['codigo' => mb_strtoupper(trim((string) $this->input('codigo')))]);
        }
    }
}
