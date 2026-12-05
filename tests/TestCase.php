<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\NullHandler;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $this->traitsUsedByTest = array_flip(class_uses_recursive(static::class));

        // Un directorio inexistente impide leer cualquier .env, incluido el del proyecto.
        $rutaEntorno = __DIR__.'/entorno-no-utilizable';
        if (file_exists($rutaEntorno)) {
            throw new \RuntimeException('El directorio de entorno de pruebas debe permanecer inexistente.');
        }
        $app->useEnvironmentPath($rutaEntorno);
        // Las variables del proceso las fija tests/bootstrap.php (y phpunit.xml): no se intenta leer ningún archivo de
        // entorno. Sin esto, Dotenv probaba `@file_get_contents` sobre la ruta inexistente y la impresora de Collision
        // (`artisan test`), que no respeta la supresión, lo mostraba como advertencia en cada prueba Feature.
        $app->instance(LoadEnvironmentVariables::class, new class extends LoadEnvironmentVariables
        {
            public function bootstrap(ApplicationContract $app): void {}
        });
        $discos = self::discosTemporales();
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) use ($discos) {
            $app['config']->set([
                'app.env' => 'testing', 'app.locale' => 'es',
                'database.default' => 'sqlite',
                'database.connections' => ['sqlite' => [
                    'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
                    'foreign_key_constraints' => true,
                ]],
                'cache.default' => 'array', 'session.driver' => 'array',
                'queue.default' => 'sync', 'mail.default' => 'array',
                'logging.default' => 'null',
                'logging.channels.sigo_correo_local' => ['driver' => 'monolog', 'handler' => NullHandler::class],
                'view.compiled' => storage_path('framework/testing/views'),
                // Discos aislados: aunque una prueba olvide Storage::fake, nada se escribe en storage/ del proyecto.
                'filesystems.disks.local.root' => $discos.'/local',
                'filesystems.disks.privado.root' => $discos.'/privado',
                'filesystems.disks.public.root' => $discos.'/public',
                // Las pruebas validan las reglas aprobadas (B-23/B-30, facultades contractuales y símbolo de la moneda de
                // cada registro); los ajustes de revisión del asesor se activan explícitamente en las pruebas que los cubren.
                'revision.administrador_gestiona_mantenimientos' => false,
                'revision.administrador_gestiona_proyectos' => false,
                'revision.administrador_gestiona_contratacion' => false,
                'revision.administrador_gestiona_inventario' => false,
                'moneda.simbolo_visible' => null,
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        if ($app['config']->get('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Las pruebas requieren SQLite en memoria.');
        }

        return $app;
    }

    /**
     * HTML del contenido principal (<main>) sin el menú lateral: para afirmar ausencias que el menú (por ejemplo,
     * «Mantenimientos» o «Presupuestos») contendría siempre.
     */
    protected function contenidoPrincipal(TestResponse $respuesta): string
    {
        $html = (string) $respuesta->getContent();
        $inicio = strpos($html, '<main');

        return $inicio === false ? $html : substr($html, $inicio, (strrpos($html, '</main>') ?: strlen($html)) - $inicio);
    }

    /**
     * Carpeta temporal propia de este proceso de PHPUnit (fuera del proyecto). Al terminar se elimina solo esa
     * carpeta, que nunca contiene archivos ajenos a las pruebas.
     */
    private static function discosTemporales(): string
    {
        static $ruta = null;
        if ($ruta === null) {
            $ruta = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'sigo-pruebas-discos-'.getmypid();
            register_shutdown_function(static function () use ($ruta): void {
                if (is_dir($ruta) && str_contains(basename($ruta), 'sigo-pruebas-discos-')) {
                    (new Filesystem)->deleteDirectory($ruta);
                }
            });
        }

        return $ruta;
    }
}
