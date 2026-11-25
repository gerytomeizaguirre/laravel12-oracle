<?php

namespace App\Http\Requests\Operaciones;

use App\Enums\EstadoOperacion;
use App\Enums\Prioridad;
use App\Models\Operacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarOperacionesSolicitud extends FormRequest
{
    public const ORDENES = ['recientes', 'codigo', 'nombre', 'fecha_limite', 'prioridad'];

    public const ORIGENES = ['preventivo', 'correctivo', 'general'];

    protected $redirectRoute = 'operaciones.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Operacion::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->query('q'))) {
            $this->merge(['q' => trim($this->query('q'))]);
        }
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', 'string', Rule::in(EstadoOperacion::valores())],
            'prioridad' => ['nullable', 'string', Rule::in(Prioridad::valores())],
            // Un área o supervisor fuera del alcance no produce resultados: la consulta siempre aplica visiblePara.
            'area' => ['nullable', 'integer', 'min:1'],
            'supervisor' => ['nullable', 'integer', 'min:1'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'atrasadas' => ['nullable', 'boolean'],
            'orden' => ['nullable', 'string', Rule::in(self::ORDENES)],
            // M6.4: origen de mantenimiento de la orden.
            'origen' => ['nullable', 'string', Rule::in(self::ORIGENES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return ['hasta.after_or_equal' => 'La fecha final del rango debe ser igual o posterior a la inicial.'];
    }

    /** @return array{q: ?string, estado: ?string, prioridad: ?string, area: ?int, supervisor: ?int, desde: ?string, hasta: ?string, atrasadas: bool, orden: string, origen: ?string} */
    public function filtros(): array
    {
        return [
            'q' => $this->validated('q') ?: null,
            'estado' => $this->validated('estado'),
            'prioridad' => $this->validated('prioridad'),
            'area' => $this->validated('area') === null ? null : (int) $this->validated('area'),
            'supervisor' => $this->validated('supervisor') === null ? null : (int) $this->validated('supervisor'),
            'desde' => $this->validated('desde'),
            'hasta' => $this->validated('hasta'),
            'atrasadas' => (bool) $this->validated('atrasadas'),
            'orden' => $this->validated('orden') ?? 'recientes',
            'origen' => $this->validated('origen'),
        ];
    }
}
