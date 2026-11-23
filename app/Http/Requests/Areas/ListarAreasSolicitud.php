<?php

namespace App\Http\Requests\Areas;

use App\Models\Area;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarAreasSolicitud extends FormRequest
{
    public const ESTADOS = ['activas', 'inactivas'];

    public const RESPONSABLE = ['con', 'sin'];

    public const ORDENES = ['codigo', 'nombre', 'recientes'];

    protected $redirectRoute = 'areas.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Area::class) ?? false;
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
            'estado' => ['nullable', 'string', Rule::in(self::ESTADOS)],
            'responsable' => ['nullable', 'string', Rule::in(self::RESPONSABLE)],
            'orden' => ['nullable', 'string', Rule::in(self::ORDENES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array{q: ?string, estado: ?string, responsable: ?string, orden: string} */
    public function filtros(): array
    {
        return [
            'q' => $this->validated('q') ?: null,
            'estado' => $this->validated('estado'),
            'responsable' => $this->validated('responsable'),
            'orden' => $this->validated('orden') ?? 'codigo',
        ];
    }
}
