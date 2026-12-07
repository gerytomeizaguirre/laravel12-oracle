<?php

namespace Tests\Feature\Reportes;

use App\Actions\Inventario\RegistrarMovimientoMaterial;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\RegistroTiempo;
use App\Models\User;
use App\Support\Reportes\CatalogoReportes;
use App\Support\Reportes\ResolverFiltrosReporte;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoInfraestructuraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Barrido de la reportería con los datos de demostración (más inventario, tiempo y un correctivo finalizado): cada
 * informe disponible para cada cuenta abre su vista previa y produce un PDF y un XLSX reales. El Supervisor titular y
 * el Administrador ven filas en cada informe con datos de su alcance.
 */
class BarridoReportesTest extends TestCase
{
    use RefreshDatabase;

    public function test_cada_informe_abre_y_exporta_para_cada_cuenta(): void
    {
        $this->withoutVite();
        config(['demo.seed_autorizado' => true]);
        $this->travelTo(CarbonImmutable::create(2026, 12, 2, 9, 0, 0, Zona::ZONA));
        $this->seed(DemoInfraestructuraSeeder::class);
        $this->datosParaInformes();
        $catalogo = app(CatalogoReportes::class);
        $resumen = [];
        $conteos = [];
        $errores = [];

        foreach (User::query()->where('activo', true)->orderBy('rol')->orderBy('id')->get() as $usuario) {
            $disponibles = $catalogo->disponiblesPara($usuario);
            foreach ($disponibles as $reporte) {
                $clave = $reporte->clave();
                $vista = $this->como($usuario)->get(route('reportes.index', ['reporte' => $clave]));
                if ($vista->status() !== 200) {
                    $errores[] = "{$usuario->email} {$clave} vista {$vista->status()} ".$vista->headers->get('Location');

                    continue;
                }
                $filas = $reporte->contar($usuario, app(ResolverFiltrosReporte::class)->resolver($reporte, $usuario, []));
                foreach (['pdf', 'xlsx'] as $formato) {
                    $r = $this->como($usuario)->get(route('reportes.exportar', ['reporte' => $clave, 'formato' => $formato]));
                    if ($r->status() !== 200) {
                        $errores[] = "{$usuario->email} {$clave} {$formato} {$r->status()}";

                        continue;
                    }
                    $contenido = (string) $r->getContent();
                    if ($formato === 'pdf' && ! str_starts_with($contenido, '%PDF')) {
                        $errores[] = "{$usuario->email} {$clave} pdf no válido";
                    }
                    if ($formato === 'xlsx') {
                        $archivo = tempnam(sys_get_temp_dir(), 'xlsx');
                        file_put_contents($archivo, $contenido);
                        $zip = new ZipArchive;
                        if ($zip->open($archivo) !== true || $zip->locateName('xl/worksheets/sheet1.xml') === false) {
                            $errores[] = "{$usuario->email} {$clave} xlsx no válido";
                        } else {
                            $zip->close();
                        }
                        @unlink($archivo);
                    }
                }
                $conteos[$usuario->email][$clave] = $filas;
                $resumen[] = sprintf('%-13s %-26s %-14s %5d filas', $usuario->rol, $usuario->email, $clave, $filas);
            }
            if ($disponibles === []) {
                $resumen[] = sprintf('%-13s %-26s (sin informes disponibles)', $usuario->rol, $usuario->email);
            }
        }

        // Informe PDF de un activo y matriz de mantenimiento, con una cuenta de cada rol.
        $activo = Activo::query()->orderBy('id')->firstOrFail();
        foreach (User::query()->where('activo', true)->orderBy('id')->get()->unique('rol') as $usuario) {
            foreach ([route('activos.informe', $activo), route('matriz-mantenimiento.index'), route('matriz-mantenimiento.descargar')] as $url) {
                $r = $this->como($usuario)->get($url);
                if (! in_array($r->status(), [200, 403], true)) {
                    $errores[] = "{$usuario->email} {$url} {$r->status()} ".$r->headers->get('Location');
                }
                $resumen[] = sprintf('%-13s %-26s %s -> %d', $usuario->rol, $usuario->email, parse_url($url, PHP_URL_PATH), $r->status());
            }
        }

        fwrite(STDERR, PHP_EOL.implode(PHP_EOL, $resumen).PHP_EOL);
        $this->assertSame([], $errores, implode(PHP_EOL, $errores));
        // Un resultado vacío explica el período y ofrece ampliarlo; los períodos rápidos están siempre a mano.
        $sinDatos = User::query()->where('email', 'supervisor2@demo.sigo')->firstOrFail();
        $this->como($sinDatos)->get(route('reportes.index', ['reporte' => 'inventario']))->assertOk()
            ->assertSee('data-reporte-vacio', false)->assertSee('data-periodos-rapidos', false)->assertSee('Últimos 3 meses');
        foreach (['supervisor@demo.sigo', 'admin@demo.sigo'] as $correo) {
            foreach (['mantenimiento', 'tickets', 'inventario', 'tiempo', 'confiabilidad'] as $clave) {
                if (isset($conteos[$correo][$clave])) {
                    $this->assertGreaterThan(0, $conteos[$correo][$clave], "{$correo} {$clave} sin filas");
                }
            }
        }
    }

    private function como(User $usuario): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($usuario);
    }

    /** Movimiento de inventario, tiempo trabajado y un correctivo finalizado en la infraestructura del Supervisor demo. */
    private function datosParaInformes(): void
    {
        $supervisor = User::query()->where('email', 'supervisor@demo.sigo')->firstOrFail();
        $infraestructura = InfraestructuraCritica::query()->whereHas('supervisores', fn ($q) => $q->whereKey($supervisor->id))->orderBy('id')->firstOrFail();
        $material = new Material;
        $material->forceFill(['codigo' => 'BAR-01', 'nombre' => 'Batería de respaldo', 'unidad' => 'unidades', 'infraestructura_id' => $infraestructura->id,
            'moneda_id' => Moneda::query()->orderBy('id')->firstOrFail()->id, 'existencia' => '0.000', 'activo' => true, 'version' => 1,
            'token_envio' => (string) Str::uuid(), 'creado_por_id' => $supervisor->id])->save();
        app(RegistrarMovimientoMaterial::class)->entrada($supervisor, $material, ['cantidad' => '4', 'costo_unitario' => '25.00',
            'referencia' => 'Compra inicial', 'token_envio' => (string) Str::uuid()]);

        $correctivo = Mantenimiento::query()->whereHas('activo', fn ($a) => $a->where('infraestructura_id', $infraestructura->id))
            ->orderBy('id')->firstOrFail();
        $correctivo->forceFill(['tipo' => 'correctivo', 'estado' => 'finalizado', 'finalizado_at' => now()->subDay()])->save();
        (new RegistroTiempo)->forceFill(['user_id' => $supervisor->id, 'mantenimiento_id' => $correctivo->id,
            'inicio' => now()->subDay()->subHours(2), 'fin' => now()->subDay(), 'token_envio' => (string) Str::uuid()])->save();
    }
}
