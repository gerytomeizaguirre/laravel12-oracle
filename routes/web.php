<?php

use Illuminate\Support\Facades\Route;


Route::get('/', function () {
    return view('welcome');
});

Route::get('/verificacion-github', function () {
    return response(
        'Laravel 12 - GitHub + Dploy - Version 3 OK',
        200
    )->header('Content-Type', 'text/plain');
});
