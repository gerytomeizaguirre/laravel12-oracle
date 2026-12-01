<?php

use App\Http\Controllers\Tickets\CicloTicketController;
use App\Models\Ticket;
use Illuminate\Support\Facades\Route;

// B-19 y B-20 (D-07 §4.2 y §4.4.2): reapertura por el solicitante y cierre sin intervención. La facultad efectiva
// (solicitante y plazo; Supervisor del proceso activo) la comprueban TicketPolicy y las acciones con el ticket bloqueado.
Route::middleware(['can:viewAny,'.Ticket::class, 'throttle:seguimiento'])->prefix('tickets')->name('tickets.')
    ->controller(CicloTicketController::class)->whereNumber('ticket')->group(function () {
        Route::post('/{ticket}/cierre-sin-intervencion', 'proponerCierre')->name('cierre-sin-intervencion.store');
        Route::post('/{ticket}/reaperturas', 'solicitarReapertura')->name('reaperturas.store');
    });
