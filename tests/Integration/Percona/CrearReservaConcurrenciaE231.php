<?php

// Arnés CLI E2.3A.1. Solo base temporal sigo_e22a_cert: no cargar .env ni usar Artisan.
// E23_DB_PASS debe estar en el entorno del proceso, nunca en argumentos ni archivos del proyecto.

use App\Actions\Recursos\CrearReserva;
use App\Enums\EstadoOperacion;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../../vendor/autoload.php';

function iniciar(): void
{
    if (getenv('E23_DB_PASS') === false) {
        throw new RuntimeException('Falta la credencial temporal.');
    }
    $app = require __DIR__.'/../../../bootstrap/app.php';
    $rutaInexistente = __DIR__.'/../../../tests/entorno-no-utilizable';
    if (file_exists($rutaInexistente)) {
        throw new RuntimeException('El directorio de entorno debe permanecer inexistente.');
    }
    $app->useEnvironmentPath($rutaInexistente);
    $app->instance(LoadEnvironmentVariables::class, new class extends LoadEnvironmentVariables
    {
        public function bootstrap(ApplicationContract $app): void {}
    });
    $app->afterBootstrapping(LoadConfiguration::class, function ($app): void {
        $app['config']->set([
            'app.env' => 'testing', 'app.key' => 'base64:'.base64_encode(str_repeat('e', 32)),
            'database.default' => 'mysql',
            'database.connections' => ['mysql' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 13384,
                'database' => 'sigo_e22a_cert', 'username' => 'sigo_e22a_user',
                'password' => getenv('E23_DB_PASS'), 'unix_socket' => '',
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => null,
            ]],
            'cache.default' => 'array', 'session.driver' => 'array',
            'queue.default' => 'sync', 'mail.default' => 'array',
            'logging.default' => 'null',
            'filesystems.disks.privado.root' => sys_get_temp_dir().'/sigo-e231-privado',
        ]);
    });
    $app->make(Kernel::class)->bootstrap();
    $identidad = DB::selectOne('SELECT DATABASE() AS nombre, VERSION() AS version');
    if ($identidad->nombre !== 'sigo_e22a_cert' || ! str_starts_with($identidad->version, '8.4.11-12')
        || (int) DB::table('migrations')->count() !== 51
        || (int) DB::table('information_schema.triggers')->where('trigger_schema', 'sigo_e22a_cert')->count() !== 31) {
        throw new RuntimeException('Identidad o esquema de laboratorio inesperado.');
    }
}

function datos(int $orden, int $cantidad, string $token, string $inicio, string $fin): array
{
    return ['operacion_id' => $orden, 'actividad_id' => null, 'cantidad' => $cantidad,
        'inicio' => CarbonImmutable::parse($inicio), 'fin' => CarbonImmutable::parse($fin), 'token_envio' => $token];
}

