<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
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
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) {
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
            ]);
        });
        $app->make(Kernel::class)->bootstrap();

        if ($app['config']->get('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Las pruebas requieren SQLite en memoria.');
        }

        return $app;
    }
}
