<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Fecha de calendario sin hora ni zona (inicio, fecha límite). Se guarda como `Y-m-d` en SQLite
 * y en columnas DATE de MySQL, para que las comparaciones con fechas `Y-m-d` sean exactas en ambos motores.
 *
 * @implements CastsAttributes<CarbonImmutable, string>
 */
class FechaCalendario implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::createFromFormat('!Y-m-d', substr((string) $value, 0, 10));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }

        throw new InvalidArgumentException("La fecha de {$key} debe tener el formato AAAA-MM-DD.");
    }
}
