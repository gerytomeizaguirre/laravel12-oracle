<?php

use App\Http\Controllers\Tickets\PoliticaSlaController;
use Illuminate\Support\Facades\Route;

// Plazos de atención (SLA, D-34 provisional). Incluido dentro del grupo auth + cuenta.activa + auth.session de routes/web.php.
Route::middleware('can:viewAny,App\Models\PoliticaSla')->group(function () {
    Route::get('/politicas-sla', [PoliticaSlaController::class, 'index'])->name('politicas-sla.index');
    Route::post('/politicas-sla', [PoliticaSlaController::class, 'store'])->name('politicas-sla.store');
});
