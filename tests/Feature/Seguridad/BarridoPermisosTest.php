<?php

namespace Tests\Feature\Seguridad;

use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoInfraestructuraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Rutas;
use Tests\TestCase;

/**
 * Barrido de permisos por rol con los datos de demostración: ninguna pantalla responde con error 500, y el Auditor
 * (solo lectura) no logra ninguna escritura. Imprime la matriz de acceso a las pantallas principales para revisarla.
 */
class BarridoPermisosTest extends TestCase
{
    use RefreshDatabase;

    private const MODELOS = [
        'activo' => 'activos', 'infraestructura' => 'infraestructuras_criticas', 'mantenimiento' => 'mantenimientos', 'tarea' => 'tareas_trabajo',
        'ticket' => 'tickets', 'material' => 'materiales', 'usuario' => 'users', 'user' => 'users', 'proyecto' => 'proyectos_infraestructura',
        'proveedor' => 'proveedores', 'solicitud' => 'solicitudes_compra', 'orden' => 'ordenes_compra', 'reporte' => 'reportes_publicos',
        'aviso' => 'avisos_riesgo', 'medidor' => 'medidores', 'almacen' => 'almacenes', 'presupuesto' => 'presupuestos_anuales',
        'sustitucion' => 'sustituciones_supervisor', 'tipo' => 'tipos_activo', 'moneda' => 'monedas',
    ];

    public function test_matriz_de_acceso_por_rol(): void
    {
        $this->withoutVite();
        config(['demo.seed_autorizado' => true]);
        $this->travelTo(CarbonImmutable::create(2026, 12, 2, 9, 0, 0, Zona::ZONA));
        $this->seed(DemoInfraestructuraSeeder::class);
        $cuentas = [
            'Administrador' => 'admin@demo.sigo', 'Supervisor' => 'supervisor@demo.sigo', 'Financiero' => 'financiero@demo.sigo',
            'Operador' => 'operador@demo.sigo', 'Auditor' => 'auditor@demo.sigo',
        ];
        $errores = [];
        $matriz = [];
        foreach ($this->rutas('GET') as [$nombre, $url]) {
            foreach ($cuentas as $rol => $correo) {
                $estado = $this->como(User::query()->where('email', $correo)->firstOrFail())->get($url)->status();
                $matriz[$nombre][$rol] = $estado;
                if ($estado >= 500) {
                    $errores[] = "{$rol} GET {$nombre} ({$url}) → {$estado}";
                }
            }
        }

        // El Auditor no escribe: ninguna petición de escritura cambia datos ni deja un evento de auditoría de negocio.
        $auditor = User::query()->where('email', 'auditor@demo.sigo')->firstOrFail();
        $antes = $this->huella();
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $metodo) {
            foreach ($this->rutas($metodo) as [$nombre, $url]) {
                $estado = $this->como($auditor)->call($metodo, $url, ['_token' => csrf_token()])->status();
                if ($estado >= 500) {
                    $errores[] = "Auditor {$metodo} {$nombre} → {$estado}";
                }
            }
        }
        $despues = $this->huella();
        foreach ($antes as $tabla => $conteo) {
            if ($despues[$tabla] !== $conteo) {
                $errores[] = "El Auditor cambió {$tabla}: {$conteo} → {$despues[$tabla]}";
            }
        }

        $lineas = [sprintf('%-48s %s', 'Pantalla', implode(' ', array_map(fn ($r) => str_pad(mb_substr($r, 0, 5), 5), array_keys($cuentas))))];
        foreach ($matriz as $nombre => $estados) {
            $lineas[] = sprintf('%-48s %s', mb_substr($nombre, 0, 48), implode(' ', array_map(fn ($e) => str_pad((string) $e, 5), $estados)));
        }
        fwrite(STDERR, PHP_EOL.implode(PHP_EOL, $lineas).PHP_EOL);
        $this->assertSame([], $errores, implode(PHP_EOL, $errores));

        // Reglas del diseño que el barrido debe confirmar.
        $esperado = [
            ['solicitudes-compra.create', 'Operador', 200], ['solicitudes-compra.create', 'Supervisor', 403],
            ['mantenimientos.create', 'Supervisor', 200], ['mantenimientos.create', 'Financiero', 403], ['mantenimientos.create', 'Operador', 403],
            ['usuarios.index', 'Administrador', 200], ['usuarios.index', 'Supervisor', 403], ['usuarios.index', 'Auditor', 403],
            ['finanzas.index', 'Administrador', 403], ['finanzas.index', 'Operador', 403], ['finanzas.index', 'Financiero', 200],
            ['presupuestos-anuales.create', 'Financiero', 200], ['presupuestos-anuales.create', 'Supervisor', 403],
            ['organizacion.index', 'Supervisor', 403], ['organizacion.index', 'Administrador', 200],
            ['reportes-qr.index', 'Operador', 403], ['tickets.create', 'Auditor', 403], ['activos.create', 'Supervisor', 403],
        ];
        foreach ($esperado as [$pantalla, $rol, $estado]) {
            $this->assertSame($estado, $matriz[$pantalla][$rol] ?? null, "{$rol} en {$pantalla}");
        }
    }

    private function como(User $usuario): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($usuario);
    }

    /** @return list<array{0: string, 1: string}> rutas con nombre del método dado, con sus parámetros resueltos al primer registro. */
    private function rutas(string $metodo): array
    {
        $salida = [];
        foreach (Rutas::getRoutes() as $ruta) {
            /** @var Route $ruta */
            $nombre = $ruta->getName();
            if ($nombre === null || ! in_array($metodo, $ruta->methods(), true) || ! in_array('auth', $ruta->gatherMiddleware(), true)
                || str_starts_with($nombre, 'logout') || str_contains($nombre, 'cerrar-sesion') || str_contains($nombre, 'sesion')) {
                continue;
            }
            $parametros = [];
            foreach ($ruta->parameterNames() as $parametro) {
                $tabla = self::MODELOS[$parametro] ?? null;
                $id = $tabla ? DB::table($tabla)->orderBy('id')->value('id') : null;
                if ($id === null) {
                    continue 2;
                }
                $parametros[$parametro] = $id;
            }
            try {
                $salida[] = [$nombre, route($nombre, $parametros)];
            } catch (\Throwable) {
            }
        }

        return $salida;
    }

    /** @return array<string, int> conteo de filas de las tablas de negocio. */
    private function huella(): array
    {
        $tablas = array_values(array_diff(array_map(fn ($t) => is_array($t) ? $t['name'] : $t, \Illuminate\Support\Facades\Schema::getTableListing()),
            ['sessions', 'cache', 'cache_locks', 'jobs', 'failed_jobs', 'job_batches', 'migrations', 'notifications', 'password_reset_tokens']));
        $huella = [];
        foreach ($tablas as $tabla) {
            $huella[$tabla] = DB::table($tabla)->count();
        }

        return $huella;
    }
}
