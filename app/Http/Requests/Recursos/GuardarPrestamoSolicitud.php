<?php

namespace App\Http\Requests\Recursos;

use App\Enums\Rol;
use App\Models\Operacion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarPrestamoSolicitud extends FormRequest
{
    protected $errorBag = 'prestamo';

    public function authorize(): bool
    {
        return $this->user()?->rolDefinido() === Rol::Supervisor && $this->user()->activo;
    }

    public function rules(): array
    {
        return [
            'codigo_recurso' => ['required', 'string', 'max:30'],
            'operacion_id' => ['required', 'integer', Rule::exists('operaciones', 'id')],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000000'],
            'inicio' => ['required', 'date_format:Y-m-d\TH:i'],
            'fin' => ['required', 'date_format:Y-m-d\TH:i', 'after:inicio'],
            'finalidad' => ['required', 'string', 'min:10', 'max:500'],
            'token_envio' => ['required', 'uuid'],
            'estado' => ['prohibited'],
            'solicitante_id' => ['prohibited'],
            'aprobador_id' => ['prohibited'],
        ];
    }

    public function datos(): array
    {
        $instante = fn (string $campo) => CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $this->validated($campo), Operacion::ZONA)->utc();

        return [
            'codigo_recurso' => trim($this->validated('codigo_recurso')),
            'operacion_id' => (int) $this->validated('operacion_id'),
            'cantidad' => (int) $this->validated('cantidad'),
            'inicio' => $instante('inicio'),
            'fin' => $instante('fin'),
            'finalidad' => trim($this->validated('finalidad')),
            'token_envio' => $this->validated('token_envio'),
        ];
    }
}
