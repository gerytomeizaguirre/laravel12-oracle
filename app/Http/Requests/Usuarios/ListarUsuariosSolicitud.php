<?php

namespace App\Http\Requests\Usuarios;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListarUsuariosSolicitud extends FormRequest
{
    public const ESTADOS = ['activos', 'inactivos', 'pendientes'];

    public const ORDENES = ['nombre', 'recientes'];

    protected $redirectRoute = 'usuarios.index';

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', User::class) ?? false;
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
            'rol' => ['nullable', 'string', Rule::enum(Rol::class)],
            'estado' => ['nullable', 'string', Rule::in(self::ESTADOS)],
            'area' => ['nullable', 'integer', Rule::exists('areas', 'id')],
            'orden' => ['nullable', 'string', Rule::in(self::ORDENES)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array{q: ?string, rol: ?string, estado: ?string, area: ?int, orden: string} */
    public function filtros(): array
    {
        return [
            'area' => $this->validated('area') === null ? null : (int) $this->validated('area'),
            'q' => $this->validated('q') ?: null,
            'rol' => $this->validated('rol'),
            'estado' => $this->validated('estado'),
            'orden' => $this->validated('orden') ?? 'nombre',
        ];
    }
}
