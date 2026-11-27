<?php

namespace App\Http\Requests\Operaciones;

use App\Enums\EstadoOperacion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** La transición concreta y el motivo obligatorio se validan en CambiarEstadoOperacion con la fila bloqueada. */
class CambiarEstadoOperacionSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        $usuario = $this->user();
        if ($usuario === null) {
            return false;
        }

        // M9.4: un reenvío de la cancelación sobre una orden ya cancelada responde sin cambios (no 403) a quien la gestiona.
        return $usuario->can('cambiarEstado', $this->route('operacion'))
            || ($this->input('estado') === EstadoOperacion::Cancelada->value && $usuario->can('confirmarCancelacion', $this->route('operacion')));
    }

    public function rules(): array
    {
        return [
            'estado' => ['required', 'string', Rule::enum(EstadoOperacion::class)],
            'motivo' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function destino(): EstadoOperacion
    {
        return EstadoOperacion::from($this->validated('estado'));
    }

    public function motivo(): ?string
    {
        return $this->validated('motivo');
    }
}
