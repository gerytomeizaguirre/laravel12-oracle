<?php

use App\Models\Operacion;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Versión reducida, etapa 8: riesgo predictivo diario (Python). Solo abre avisos; nunca crea mantenimientos.
Schedule::command('prediccion:avisos')->dailyAt('06:00')->timezone(Operacion::ZONA)->withoutOverlapping();
