<?php

namespace Tests\Feature\Infraestructura;

use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\ProyectoInfraestructura;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoInfraestructuraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Las vistas solo enlazan páginas que el usuario puede abrir: ni un 403 por falta de permiso ni un 404. Se recorre la demostración con sus cuentas activas.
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
            if (preg_match('~^/proyectos-infraestructura/(\d+)$~', $ruta, $id)) {
                $this->assertTrue($usuario->can('view', ProyectoInfraestructura::query()->findOrFail($id[1])), "$contexto enlaza $ruta sin permiso");
            } elseif (preg_match('~^/mantenimientos/(\d+)$~', $ruta, $id)) {
                $this->assertTrue($usuario->can('view', Mantenimiento::withTrashed()->findOrFail($id[1])), "$contexto enlaza $ruta sin permiso");
            } elseif (preg_match('~^/areas/(\d+)$~', $ruta, $id)) {
                $this->assertTrue($usuario->can('view', Area::query()->findOrFail($id[1])), "$contexto enlaza $ruta sin permiso");
            }
        }
    }

    public function test_presupuesto_anual_e_infraestructura_solo_enlazan_lo_que_el_usuario_puede_ver(): void
    {
        $ocultosArea = 0;
        foreach ($this->cuentas() as $usuario) {
            $this->comoUsuario($usuario);
            foreach (PresupuestoAnual::query()->get() as $presupuesto) {
                if (! $usuario->can('view', $presupuesto)) {
                    continue;
                }
                $html = $this->pagina($usuario, route('presupuestos-anuales.show', $presupuesto));
                $this->revisarEnlaces($usuario, $html, "{$usuario->email} en presupuesto {$presupuesto->anio}");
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
        $this->assertGreaterThan(0, $ocultosArea);
    }
}
