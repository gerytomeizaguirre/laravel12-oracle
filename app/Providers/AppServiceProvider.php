<?php

namespace App\Providers;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Contracts\Proyectos\ControlConformidadEntregables;
use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Contracts\Proyectos\IndicadoresFinancierosProyecto;
use App\Models\User;
use App\Queries\Medicion\CatalogoVariables;
use App\Queries\Operaciones\IncidenciasDeOrden;
use App\Queries\Presupuestos\ControlFinancieroCierre;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Queries\Proyectos\FinanzasProyectoNoDisponibles;
use App\Queries\Proyectos\PreparacionModalidadProyecto;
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
        // M7.4 comprueba únicamente tickets vinculados expresamente.
        $this->app->bind(ControlIncidenciasOrden::class, IncidenciasDeOrden::class);
        // B-08: M10 acredita el requisito financiero con un cierre confirmado por un conciliador independiente.
        $this->app->bind(ControlFinancieroOrden::class, ControlFinancieroCierre::class);
        // M8.2–M8.3: preparación contractual, operativa y de ejecutores antes de iniciar la ejecución.
        $this->app->bind(ControlPreparacionProyecto::class, PreparacionModalidadProyecto::class);
        // M8.4: conformidad individual de entregables como requisito de la recepción técnica global M5 (no la decide).
        $this->app->bind(ControlConformidadEntregables::class, ConformidadEntregablesProyecto::class);
        $this->app->bind(IndicadoresFinancierosProyecto::class, FinanzasProyectoNoDisponibles::class);
        // Fase 4 (D-03): catálogo de variables de medición, leído una vez por petición.
        $this->app->scoped(CatalogoVariables::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(fn () => Password::min(12)->mixedCase()->numbers()->symbols());

        // M10.1: los permisos de presupuestos se usan como habilidades en rutas, menú y acciones.
        foreach (['perfil.ver', 'perfil.actualizar', 'perfil.contrasena', 'usuarios.administrar', 'presupuestos.consultar', 'presupuestos.gestionar', 'presupuestos.administrar'] as $permiso) {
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
        // M11.3: generar PDF/XLSX consume CPU y memoria; se limita la frecuencia de descargas por cuenta.
        RateLimiter::for('reportes', fn (Request $request) => Limit::perMinute(30)
            ->by('reportes:'.($request->user()?->id ?? $request->ip()))->response($respuesta));
    }
}
