<?php

use App\Models\Operacion;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// M6.2: integración preparada, NO activa. La tarea solo corre si config('mantenimiento.programacion_automatica')
// es true (valor fijo false en config/mantenimiento.php) y si el servidor ejecuta `schedule:run`, lo que no está
// configurado en ningún entorno. withoutOverlapping evita ejecuciones solapadas en el mismo servidor; la
// idempotencia real la garantizan las restricciones de base de datos.
Schedule::command('sigo:programar-mantenimiento')
    ->dailyAt('05:30')->timezone(Operacion::ZONA)
    ->withoutOverlapping()
    ->when(fn (): bool => (bool) config('mantenimiento.programacion_automatica'));

// Versión reducida, etapa 8: riesgo predictivo diario (Python). Solo abre avisos; nunca crea mantenimientos.
Schedule::command('prediccion:avisos')->dailyAt('06:00')->timezone(Operacion::ZONA)->withoutOverlapping();
