<?php

namespace Tests\Feature\Concurrencia;

use App\Enums\EstadoActividad;
use App\Models\Reserva;
use App\Support\Concurrencia\ErrorConcurrencia;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Recursos\ContextoRecursos;
use Tests\TestCase;

/**
 * E2.3B (P2) sobre el flujo HTTP real de reservas: CrearReserva conserva tres intentos ante interbloqueo 1213 y solo
 * un conflicto que sobrevive al tercero llega al límite HTTP como 503 controlado; un 1205 no se repite (E2.3B.2).
 * Errores simulados y deterministas.
 */
class ReservasConcurrenciaHttpE23BTest extends TestCase
{
    use ContextoActivos, ContextoRecursos, SimulaErroresMysql;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        $this->prepararRecursos();
        $this->configurarConexionMysqlSimulada();
    }

    private function enviar(array $cambios = [], bool $json = false)
    {
        $peticion = $this->actingAs($this->laura)->from(route('recursos.show', $this->taladro));
        $url = route('recursos.reservas.store', $this->taladro);
        $datos = $this->datosReserva($cambios);

        return $json ? $peticion->postJson($url, $datos) : $peticion->post($url, $datos);
    }

    private function auditadas(): int
    {
        return DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->count();
    }

    public function test_reserva_que_se_recupera_en_el_segundo_intento_responde_como_siempre(): void
    {
        $inyecciones = $this->inyectarEnInsercion('eventos_auditoria', 1, $this->interbloqueo());

        $this->enviar()->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $inyecciones());
        $this->assertSame([1, 1, 0], [Reserva::query()->count(), $this->auditadas(), DB::transactionLevel()]);
    }

    public function test_reserva_que_agota_tres_intentos_responde_503_sin_escrituras_ni_notificaciones(): void
    {
        $actividad = $this->actividad(EstadoActividad::Pendiente, ['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $inyecciones = $this->inyectarEnInsercion('eventos_auditoria', 3, $this->interbloqueo());

        $respuesta = $this->enviar(['actividad_id' => $actividad->id]);

        $respuesta->assertStatus(503)->assertSee('La operación no se completó')->assertSee(route('recursos.show', $this->taladro), false);
        $this->assertSinDetallesInternos($respuesta->getContent());
        $this->assertSame(3, $inyecciones(), 'Tres intentos totales, ni uno más.');
        $this->assertSame([0, 0, 0], [Reserva::query()->count(), $this->auditadas(), DB::transactionLevel()]);
        $this->assertSame(0, DB::table('notifications')->count(), 'Ninguna notificación de una transacción revertida.');
    }

    public function test_espera_agotada_no_se_repite_y_responde_503_json_con_su_tipo(): void
    {
        // E2.3B.2: un 1205 no se repite (antes, el detector de Laravel lo reintentaba: hasta 3 × 50 s en Percona).
        $inyecciones = $this->inyectarEnInsercion('reservas_recursos', 3, $this->esperaAgotada());

        $respuesta = $this->enviar(json: true);

        $respuesta->assertStatus(503)->assertJsonPath('tipo', ErrorConcurrencia::ESPERA_AGOTADA)->assertJsonPath('codigo', 'conflicto_concurrencia');
        $this->assertSinDetallesInternos($respuesta->getContent());
        $this->assertSame(1, $inyecciones());
        $this->assertSame([0, 0, 0], [Reserva::query()->count(), $this->auditadas(), DB::transactionLevel()]);
    }

    public function test_capacidad_insuficiente_sigue_siendo_un_rechazo_funcional(): void
    {
        $this->inyectarEnInsercion('eventos_auditoria', 3, $this->interbloqueo());

        $this->enviar(['cantidad' => 2])->assertStatus(302)->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->enviar(['cantidad' => 2], json: true)->assertStatus(422);
        $this->assertSame([0, 0], [Reserva::query()->count(), $this->auditadas()]);
    }
}
