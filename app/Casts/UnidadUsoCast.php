<?php

namespace App\Casts;

use App\Support\Medicion\UnidadUso;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** Guarda el código estable de la variable de uso; lo expone como UnidadUso. No consulta la base al leer. */
class UnidadUsoCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?UnidadUso
    {
        return $value === null || $value === '' ? null : UnidadUso::de((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return match (true) {
            $value === null || $value === '' => null,
            $value instanceof UnidadUso => $value->value,
            default => (string) $value,
        };
    }
}
