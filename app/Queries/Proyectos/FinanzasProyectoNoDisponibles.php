<?php

namespace App\Queries\Proyectos;

use App\Contracts\Proyectos\IndicadoresFinancierosProyecto;
use App\Models\Proyecto;

class FinanzasProyectoNoDisponibles implements IndicadoresFinancierosProyecto
{
    public function para(Proyecto $proyecto): array
    {
        return ['porcentaje' => null, 'detalle' => 'Avance financiero no disponible — M10 pendiente.'];
    }
}
