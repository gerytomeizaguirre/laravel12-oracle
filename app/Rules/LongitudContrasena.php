<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class LongitudContrasena implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // bcrypt limita bytes, no caracteres; evitar truncamiento y errores con Unicode.
        if (is_string($value) && strlen($value) > 72) {
            $fail('La contraseña es demasiado larga; usa como máximo 72 bytes (los caracteres especiales pueden ocupar más de uno).');
        }
    }
}
