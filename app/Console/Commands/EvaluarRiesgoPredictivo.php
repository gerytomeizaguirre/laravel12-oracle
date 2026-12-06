<?php

namespace App\Console\Commands;

use App\Actions\Mantenimientos\GestionAvisosRiesgo;
use Illuminate\Console\Command;

/** Versión reducida, etapa 8: evalúa con Python el riesgo predictivo de todos los medidores con umbral. */
class EvaluarRiesgoPredictivo extends Command
{
    protected $signature = 'prediccion:avisos';

    protected $description = 'Evalúa la tendencia de las lecturas de cada medidor y abre avisos de riesgo predictivo';

    public function handle(GestionAvisosRiesgo $avisos): int
    {
        $abiertos = $avisos->evaluarTodos();
        $this->info("Avisos de riesgo abiertos: {$abiertos}.");

        return self::SUCCESS;
    }
}
