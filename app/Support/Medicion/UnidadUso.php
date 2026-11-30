<?php

namespace App\Support\Medicion;

use App\Queries\Medicion\CatalogoVariables;

/**
 * D-03 §2.2: unidad de uso de una periodicidad. Sustituye al antiguo enum de una sola unidad por un valor respaldado
 * por el catálogo `variables_medicion` y conserva su interfaz (`value`, `etiqueta()`, `maximo()`), de modo que
 * plantillas (F1.3) y planes (M6.1) existentes siguen funcionando con el mismo código estable. Una instancia por
 * código (como los casos de un enum), para que las comparaciones por identidad sigan siendo válidas.
 */
final class UnidadUso implements \JsonSerializable, \Stringable
{
    public const MAXIMO = 1000000;

    /** @var array<string, self> */
    private static array $instancias = [];

    private function __construct(public readonly string $value) {}

    public static function de(string $codigo): self
    {
        return self::$instancias[$codigo] ??= new self($codigo);
    }

    public function maximo(): int
    {
        return self::MAXIMO;
    }

    /** «horas de funcionamiento» conserva el texto de F1.3; otras variables usan su unidad (p. ej., «km»). */
    public function etiqueta(int $cantidad = 2): string
    {
        if ($this->value === 'horas_funcionamiento') {
            return $cantidad === 1 ? 'hora de funcionamiento' : 'horas de funcionamiento';
        }
        $variable = app(CatalogoVariables::class)->porCodigo($this->value);

        return $variable?->unidad ?? $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
