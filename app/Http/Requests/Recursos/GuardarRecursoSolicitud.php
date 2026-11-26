<?php

namespace App\Http\Requests\Recursos;

use App\Actions\Recursos\ReglasRecurso;
use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\TipoRecurso;
use App\Models\Recurso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Datos del recurso (UX-43). Área, proceso, subárea, activo, cantidad comprometida y salida de servicio se
 * revalidan con bloqueo en las acciones (ReglasRecurso y ValidarContextoRecurso), que no dependen de esta
 * solicitud. Costos, certificaciones, documentos, ocupación y disponibilidad no se aceptan desde el formulario.
 */
class GuardarRecursoSolicitud extends FormRequest
{
    public const CANTIDAD_MAXIMA = ReglasRecurso::CANTIDAD_MAXIMA;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Recurso::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'marca_modelo', 'numero_serie', 'unidad', 'ubicacion', 'descripcion', 'observaciones'] as $campo) {
            if (is_string($this->input($campo))) {
                $valor = trim($this->input($campo));
                $this->merge([$campo => $valor === '' ? null : $valor]);
            }
        }
        if (is_string($this->input('codigo'))) {
            $this->merge(['codigo' => mb_strtoupper(trim($this->input('codigo')))]);
        }
    }

    public function rules(): array
    {
        return [
            'codigo' => ['required', 'string', 'max:20', 'regex:'.ReglasRecurso::PATRON_CODIGO, Rule::unique('recursos', 'codigo')],
            'token_envio' => ['required', 'uuid'],
            ...$this->reglasComunes(),
            'version' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    protected function reglasComunes(): array
    {
        return [
            'nombre' => ['required', 'string', 'min:3', 'max:150'],
            'categoria' => ['required', 'string', Rule::enum(CategoriaRecurso::class)],
            'tipo' => ['required', 'string', Rule::enum(TipoRecurso::class)],
            'marca_modelo' => ['nullable', 'string', 'max:150'],
            'numero_serie' => ['nullable', 'string', 'max:100'],
            'cantidad_total' => ['exclude_unless:tipo,cantidad', 'required', 'integer', 'min:1', 'max:'.self::CANTIDAD_MAXIMA],
            'unidad' => ['exclude_unless:tipo,cantidad', 'required', 'string', 'max:20'],
            'estado' => ['required', 'string', Rule::in(EstadoRecurso::valoresEditables())],
            'area_id' => ['required', 'integer', Rule::exists('areas', 'id')->where('activo', true)],
            'proceso_id' => ['nullable', 'integer', 'min:1'],
            'subarea_id' => ['nullable', 'integer', 'min:1'],
            'activo_id' => ['nullable', 'integer', 'min:1'],
            'ubicacion' => ['nullable', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            // Datos de control, ocupación calculada y conceptos fuera del MVP no se aceptan desde el formulario.
            'creado_por_id' => ['prohibited'],
            'inactivado_por_id' => ['prohibited'],
            'inactivado_at' => ['prohibited'],
            'motivo_inactivacion' => ['prohibited'],
            'ocupada' => ['prohibited'],
            'disponible' => ['prohibited'],
            'costo' => ['prohibited'],
            'documentos' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'area_id.exists' => 'Selecciona un área activa.',
            'codigo.required' => 'Indica el código del recurso.',
            'codigo.regex' => 'El código debe tener de 1 a 20 letras mayúsculas, cifras o guiones, sin empezar ni terminar en guion.',
            'codigo.unique' => 'Ya existe un recurso con ese código. Usa otro identificador.',
            'codigo.prohibited' => 'El código del recurso es permanente y no puede modificarse.',
            'cantidad_total.required' => 'Indica la capacidad total del recurso por cantidad.',
            'cantidad_total.min' => 'La capacidad total debe ser un número entero mayor que cero.',
            'unidad.required' => 'Indica la unidad de medida (por ejemplo, «unidades» o «juegos»).',
            'estado.in' => 'Selecciona un estado administrativo válido. La inactivación se registra con su propio motivo.',
            'token_envio.required' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.',
            'version.required' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.',
        ];
    }

    /** @return array<string, mixed> */
    public function datos(): array
    {
        $datos = array_intersect_key($this->validated(), array_flip(['codigo', 'token_envio', 'nombre', 'categoria', 'tipo',
            'marca_modelo', 'numero_serie', 'unidad', 'estado', 'area_id', 'proceso_id', 'subarea_id', 'activo_id',
            'ubicacion', 'descripcion', 'observaciones', 'version']));
        // Un recurso individual es una sola unidad: el formulario no envía capacidad ni unidad para él.
        $datos['cantidad_total'] = (int) ($this->validated('cantidad_total') ?? 1);

        return $datos;
    }
}
