<?php

namespace Tests\Feature\Concurrencia;

use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\VersionPresupuesto;
use App\Support\Concurrencia\ErrorConcurrencia;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Presupuestos\ContextoPresupuestos;
use Tests\TestCase;

/**
 * E2.3B (P2): 1213/1205 de MySQL agotados en el límite HTTP → 503 controlado (HTML o JSON) sin detalles internos;
 * cualquier otro error conserva el manejo habitual (500, 422, 403). Clasificación determinista con excepciones
 * simuladas (SimulaErroresMysql); los errores reales se certifican contra Percona 8.4 aparte.
 *
 * Sin RefreshDatabase: su transacción envolvente impediría comprobar el nivel real de transacción y el rollback.
 */
class ErroresConcurrenciaE23BTest extends TestCase
{
    use ContextoPresupuestos, SimulaErroresMysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->prepararPresupuestos();
        $this->configurarConexionMysqlSimulada();
    }

    private function crearJson(array $datos = [])
    {
        return $this->actingAs($this->laura)->postJson(route('operaciones.presupuesto.store', $this->operacion),
            $datos + ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()]);
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->count();
    }

    private function assertSinPresupuestoNiAuditoria(): void
    {
        $this->assertSame(0, DB::transactionLevel(), 'Quedó una transacción abierta.');
        $this->assertSame([0, 0, 0], [Presupuesto::query()->count(), VersionPresupuesto::query()->count(), $this->eventos('presupuesto.creado')]);
    }

    // Clasificación: solo códigos estructurados de una conexión MySQL

    public function test_clasifica_1213_y_1205_por_codigo_y_sqlstate(): void
    {
        $this->assertSame(ErrorConcurrencia::INTERBLOQUEO, ErrorConcurrencia::clasificar($this->interbloqueo()));
        $this->assertSame(ErrorConcurrencia::ESPERA_AGOTADA, ErrorConcurrencia::clasificar($this->esperaAgotada()));
        // Anidada: Laravel propaga DeadlockException con la QueryException original como causa.
        $anidada = new DeadlockException('Deadlock found when trying to get lock', 0, $this->interbloqueo());
        $this->assertSame(ErrorConcurrencia::INTERBLOQUEO, ErrorConcurrencia::clasificar($anidada));
        $anidadaEspera = new DeadlockException('Lock wait timeout exceeded', 0, $this->esperaAgotada());
        $this->assertSame(ErrorConcurrencia::ESPERA_AGOTADA, ErrorConcurrencia::clasificar($anidadaEspera));
    }

    public function test_no_clasifica_errores_ajenos_ni_por_el_texto_del_mensaje(): void
    {
        foreach ([$this->claveForanea(), $this->unicidad(), $this->sintaxis(),
            // El mensaje dice «Deadlock», pero el código no es 1213: no es un interbloqueo.
            $this->errorMysql('HY000', 1105, 'Unknown error: Deadlock found when trying to get lock'),
            // Código correcto con SQLSTATE incoherente.
            $this->errorMysql('HY000', 1213, 'Deadlock found when trying to get lock'),
            // Conexión SQLite o inexistente con los mismos códigos: no pertenece a MySQL.
            $this->interbloqueo('sqlite'), $this->interbloqueo('conexion_inexistente'),
            // Envuelta en otra excepción que no es DeadlockException.
            new RuntimeException('Fallo', 0, $this->interbloqueo()),
            new DeadlockException('Deadlock found when trying to get lock'),
        ] as $i => $error) {
            $this->assertNull(ErrorConcurrencia::clasificar($error), "Caso {$i} clasificado indebidamente.");
        }
    }

    // Respuestas HTTP en un flujo real (alta de presupuesto)

    public function test_interbloqueo_agotado_responde_503_html_sin_detalles_y_revierte_todo(): void
    {
        $inyecciones = $this->inyectarEnInsercion('eventos_auditoria', 1, $this->interbloqueo());
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk();

        $respuesta = $this->crear();

        $this->assertStringContainsString('text/html', (string) $respuesta->headers->get('Content-Type'));
        $respuesta->assertStatus(503)
            ->assertSee(['La operación no se completó', 'comprueba el estado actual antes de volver a intentarlo'])
            ->assertSee(route('operaciones.presupuesto.show', $this->operacion), false);
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertNull($respuesta->headers->get('Retry-After'), 'No se invita a reenviar automáticamente.');
        $this->assertSinDetallesInternos($respuesta->getContent());
        // La inserción del presupuesto y de la versión ya se habían ejecutado: la transacción las revirtió.
        $this->assertSame(1, $inyecciones());
        $this->assertSinPresupuestoNiAuditoria();
    }

    public function test_espera_agotada_responde_503_json_estructurado_sin_detalles(): void
    {
        $this->inyectarEnInsercion('versiones_presupuesto', 1, $this->esperaAgotada());

        $respuesta = $this->crearJson();

        $respuesta->assertStatus(503)->assertExactJson([
            'message' => ErrorConcurrencia::MENSAJE, 'codigo' => 'conflicto_concurrencia', 'tipo' => ErrorConcurrencia::ESPERA_AGOTADA,
        ]);
        $this->assertSinDetallesInternos($respuesta->getContent());
        $this->assertSinPresupuestoNiAuditoria();
    }

    public function test_interbloqueo_en_json_indica_su_tipo(): void
    {
        $this->inyectarEnInsercion('presupuestos', 1, $this->interbloqueo());

        $this->crearJson()->assertStatus(503)->assertJsonPath('tipo', ErrorConcurrencia::INTERBLOQUEO)->assertJsonPath('codigo', 'conflicto_concurrencia');
        $this->assertSinPresupuestoNiAuditoria();
    }

    public static function erroresAjenos(): array
    {
        return ['sintaxis 1064' => ['sintaxis'], 'clave foranea 1452' => ['claveForanea'], '1213 en conexion sqlite' => ['interbloqueoSqlite']];
    }

    #[DataProvider('erroresAjenos')]
    public function test_errores_sql_ajenos_conservan_el_manejo_habitual_500(string $caso): void
    {
        $error = $caso === 'interbloqueoSqlite' ? $this->interbloqueo('sqlite') : $this->{$caso}();
        $this->inyectarEnInsercion('eventos_auditoria', 1, $error);

        $respuesta = $this->crear();

        $this->assertSame(500, $respuesta->getStatusCode());
        $this->assertInstanceOf(QueryException::class, $respuesta->exception);
        $this->assertStringNotContainsString('La operación no se completó', (string) $respuesta->getContent());
        $this->assertSinDetallesInternos((string) $respuesta->getContent());
        $this->assertSinPresupuestoNiAuditoria();
    }

    public function test_violacion_de_unicidad_no_se_convierte_en_conflicto_temporal(): void
    {
        // Colisión real del token (otra orden ya lo usó): la Action la decide como rechazo funcional, no como 503.
        $token = (string) Str::uuid();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.store', $otra), ['moneda_id' => $this->moneda->id, 'token_envio' => $token])
            ->assertStatus(302)->assertSessionHasErrors('token_envio');

        // Una violación de unicidad de MySQL no decidida por ninguna Action sigue siendo un 500 habitual.
        $this->assertNull(ErrorConcurrencia::clasificar($this->unicidad()));
        $this->assertNull(ErrorConcurrencia::responder($this->unicidad(), request()));
    }

    public function test_validacion_funcional_sigue_siendo_422_y_permiso_403(): void
    {
        $this->inyectarEnInsercion('eventos_auditoria', 3, $this->interbloqueo());

        $this->crearJson(['moneda_id' => 999999])->assertStatus(422)->assertJsonValidationErrors('moneda_id');
        $this->crear(null, ['moneda_id' => 999999])->assertStatus(302)->assertSessionHasErrors('moneda_id');
        $this->actingAs($this->pedro)->postJson(route('operaciones.presupuesto.store', $this->operacion),
            ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSinPresupuestoNiAuditoria();
    }

    public function test_reenvio_tras_el_503_crea_una_sola_vez_y_audita_una_vez(): void
    {
        $token = (string) Str::uuid();
        $this->inyectarEnInsercion('eventos_auditoria', 1, $this->interbloqueo());

        $this->crear(null, ['token_envio' => $token])->assertStatus(503);
        $this->assertSinPresupuestoNiAuditoria();
        // La persona comprueba el estado y vuelve a enviar: un solo presupuesto y un solo evento.
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [Presupuesto::query()->count(), $this->eventos('presupuesto.creado')]);
    }

    // Transacciones externas y transacciones abiertas en el límite HTTP

    public function test_interbloqueo_anidado_lo_revierte_el_propietario_de_la_transaccion_externa(): void
    {
        $error = $this->interbloqueo();
        Route::middleware('web')->post('/_e23b/anidada', function () use ($error) {
            DB::transaction(function () use ($error) {
                DB::table('monedas')->insert(['codigo' => 'ZZA', 'nombre' => 'Externa', 'creado_por_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
                DB::transaction(function () use ($error) {
                    DB::table('monedas')->insert(['codigo' => 'ZZB', 'nombre' => 'Interna', 'creado_por_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
                    throw $error;
                });
            });
        });

        $respuesta = $this->actingAs($this->laura)->postJson('/_e23b/anidada');

        $respuesta->assertStatus(503)->assertJsonPath('tipo', ErrorConcurrencia::INTERBLOQUEO);
        $this->assertInstanceOf(DeadlockException::class, $respuesta->exception);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('monedas')->whereIn('codigo', ['ZZA', 'ZZB'])->count());
    }

    public function test_transaccion_abierta_sin_propietario_se_revierte_antes_de_responder(): void
    {
        $error = $this->esperaAgotada();
        // Un 1205 de InnoDB revierte solo la sentencia: si el código no revierte la transacción, sigue abierta.
        Route::middleware('web')->post('/_e23b/abierta', function () use ($error) {
            DB::beginTransaction();
            DB::table('monedas')->insert(['codigo' => 'ZZC', 'nombre' => 'Sin propietario', 'creado_por_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
            DB::afterCommit(fn () => DB::table('monedas')->insert(['codigo' => 'ZZD', 'nombre' => 'Tras commit', 'creado_por_id' => 1, 'created_at' => now(), 'updated_at' => now()]));
            throw $error;
        });

        $this->actingAs($this->laura)->post('/_e23b/abierta')->assertStatus(503);

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame(0, DB::table('monedas')->whereIn('codigo', ['ZZC', 'ZZD'])->count(), 'Ni la escritura ni el callback posterior al commit.');
    }

    public function test_un_error_ajeno_no_revierte_ni_toca_transacciones_externas(): void
    {
        // Fuera del límite HTTP, el propietario decide: el manejador no actúa sobre una transacción en curso.
        DB::beginTransaction();
        DB::table('monedas')->insert(['codigo' => 'ZZE', 'nombre' => 'En curso', 'creado_por_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(ErrorConcurrencia::responder($this->sintaxis(), request()));
        $this->assertSame(1, DB::transactionLevel());
        $this->assertSame(1, DB::table('monedas')->where('codigo', 'ZZE')->count());
        DB::rollBack();
    }
}
