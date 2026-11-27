<?php

namespace App\Http\Requests\Presupuestos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M10.1: alta de moneda (código ISO 4217 de tres letras) o categoría presupuestaria. Solo Administrador. */
class CatalogoPresupuestarioSolicitud extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['codigo' => mb_strtoupper(trim((string) $this->input('codigo')))]);
    }

    public function authorize(): bool
    {
        return $this->user()?->can('presupuestos.administrar') ?? false;
    }

    public function rules(): array
    {
        $moneda = $this->input('tipo') === 'moneda';

        return [
            'tipo' => ['required', Rule::in(['moneda', 'categoria'])],
            'codigo' => ['required', 'string', $moneda ? 'regex:/^[A-Z]{3}$/' : 'regex:/^[A-Z0-9][A-Z0-9_-]{0,19}$/',
                Rule::unique($moneda ? 'monedas' : 'categorias_presupuestarias', 'codigo')],
            'nombre' => ['required', 'string', 'min:2', $moneda ? 'max:60' : 'max:100'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'activo' => ['prohibited'], 'creado_por_id' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['codigo.regex' => $this->input('tipo') === 'moneda'
            ? 'Usa el código ISO 4217 de tres letras (por ejemplo, el de la moneda institucional).'
            : 'Usa hasta 20 letras mayúsculas, dígitos, guion o guion bajo.'];
    }

    public function attributes(): array
    {
        return ['codigo' => 'código', 'descripcion' => 'descripción'];
    }
}
