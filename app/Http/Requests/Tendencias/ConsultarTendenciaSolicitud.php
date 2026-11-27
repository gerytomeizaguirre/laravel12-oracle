<?php

namespace App\Http\Requests\Tendencias;

use App\Support\Tendencias\CatalogoTendencias;
use App\Support\Tendencias\Periodo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** M11.4: formato de los parámetros de /tendencias. El alcance (área, proceso) se resuelve después con visiblePara. */
class ConsultarTendenciaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'grupo' => ['nullable', 'string', Rule::in(array_keys(CatalogoTendencias::GRUPOS))],
            'granularidad' => ['nullable', 'string', Rule::in(array_keys(Periodo::GRANULARIDADES))],
            'desde' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'grupo.in' => 'El grupo de indicadores no existe.',
            'granularidad.in' => 'La agrupación debe ser semanal, mensual o trimestral.',
            '*.date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            '*.after_or_equal' => 'La fecha debe estar entre 2000 y 2099.',
            '*.before_or_equal' => 'La fecha debe estar entre 2000 y 2099.',
            '*.integer' => 'El filtro no es válido.',
            '*.min' => 'El filtro no es válido.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('tendencias.index');
    }
}
