<?php

namespace App\Contracts\Proyectos;

use App\Models\Proyecto;

interface IndicadoresFinancierosProyecto
{
    /** @return array{porcentaje:?float, detalle:string} */
    public function para(Proyecto $proyecto): array;
}