function trabajador(array $arg): void
{
    iniciar();
    $config = json_decode(file_get_contents($arg[2]), true, flags: JSON_THROW_ON_ERROR);
    $actor = User::query()->findOrFail($config['actor']);
    $comienzo = microtime(true);
    $bloqueos = 0;
    $fallosControlados = 0;
    $modo = $config['modo'];
    $transacciones = [];
    Event::listen(TransactionBeginning::class, function () use (&$transacciones): void {
        $transacciones[] = ['inicio' => microtime(true), 'fin' => null];
    });
    $terminar = static function () use (&$transacciones): void {
        $ultimo = array_key_last($transacciones);
        if ($ultimo !== null && $transacciones[$ultimo]['fin'] === null) {
            $transacciones[$ultimo]['fin'] = microtime(true);
        }
    };
    Event::listen(TransactionCommitting::class, $terminar);
    Event::listen(TransactionRolledBack::class, $terminar);
    DB::connection()->beforeExecuting(function (string $sql) use (&$bloqueos): void {
        if (str_contains(strtolower($sql), 'operaciones') && str_contains(strtolower($sql), 'for update')) {
            $bloqueos++;
        }
    });
    if ($config['pausa']) {
        $primera = true;
        DB::listen(function ($evento) use (&$primera): void {
            if ($primera && str_contains(strtolower($evento->sql), 'operaciones')
                && str_contains(strtolower($evento->sql), 'for update')) {
                $primera = false;
                usleep(50000); // Solo instrumentación del arnés; nunca en la Action.
            }
        });
    }
    if ($modo === 'R6') {
        DB::listen(function ($evento) use (&$fallosControlados): void {
            if ($fallosControlados < 3 && str_starts_with(strtolower(ltrim($evento->sql)), 'insert')
                && str_contains($evento->sql, 'eventos_auditoria')) {
                $fallosControlados++;
                // E2.3B.2: el reintento se decide por código (1213 / 40001), no por el texto del mensaje.
                $pdo = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock (inyección de prueba)');
                $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock (inyección de prueba)'];
                (new ReflectionProperty(Exception::class, 'code'))->setValue($pdo, '40001');
                throw new QueryException($evento->connectionName, $evento->sql, $evento->bindings, $pdo);
            }
        });
    }
    $archivoInicio = $config['barrera'];
    $plazo = microtime(true) + 10;
    while (! is_file($archivoInicio)) {
        if (microtime(true) > $plazo) {
            throw new RuntimeException('Barrera no liberada.');
        }
        usleep(2000);
    }
    $inicioTransaccion = microtime(true);
    try {
        $r = app(CrearReserva::class)->ejecutar($actor, $config['recurso'],
            datos($config['orden'], $config['cantidad'], $config['token'], $config['inicio'], $config['fin']));
        $resultado = ['estado' => 'confirmada', 'id' => $r->id, 'nueva' => $r->wasRecentlyCreated];
    } catch (ValidationException $e) {
        $resultado = ['estado' => 'rechazada', 'campos' => array_keys($e->errors())];
    } catch (Throwable $e) {
        $resultado = ['estado' => 'excepcion', 'tipo' => get_class($e), 'codigo' => (string) $e->getCode(),
            'mensaje' => str_contains($e->getMessage(), 'Deadlock') ? 'deadlock' : 'otra'];
    }
    $resultado += ['inicio' => $inicioTransaccion, 'fin' => microtime(true), 'bloqueos' => $bloqueos,
        'inyecciones' => $fallosControlados, 'arranque' => $comienzo, 'transacciones' => $transacciones];
    file_put_contents($arg[3], json_encode($resultado, JSON_THROW_ON_ERROR));
}

function preparar(string $modo, int $numero, string $carpeta): array
{
    $sufijo = strtoupper(bin2hex(random_bytes(4)));
    $area = Area::factory()->create(['codigo' => 'E231-'.$sufijo]);
    $actor = User::factory()->rol('supervisor')->create();
    $area->supervisores()->attach($actor->id);
    $local = CarbonImmutable::now(Operacion::ZONA)->addDays(3)->startOfDay();
    $ordenes = [];
    for ($i = 0; $i < 2; $i++) {
        $ordenes[] = Operacion::factory()->en($area, $actor)->estado(EstadoOperacion::EnEjecucion)->create([
            'codigo' => 'E231-OP-'.$sufijo.'-'.$i,
            'fecha_inicio' => $local->subDay()->toDateString(),
            'fecha_limite' => $local->addDays(8)->toDateString(),
        ]);
    }
    $capacidad = in_array($modo, ['R3', 'R5'], true) ? 2 : 1;
    $recursos = [Recurso::factory()->en($area)->create(['codigo' => 'E231-RE-'.$sufijo.'-0'])];
    if ($modo === 'R1') {
        $recursos[] = Recurso::factory()->en($area)->create(['codigo' => 'E231-RE-'.$sufijo.'-1']);
    } elseif ($capacidad === 2) {
        $recursos[0]->forceFill(['tipo' => 'cantidad', 'cantidad_total' => $capacidad, 'unidad' => 'unidades'])->save();
    }
    $token = (string) Str::uuid();
    $barrera = $carpeta.'/barrera-'.$modo.'-'.$numero;
    $configs = [];
    for ($i = 0; $i < 2; $i++) {
        $configs[] = ['modo' => $modo, 'actor' => $actor->id, 'orden' => $modo === 'R4' ? $ordenes[0]->id : $ordenes[$i]->id,
            'recurso' => $recursos[$modo === 'R1' ? $i : 0]->id,
            'cantidad' => 1, 'token' => $modo === 'R4' ? $token : (string) Str::uuid(),
            'pausa' => $numero % 2 === 0,
            'inicio' => $local->addHours(8)->utc()->toIso8601String(),
            'fin' => $local->addHours(10)->utc()->toIso8601String(), 'barrera' => $barrera];
    }

    return [$configs, $barrera];
}

