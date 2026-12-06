<?php

namespace App\Providers;

use App\Contracts\Operaciones\ControlFinancieroOrden;
use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Contracts\Proyectos\ControlConformidadEntregables;
use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Contracts\Proyectos\IndicadoresFinancierosProyecto;
use App\Enums\Rol;
use App\Models\ReasignacionPresupuesto;
use App\Models\User;
use App\Queries\Medicion\CatalogoVariables;
use App\Queries\Operaciones\IncidenciasSinVinculo;
use App\Queries\Presupuestos\ControlFinancieroCierre;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Queries\Proyectos\FinanzasProyectoNoDisponibles;
use App\Queries\Proyectos\PreparacionModalidadProyecto;
use App\Support\Mantenimientos\AvisosTareas;
use App\Support\Organizacion\AlcanceInfraestructura;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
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
        $this->app->bind(ControlIncidenciasOrden::class, IncidenciasSinVinculo::class);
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

        // Versión reducida, etapa 6: finanzas por infraestructura. El Administrador no ve importes.
        Gate::define('finanzas.ver', fn (User $u) => $u->puedeAcceder() && ($u->rolDefinido() === Rol::Auditor
            || ($u->rolDefinido() === Rol::Supervisor && ($u->supervisor_financiero || app(AlcanceInfraestructura::class)->gestionadas($u) !== []))));
        Gate::define('finanzas.gestionar', fn (User $u) => $u->puedeAcceder() && $u->rolDefinido() === Rol::Supervisor && (bool) $u->supervisor_financiero);
        Gate::define('finanzas.decidirReasignacion', fn (User $u, ReasignacionPresupuesto $r) => $u->puedeAcceder() && ! $u->supervisor_financiero
            && app(AlcanceInfraestructura::class)->gestiona($u, (int) $r->origen_infraestructura_id));

        // Avisos internos de tareas pendientes de hoy y atrasadas al iniciar sesión (idempotentes; nunca bloquean el acceso).
        Event::listen(Login::class, function (Login $evento): void {
            if ($evento->user instanceof User) {
                try {
                    app(AvisosTareas::class)->sincronizar($evento->user);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });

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
        // Reporte público por QR (sin sesión): consultas y envíos con claves distintas por IP.
        RateLimiter::for('reporte-publico-consulta', fn (Request $request) => Limit::perMinute(30)->by('rp-consulta:'.$request->ip())->response($respuesta));
        RateLimiter::for('reporte-publico-envio', fn (Request $request) => [
            Limit::perMinute(3)->by('rp-envio-min:'.$request->ip())->response($respuesta),
            Limit::perHour(10)->by('rp-envio-hora:'.$request->ip())->response($respuesta),
        ]);
        // M11.3: generar PDF/XLSX consume CPU y memoria; se limita la frecuencia de descargas por cuenta.
        RateLimiter::for('reportes', fn (Request $request) => Limit::perMinute(30)
            ->by('reportes:'.($request->user()?->id ?? $request->ip()))->response($respuesta));
    }
}
