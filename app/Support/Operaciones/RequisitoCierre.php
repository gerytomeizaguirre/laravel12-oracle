<?php

namespace App\Support\Operaciones;

use App\Enums\EstadoRequisito;

/** M5.4: un requisito de recepción o de cierre con su estado y una explicación concreta para la ficha. */
final readonly class RequisitoCierre
{
    public function __construct(
        public string $clave,
        public string $etiqueta,
        public EstadoRequisito $estado,
        public string $detalle,
    ) {}

    public function cumplido(): bool
    {
        return $this->estado === EstadoRequisito::Cumplido;
    }
}
