<?php

namespace App\Providers;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Models\User;
use App\Queries\Operaciones\FinanzasNoDisponibles;
use App\Queries\Operaciones\IncidenciasNoDisponibles;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // M5.4: puntos de integración del cierre de órdenes. M7 y M10 sustituirán estas implementaciones,
        // que mantienen el requisito «no verificable» (la finalización sigue bloqueada).
        $this->app->bind(ControlIncidenciasOrden::class, IncidenciasNoDisponibles::class);
        $this->app->bind(ControlFinancieroOrden::class, FinanzasNoDisponibles::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());

        foreach (['perfil.ver', 'perfil.actualizar', 'perfil.contrasena', 'usuarios.administrar'] as $permiso) {
            Gate::define($permiso, fn (User $usuario) => $usuario->tienePermiso($permiso));
        }

        $respuesta = fn (Request $request, array $headers) => response()->view('errors.429', [], 429, $headers);
        RateLimiter::for('acceso', fn (Request $request) => Limit::perMinute(30)
            ->by('login-ip:'.$request->ip())->response($respuesta));
        RateLimiter::for('recuperacion', fn (Request $request) => [
            Limit::perMinute(10)->by('recuperacion-ip:'.$request->ip())->response($respuesta),
            Limit::perMinute(3)->by('recuperacion-cuenta:'.hash('sha256', mb_strtolower(trim(is_string($request->email) ? $request->email : ''))))->response($respuesta),
        ]);
        RateLimiter::for('contrasenas', fn (Request $request) => Limit::perMinute(10)
            ->by('contrasenas:'.($request->user()?->id ?? $request->ip()))->response($respuesta));
        // Notas y cargas de evidencias: límite por cuenta frente a envíos repetidos o masivos.
        RateLimiter::for('seguimiento', fn (Request $request) => Limit::perMinute(20)
            ->by('seguimiento:'.($request->user()?->id ?? $request->ip()))->response($respuesta));
        // Reservas: cada intento bloquea filas del recurso; se limita la frecuencia por cuenta.
        RateLimiter::for('reservas', fn (Request $request) => Limit::perMinute(30)
            ->by('reservas:'.($request->user()?->id ?? $request->ip()))->response($respuesta));
    }
}
