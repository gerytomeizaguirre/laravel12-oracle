<?php

use App\Http\Controllers\Tickets\RectificacionTicketController;
use App\Models\Ticket;
use Illuminate\Support\Facades\Route;

Route::middleware('can:viewAny,'.Ticket::class)->prefix('tickets')->name('tickets.')
    ->controller(RectificacionTicketController::class)->whereNumber(['ticket', 'rectificacion'])->group(function () {
        Route::post('/{ticket}/rectificaciones', 'solicitar')->middleware('throttle:seguimiento')->name('rectificaciones.store');
        Route::patch('/{ticket}/rectificaciones/{rectificacion}', 'decidir')->name('rectificaciones.decidir');
    });
