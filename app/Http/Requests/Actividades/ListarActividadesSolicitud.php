<?php

namespace App\Http\Requests\Actividades;

use App\Enums\EstadoActividad;
use App\Enums\Prioridad;
use App\Models\Actividad;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarActividadesSolicitud extends FormRequest
{
    public const ORDENES = ['recientes', 'codigo', 'fecha_limite', 'prioridad'];

    protected $redirectRoute = 'actividades.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Actividad::class) ?? false;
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
            'estado' => ['nullable', 'string', Rule::in(EstadoActividad::valores())],
            'prioridad' => ['nullable', 'string', Rule::in(Prioridad::valores())],
            // IDs fuera del alcance no producen resultados: la consulta siempre aplica visiblePara.
            'operacion' => ['nullable', 'integer', 'min:1'],
            'area' => ['nullable', 'integer', 'min:1'],
            'responsable' => ['nullable', 'integer', 'min:1'],
            'mias' => ['nullable', 'boolean'],
            'atrasadas' => ['nullable', 'boolean'],
            'orden' => ['nullable', 'string', Rule::in(self::ORDENES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array{q: ?string, estado: ?string, prioridad: ?string, operacion: ?int, area: ?int, responsable: ?int, mias: bool, atrasadas: bool, orden: string} */
    public function filtros(): array
    {
        $entero = fn (string $clave) => $this->validated($clave) === null ? null : (int) $this->validated($clave);

        return [
            'q' => $this->validated('q') ?: null,
            'estado' => $this->validated('estado'),
            'prioridad' => $this->validated('prioridad'),
            'operacion' => $entero('operacion'),
            'area' => $entero('area'),
            'responsable' => $entero('responsable'),
            'mias' => (bool) $this->validated('mias'),
            'atrasadas' => (bool) $this->validated('atrasadas'),
            'orden' => $this->validated('orden') ?? 'recientes',
        ];
    }
}
