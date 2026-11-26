<?php

namespace App\Http\Requests\Proyectos;

use App\Enums\TipoEjecucion;
use App\Support\ArchivosPrivados;
use Illuminate\Foundation\Http\FormRequest;

/** M8.4: presentación de un entregable. La autorización (Policy «presentar») y las reglas de estado están en la acción. */
class PresentarEntregableSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('presentar', $this->route('entregable'));
    }

    public function rules(): array
    {
        $externa = $this->route('entregable')->tipo_ejecucion === TipoEjecucion::Externa;

        return [
            'version' => ['required', 'integer', 'min:1'],
            'token_envio' => ['required', 'uuid'],
            'asignacion_id' => $externa ? ['required', 'integer', 'min:1'] : ['prohibited'],
            'personal_declarado' => $externa ? ['required', 'string', 'min:3', 'max:200'] : ['prohibited'],
            'resultado' => ['required', 'string', 'min:10', 'max:10000'],
            'observaciones' => ['nullable', 'string', 'max:5000'],
            'archivos' => ['required', 'array', 'min:1', 'max:5'],
            'archivos.*' => ['required', ...ArchivosPrivados::reglas()],
        ];
    }

    public function messages(): array
    {
        return ArchivosPrivados::mensajes('archivos.*') + [
            'asignacion_id.required' => 'Selecciona la asignación externa (proveedor y contrato) que respalda la entrega.',
            'personal_declarado.required' => 'Indica qué personal del proveedor realizó el trabajo, según la constancia presentada.',
            'resultado.required' => 'Describe el resultado o trabajo realizado.',
            'resultado.min' => 'Describe el resultado con al menos 10 caracteres.',
            'archivos.required' => 'Adjunta al menos una evidencia privada.',
            'archivos.min' => 'Adjunta al menos una evidencia privada.',
            'archivos.max' => 'Puedes adjuntar como máximo 5 archivos por presentación.',
        ];
    }

    public function attributes(): array
    {
        return ['resultado' => 'resultado', 'observaciones' => 'observaciones', 'personal_declarado' => 'personal declarado', 'archivos.*' => 'archivo'];
    }
}