function carrera(array $arg): void
{
    iniciar();
    $modo = $arg[2];
    $numero = (int) $arg[3];
    $carpeta = sys_get_temp_dir().'/sigo-e231-carreras-'.getmypid();
    if (! is_dir($carpeta)) {
        mkdir($carpeta, 0700, true);
    }
    [$configs, $barrera] = preparar($modo, $numero, $carpeta);
    if ($numero % 2 === 1) {
        $configs = array_reverse($configs);
    }
    if ($modo === 'R6') {
        $configs = [$configs[0]];
    }
    $procesos = [];
    foreach ($configs as $i => $config) {
        $archivo = $carpeta.'/config-'.$i.'.json';
        $salida = $carpeta.'/resultado-'.$i.'.json';
        file_put_contents($archivo, json_encode($config, JSON_THROW_ON_ERROR));
        $proceso = proc_open([PHP_BINARY, __FILE__, 'worker', $archivo, $salida],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias, dirname(__DIR__, 3));
        if (! is_resource($proceso)) {
            throw new RuntimeException('No se pudo iniciar el trabajador.');
        }
        fclose($tuberias[0]);
        $procesos[] = [$proceso, $tuberias, $salida];
    }
    usleep(150000);
    touch($barrera);
    $resultados = [];
    foreach ($procesos as [$proceso, $tuberias, $salida]) {
        $stdout = stream_get_contents($tuberias[1]);
        $stderr = stream_get_contents($tuberias[2]);
        fclose($tuberias[1]);
        fclose($tuberias[2]);
        $codigo = proc_close($proceso);
        if ($codigo !== 0 || ! is_file($salida)) {
            throw new RuntimeException('Trabajador falló: '.$codigo.' '.mb_substr($stdout.$stderr, 0, 300));
        }
        $resultados[] = json_decode(file_get_contents($salida), true, flags: JSON_THROW_ON_ERROR);
    }
    $ids = array_values(array_unique(array_column($configs, 'recurso')));
    $reservas = Reserva::query()->whereIn('recurso_id', $ids)->get();
    $auditoria = DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')
        ->where('entidad_tipo', 'recurso')->whereIn('entidad_id', $ids)->count();
    $solapamiento = false;
    if (count($resultados) === 2) {
        foreach ($resultados[0]['transacciones'] as $a) {
            foreach ($resultados[1]['transacciones'] as $b) {
                if ($a['fin'] !== null && $b['fin'] !== null
                    && max($a['inicio'], $b['inicio']) < min($a['fin'], $b['fin'])) {
                    $solapamiento = true;
                }
            }
        }
    }
    echo json_encode(['modo' => $modo, 'numero' => $numero, 'solapamiento' => $solapamiento,
        'resultados' => $resultados, 'reservas_recursos' => $reservas->count(), 'auditoria' => $auditoria], JSON_THROW_ON_ERROR).PHP_EOL;
}

match ($argv[1] ?? '') {
    'worker' => trabajador($argv),
    'race' => carrera($argv),
    default => throw new RuntimeException('Uso: worker|race'),
};
