<?php

namespace App\Http\Requests\Inspecciones;

use App\Enums\Prioridad;
use App\Models\Inspeccion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Registro y confirmación de una inspección en un solo envío. La forma de cada respuesta se valida aquí; su
 * correspondencia con las preguntas de la versión, el contexto y el alcance los comprueba RegistrarInspeccion.
 */
class RegistrarInspeccionSolicitud extends FormRequest
{
    public const FOTOS_POR_PREGUNTA = 5;

    public const MAX_HALLAZGOS = 20;

    public function authorize(): bool
    {
        return $this->user()->can('create', Inspeccion::class);
    }

    protected function prepareForValidation(): void
    {
        $hallazgos = $this->input('hallazgos');
        if (is_array($hallazgos)) {
            $this->merge(['hallazgos' => array_values(array_filter($hallazgos,
                fn ($fila) => is_array($fila) && trim((string) ($fila['descripcion'] ?? '')) !== ''))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'token_envio' => ['required', 'uuid'],
            'version_plantilla_id' => ['required', 'integer', 'min:1'],
            'proceso_id' => ['required', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'operacion_id' => ['nullable', 'integer', 'min:1'],
            'actividad_id' => ['nullable', 'integer', 'min:1'],
            'mantenimiento_id' => ['nullable', 'integer', 'min:1'],
            'respuestas' => ['nullable', 'array'],
            'respuestas.*' => ['array:valor,comentario'],
            'respuestas.*.valor' => ['nullable', 'string', 'max:2000'],
            'respuestas.*.comentario' => ['nullable', 'string', 'max:1000'],
            'fotos' => ['nullable', 'array'],
            'fotos.*' => ['array', 'max:'.self::FOTOS_POR_PREGUNTA],
            'fotos.*.*' => ['file', 'extensions:jpg,jpeg,png', 'mimes:jpg,jpeg,png', 'mimetypes:image/jpeg,image/png', 'max:10240'],
            'hallazgos' => ['nullable', 'array', 'max:'.self::MAX_HALLAZGOS],
            'hallazgos.*.descripcion' => ['required', 'string', 'min:5', 'max:1000'],
            'hallazgos.*.prioridad' => ['required', Rule::enum(Prioridad::class)],
            'hallazgos.*.pregunta_id' => ['nullable', 'integer', 'min:1'],
            'observaciones' => ['nullable', 'string', 'max:5000'],
            'confirmo' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'confirmo.accepted' => 'Confirma que el contenido es correcto: la inspección no podrá modificarse después.',
            'fotos.*.max' => 'Cada pregunta admite hasta '.self::FOTOS_POR_PREGUNTA.' fotos.',
            'fotos.*.*.extensions' => 'Las fotos deben ser JPG o PNG.',
            'fotos.*.*.mimes' => 'Las fotos deben ser JPG o PNG.',
            'fotos.*.*.mimetypes' => 'El contenido del archivo no corresponde a una imagen JPG o PNG.',
            'fotos.*.*.max' => 'Cada foto puede ocupar como máximo 10 MB.',
            'fotos.*.*.uploaded' => 'La foto no pudo subirse. Comprueba que no supere 10 MB.',
            'hallazgos.*.descripcion.min' => 'Describe el hallazgo con al menos 5 caracteres.',
            'hallazgos.*.prioridad.required' => 'Indica la prioridad del hallazgo.',
            'hallazgos.max' => 'Se admiten hasta '.self::MAX_HALLAZGOS.' hallazgos por inspección.',
        ];
    }
}
