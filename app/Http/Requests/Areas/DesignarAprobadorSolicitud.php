<?php

namespace App\Http\Requests\Areas;

use Illuminate\Foundation\Http\FormRequest;

/** Que la cuenta sea un supervisor activo a cargo del área se comprueba en GestionarAprobadorArea con filas bloqueadas. */
class DesignarAprobadorSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('gestionarAprobadores', $this->route('area')) ?? false;
    }

    public function rules(): array
    {
        return ['user_id' => ['required', 'integer', 'min:1']];
    }

    public function usuarioId(): int
    {
        return (int) $this->validated('user_id');
    }
}
