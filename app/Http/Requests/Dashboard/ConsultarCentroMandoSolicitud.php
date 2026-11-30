<?php

namespace App\Http\Requests\Dashboard;

use App\Queries\Dashboard\CentroMando;
use Illuminate\Foundation\Http\FormRequest;

/** Filtros del centro de mando: área y proceso de la cuenta (se validan contra su alcance) y período civil. */
class ConsultarCentroMandoSolicitud extends FormRequest
{
    public const DIAS_MAXIMOS = 366;

    public function authorize(): bool
    {
        // Además, cada población aplica su propio alcance (visiblePara).
        return CentroMando::disponiblePara($this->user());
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'area' => ['nullable', 'integer', 'min:1'],
            'proceso' => ['nullable', 'integer', 'min:1'],
            'desde' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:2100-12-31', 'after_or_equal:desde'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'desde.date_format' => 'Indica la fecha inicial con el formato AAAA-MM-DD.',
            'hasta.date_format' => 'Indica la fecha final con el formato AAAA-MM-DD.',
            'hasta.after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
        ];
    }
}
