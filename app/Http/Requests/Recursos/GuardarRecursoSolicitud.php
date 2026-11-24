<?php

namespace App\Http\Requests\Recursos;

use App\Enums\CategoriaRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\TipoRecurso;
use App\Models\Recurso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Datos del recurso (pantalla 17). Área custodio, cantidad comprometida y salida de servicio se
 * revalidan con bloqueo en las acciones. Costos, certificaciones y documentos están fuera del MVP.
 */
class GuardarRecursoSolicitud extends FormRequest
{
    public const CANTIDAD_MAXIMA = 1000000;

    public function authorize(): bool
    {
        return $this->user()?->can('create', Recurso::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['nombre', 'marca_modelo', 'numero_serie', 'unidad', 'ubicacion', 'descripcion'] as $campo) {
            if (is_string($this->input($campo))) {
                $valor = trim($this->input($campo));
                $this->merge([$campo => $valor === '' ? null : $valor]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'min:3', 'max:150'],
            'categoria' => ['required', 'string', Rule::enum(CategoriaRecurso::class)],
            'tipo' => ['required', 'string', Rule::enum(TipoRecurso::class)],
            'marca_modelo' => ['nullable', 'string', 'max:150'],
            'numero_serie' => ['nullable', 'string', 'max:100'],
            'cantidad_total' => ['exclude_unless:tipo,cantidad', 'required', 'integer', 'min:1', 'max:'.self::CANTIDAD_MAXIMA],
            'unidad' => ['exclude_unless:tipo,cantidad', 'required', 'string', 'max:20'],
            'estado' => ['required', 'string', Rule::enum(EstadoRecurso::class)],
            'area_id' => ['required', 'integer', Rule::exists('areas', 'id')->where('activo', true)],
            'ubicacion' => ['nullable', 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:2000'],
            // Datos de control y conceptos fuera del MVP no se aceptan desde el formulario.
            'codigo' => ['prohibited'],
            'creado_por_id' => ['prohibited'],
            'costo' => ['prohibited'],
            'documentos' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'area_id.exists' => 'Selecciona un área activa.',
            'cantidad_total.required' => 'Indica la cantidad total del recurso por cantidad.',
            'unidad.required' => 'Indica la unidad de medida (por ejemplo, «unidades» o «m»).',
            'codigo.prohibited' => 'El código se genera automáticamente y no puede modificarse.',
        ];
    }

    /** @return array{nombre: string, categoria: string, tipo: string, marca_modelo: ?string, numero_serie: ?string, cantidad_total: int, unidad: ?string, estado: string, area_id: int, ubicacion: ?string, descripcion: ?string} */
    public function datos(): array
    {
        return [
            'nombre' => $this->validated('nombre'),
            'categoria' => $this->validated('categoria'),
            'tipo' => $this->validated('tipo'),
            'marca_modelo' => $this->validated('marca_modelo'),
            'numero_serie' => $this->validated('numero_serie'),
            'cantidad_total' => (int) ($this->validated('cantidad_total') ?? 1),
            'unidad' => $this->validated('unidad'),
            'estado' => $this->validated('estado'),
            'area_id' => (int) $this->validated('area_id'),
            'ubicacion' => $this->validated('ubicacion'),
            'descripcion' => $this->validated('descripcion'),
        ];
    }
}
