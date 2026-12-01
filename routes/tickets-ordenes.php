<?php

use App\Http\Controllers\Tickets\VinculoTicketOrdenController;
use App\Models\Ticket;
use Illuminate\Support\Facades\Route;

// B-13: asociación verificable de tickets con órdenes generales y preventivas (D-07 §4.1).
// Se incluye dentro del grupo autenticado y con cuenta activa de web.php.
Route::middleware(['can:viewAny,'.Ticket::class, 'throttle:seguimiento'])->whereNumber('ticket')
    ->controller(VinculoTicketOrdenController::class)->group(function () {
        Route::post('/tickets/{ticket}/orden', 'store')->name('tickets.orden.store');
        Route::delete('/tickets/{ticket}/orden', 'destroy')->name('tickets.orden.destroy');
    });
