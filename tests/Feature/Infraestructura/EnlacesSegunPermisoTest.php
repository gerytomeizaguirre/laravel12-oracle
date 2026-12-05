<?php

namespace Tests\Feature\Infraestructura;

use App\Actions\Presupuestos\CrearPresupuesto;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Enums\FacultadEconomica;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\PresupuestoAnual;
use App\Models\Proyecto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoInfraestructuraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Las vistas solo enlazan páginas que el usuario puede abrir: ni un 403 por falta de permiso ni un 404 por un
 * listado de gastos o pagos de una orden sin presupuesto. Se recorre la demostración con sus cuentas activas.
 */
class EnlacesSegunPermisoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['demo.seed_autorizado' => true]);
        $this->travelTo(CarbonImmutable::create(2026, 12, 2, 9, 0, 0, Operacion::ZONA));
        $this->seed(DemoInfraestructuraSeeder::class);
    }

    /** @return Collection<int, User> */
    private function cuentas(): Collection
    {
        return User::query()->where('email', 'like', '%@demo.sigo')->where('activo', true)->orderBy('id')->get();
    }

    /** Sesión nueva por cuenta: la sesión guarda la huella de la contraseña y no se comparte entre usuarios. */
    private function comoUsuario(User $usuario): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($usuario);
    }

    private function pagina(User $usuario, string $url): string
    {
        $respuesta = $this->get($url);
        $this->assertSame(200, $respuesta->status(), "{$usuario->email} {$url} → ".$respuesta->headers->get('Location'));

        return (string) $respuesta->getContent();
    }

    /** Comprueba cada enlace de la página contra el permiso o la existencia del destino. */
    private function revisarEnlaces(User $usuario, string $html, string $contexto): void
    {
        preg_match_all('~href="([^"#]+)~', $html, $m);
        foreach (array_unique($m[1]) as $href) {
            $ruta = (string) parse_url(html_entity_decode($href), PHP_URL_PATH);
            if (preg_match('~^/proyectos/(\d+)/obra$~', $ruta, $id)) {
                $this->assertTrue($usuario->can('view', Proyecto::query()->findOrFail($id[1])), "$contexto enlaza $ruta sin permiso");
            } elseif (preg_match('~^/mantenimientos/(\d+)$~', $ruta, $id)) {
                $this->assertTrue($usuario->can('view', Mantenimiento::withTrashed()->findOrFail($id[1])), "$contexto enlaza $ruta sin permiso");
            } elseif (preg_match('~^/areas/(\d+)$~', $ruta, $id)) {
                $this->assertTrue($usuario->can('view', Area::query()->findOrFail($id[1])), "$contexto enlaza $ruta sin permiso");
            } elseif (preg_match('~^/operaciones/(\d+)/presupuesto/(?:gastos|pagos)$~', $ruta, $id)) {
                $this->assertTrue(Presupuesto::query()->where('operacion_id', $id[1])->exists(), "$contexto enlaza $ruta sin presupuesto (404)");
            }
        }
    }

    public function test_presupuesto_anual_e_infraestructura_solo_enlazan_lo_que_el_usuario_puede_ver(): void
    {
        $ocultosObra = 0;
        $ocultosArea = 0;
        foreach ($this->cuentas() as $usuario) {
            $this->comoUsuario($usuario);
            foreach (PresupuestoAnual::query()->with('movimientos.proyecto')->get() as $presupuesto) {
                if (! $usuario->can('view', $presupuesto)) {
                    continue;
                }
                $html = $this->pagina($usuario, route('presupuestos-anuales.show', $presupuesto));
                $this->revisarEnlaces($usuario, $html, "{$usuario->email} en presupuesto {$presupuesto->anio}");
                $ocultosObra += $presupuesto->movimientos->filter(fn ($mov) => $mov->proyecto && ! $usuario->can('view', $mov->proyecto))->count();
            }
            foreach (InfraestructuraCritica::query()->with('area')->get() as $infraestructura) {
                if (! $usuario->can('view', $infraestructura)) {
                    continue;
                }
                $html = $this->pagina($usuario, route('infraestructuras.show', $infraestructura));
                $this->revisarEnlaces($usuario, $html, "{$usuario->email} en infraestructura {$infraestructura->id}");
                if ($infraestructura->area && ! $usuario->can('view', $infraestructura->area)) {
                    $ocultosArea++;
                    // El nombre del área se sigue mostrando, solo sin enlace.
                    $this->assertStringContainsString(e($infraestructura->area->nombre), $html);
                }
            }
        }
        // La demostración contiene los casos que antes producían 403: el recorrido no es vacío.
        $this->assertGreaterThan(0, $ocultosObra);
        $this->assertGreaterThan(0, $ocultosArea);
    }

    public function test_proyecto_y_conciliacion_no_enlazan_gastos_ni_pagos_de_una_orden_sin_presupuesto(): void
    {
        // La demostración no crea presupuestos de orden: se crea uno con la acción oficial para cubrir ambos casos.
        $laura = User::query()->where('email', 'supervisor@demo.sigo')->firstOrFail();
        $conOrden = Proyecto::query()->with('operacion')->get()->first(fn (Proyecto $p) => ! $p->operacion->estado->terminal()
            && $laura->supervisaArea((int) $p->operacion->area_id));
        $this->assertNotNull($conOrden);
        app(GestionarDesignacionEconomica::class)->designar(User::query()->where('email', 'admin@demo.sigo')->firstOrFail(), [
            'user_id' => $laura->id, 'facultad' => FacultadEconomica::Gestor->value, 'area_id' => $conOrden->operacion->area_id,
            'proceso_id' => $conOrden->operacion->proceso_id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Designación explícita de la prueba de enlaces.',
        ]);
        $this->assertTrue($laura->can('gestionarPresupuesto', $conOrden->operacion));
        app(CrearPresupuesto::class)->ejecutar($laura, $conOrden->operacion, ['moneda_id' => Moneda::query()->firstOrFail()->id,
            'justificacion' => null, 'token_envio' => (string) Str::uuid()]);
        $sinPresupuesto = 0;
        $conPresupuesto = 0;
        foreach ($this->cuentas() as $usuario) {
            $this->comoUsuario($usuario);
            foreach (Proyecto::query()->with('operacion')->get() as $proyecto) {
                if (! $usuario->can('view', $proyecto) || ! $usuario->can('verDetalleEconomico', $proyecto->operacion)) {
                    continue;
                }
                $tiene = Presupuesto::query()->where('operacion_id', $proyecto->operacion_id)->exists();
                $html = $this->pagina($usuario, route('proyectos.show', $proyecto));
                $this->revisarEnlaces($usuario, $html, "{$usuario->email} en proyecto {$proyecto->codigo}");
                if ($tiene) {
                    $conPresupuesto++;
                    $this->assertStringContainsString(route('operaciones.presupuesto.gastos.index', $proyecto->operacion), $html);
                } else {
                    $sinPresupuesto++;
                }
                $html = $this->pagina($usuario, route('operaciones.conciliacion.show', $proyecto->operacion));
                $this->revisarEnlaces($usuario, $html, "{$usuario->email} en conciliación de {$proyecto->operacion->codigo}");
            }
        }
        $this->assertGreaterThan(0, $sinPresupuesto);
        $this->assertGreaterThan(0, $conPresupuesto);
    }
}
