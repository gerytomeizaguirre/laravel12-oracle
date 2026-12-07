<?php

namespace Tests\Feature\Concurrencia;

use App\Models\User;
use App\Support\Concurrencia\ErrorConcurrencia;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * E2.3B (P2): 1213/1205 de MySQL agotados en el límite HTTP → 503 controlado (HTML o JSON) sin detalles internos;
 * cualquier otro error conserva el manejo habitual (500). Clasificación determinista con excepciones simuladas
 * (SimulaErroresMysql) sobre un flujo vigente: el alta de un área por el Administrador, que también audita.
 *
 * Sin RefreshDatabase: su transacción envolvente impediría comprobar el nivel real de transacción y el rollback.
 */
class ErroresConcurrenciaE23BTest extends TestCase
{
    use SimulaErroresMysql;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $this->admin = User::factory()->administrador()->create();
        $this->configurarConexionMysqlSimulada();
    }

    /** Escritura transaccional con auditoría: alta de una cuenta inactiva (sin invitación). */
    private function crearArea(bool $json = false)
    {
        $datos = ['name' => 'Cuenta de concurrencia', 'email' => 'concurrencia@ejemplo.test', 'rol' => 'operador', 'activo' => '0'];

        return $json ? $this->actingAs($this->admin)->postJson(route('usuarios.store'), $datos)
            : $this->actingAs($this->admin)->from(route('usuarios.create'))->post(route('usuarios.store'), $datos);
    }

    private function assertSinAreaNiAuditoria(): void
    {
        $this->assertSame(0, DB::transactionLevel(), 'Quedó una transacción abierta.');
        $this->assertSame([0, 0], [User::query()->where('email', 'concurrencia@ejemplo.test')->count(),
            DB::table('eventos_auditoria')->where('accion', 'usuario.creado')->count()]);
    }

    public function test_clasifica_1213_y_1205_por_codigo_y_sqlstate(): void
    {
        $this->assertSame(ErrorConcurrencia::INTERBLOQUEO, ErrorConcurrencia::clasificar($this->interbloqueo()));
        $this->assertSame(ErrorConcurrencia::ESPERA_AGOTADA, ErrorConcurrencia::clasificar($this->esperaAgotada()));
        // Anidada: Laravel propaga DeadlockException con la QueryException original como causa.
        $this->assertSame(ErrorConcurrencia::INTERBLOQUEO,
            ErrorConcurrencia::clasificar(new DeadlockException('Deadlock found when trying to get lock', 0, $this->interbloqueo())));
        $this->assertSame(ErrorConcurrencia::ESPERA_AGOTADA,
            ErrorConcurrencia::clasificar(new DeadlockException('Lock wait timeout exceeded', 0, $this->esperaAgotada())));
    }

    public function test_no_clasifica_errores_ajenos_ni_por_el_texto_del_mensaje(): void
    {
        foreach ([$this->claveForanea(), $this->unicidad(), $this->sintaxis(),
            $this->errorMysql('HY000', 1105, 'Unknown error: Deadlock found when trying to get lock'),
            $this->errorMysql('HY000', 1213, 'Deadlock found when trying to get lock'),
            $this->interbloqueo('sqlite'), $this->interbloqueo('conexion_inexistente'),
            new RuntimeException('Fallo', 0, $this->interbloqueo()),
            new DeadlockException('Deadlock found when trying to get lock'),
        ] as $i => $error) {
            $this->assertNull(ErrorConcurrencia::clasificar($error), "Caso {$i} clasificado indebidamente.");
        }
    }

    public function test_interbloqueo_agotado_responde_503_html_sin_detalles_y_revierte_todo(): void
    {
        $inyecciones = $this->inyectarEnInsercion('eventos_auditoria', 1, $this->interbloqueo());

        $respuesta = $this->crearArea();

        $this->assertStringContainsString('text/html', (string) $respuesta->headers->get('Content-Type'));
        $respuesta->assertStatus(503)->assertSee(['La operación no se completó', 'comprueba el estado actual antes de volver a intentarlo']);
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertNull($respuesta->headers->get('Retry-After'), 'No se invita a reenviar automáticamente.');
        $this->assertSinDetallesInternos($respuesta->getContent());
        // La inserción de la cuenta ya se había ejecutado: la transacción la revirtió.
        $this->assertSame(1, $inyecciones());
        $this->assertSinAreaNiAuditoria();
    }

    public function test_espera_agotada_responde_503_json_estructurado_sin_detalles(): void
    {
        $this->inyectarEnInsercion('eventos_auditoria', 1, $this->esperaAgotada());

        $respuesta = $this->crearArea(json: true);

        $respuesta->assertStatus(503)->assertExactJson([
            'message' => ErrorConcurrencia::MENSAJE, 'codigo' => 'conflicto_concurrencia', 'tipo' => ErrorConcurrencia::ESPERA_AGOTADA,
        ]);
        $this->assertSinDetallesInternos($respuesta->getContent());
        $this->assertSinAreaNiAuditoria();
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

        $respuesta = $this->crearArea();

        $this->assertSame(500, $respuesta->getStatusCode());
        $this->assertInstanceOf(QueryException::class, $respuesta->exception);
        $this->assertStringNotContainsString('La operación no se completó', (string) $respuesta->getContent());
        $this->assertSinDetallesInternos((string) $respuesta->getContent());
        $this->assertSinAreaNiAuditoria();
    }
}
