<?php

namespace App\Http\Requests\Inspecciones;

use App\Enums\TipoPreguntaInspeccion;
use App\Models\PlantillaInspeccion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Alta de plantilla (código, tipo de activo opcional y versión 1) o publicación de la versión N+1. Las filas de
 * pregunta sin enunciado se descartan: el formulario ofrece filas vacías para añadir preguntas sin JavaScript.
 */
class GuardarPlantillaInspeccionSolicitud extends FormRequest
{
    public const MAX_PREGUNTAS = 100;

    public function authorize(): bool
    {
        $plantilla = $this->route('plantilla');

        return $plantilla instanceof PlantillaInspeccion
            ? $this->user()->can('update', $plantilla)
            : $this->user()->can('create', PlantillaInspeccion::class);
    }

    protected function prepareForValidation(): void
    {
        $preguntas = $this->input('preguntas');
        if (is_array($preguntas)) {
            $this->merge(['preguntas' => array_values(array_filter($preguntas,
                fn ($fila) => is_array($fila) && trim((string) ($fila['enunciado'] ?? '')) !== ''))]);
        }
        if (is_string($this->input('codigo'))) {
            $this->merge(['codigo' => mb_strtoupper(trim($this->input('codigo')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $alta = ! $this->route('plantilla') instanceof PlantillaInspeccion;

        return [
            'codigo' => $alta ? ['required', 'string', 'regex:/^[A-Z0-9][A-Z0-9-]{1,39}$/', Rule::unique('plantillas_inspeccion', 'codigo')] : ['prohibited'],
            'tipo_activo_id' => $alta ? ['nullable', 'integer', Rule::exists('tipos_activo', 'id')->where('activo', true)] : ['prohibited'],
            'version_base' => $alta ? ['prohibited'] : ['required', 'integer', 'min:1'],
            'nombre' => ['required', 'string', 'max:150'],
            'instrucciones' => ['nullable', 'string', 'max:5000'],
            'preguntas' => ['required', 'array', 'min:1', 'max:'.self::MAX_PREGUNTAS],
            'preguntas.*.enunciado' => ['required', 'string', 'max:300'],
            'preguntas.*.seccion' => ['nullable', 'string', 'max:100'],
            'preguntas.*.tipo' => ['required', Rule::in(TipoPreguntaInspeccion::valores())],
            'preguntas.*.valor_esperado' => ['nullable', Rule::in(['si', 'no'])],
            'preguntas.*.unidad' => ['nullable', 'required_if:preguntas.*.tipo,medicion', 'string', 'max:30'],
            'preguntas.*.minimo' => ['nullable', 'numeric', 'between:-9999999999,9999999999', 'decimal:0,4'],
            'preguntas.*.maximo' => ['nullable', 'numeric', 'between:-9999999999,9999999999', 'decimal:0,4'],
            'preguntas.*.obligatoria' => ['nullable', 'boolean'],
            'preguntas.*.requiere_foto' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            foreach ((array) $this->input('preguntas', []) as $i => $fila) {
                $min = $fila['minimo'] ?? null;
                $max = $fila['maximo'] ?? null;
                if (is_numeric($min) && is_numeric($max) && (float) $max < (float) $min) {
                    $validator->errors()->add("preguntas.{$i}.maximo", 'El máximo no puede ser menor que el mínimo.');
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'codigo.regex' => 'El código usa mayúsculas, números y guiones (2 a 40 caracteres).',
            'codigo.unique' => 'Ya existe una plantilla con ese código.',
            'preguntas.required' => 'Añade al menos una pregunta.',
            'preguntas.min' => 'Añade al menos una pregunta.',
            'preguntas.*.tipo.required' => 'Indica el tipo de la pregunta.',
            'preguntas.*.unidad.required_if' => 'Indica la unidad de la medición.',
            'preguntas.*.enunciado.max' => 'El enunciado admite hasta 300 caracteres.',
            'version_base.required' => 'Vuelve a abrir el formulario: falta la versión de partida.',
        ];
    }

    public function attributes(): array
    {
        return ['preguntas.*.minimo' => 'mínimo', 'preguntas.*.maximo' => 'máximo', 'preguntas.*.unidad' => 'unidad'];
    }
}
