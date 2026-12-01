<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Actions\Recursos\InactivarRecurso;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\EstadoTecnico;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use App\Queries\Recursos\DisponibilidadRecurso;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * M9.2: motor de reservas heredado reforzado (RF-073/RF-074). Reloj: 30/11/2026 10:00 locales; la operación
 * cubre diciembre. Cada regla se comprueba también llamando a la acción directamente, sin HTTP.
 *
 * Límite: SQLite ejecuta una sola conexión; las «carreras» se simulan intercalando escrituras entre las lecturas
 * de la propia transacción (DB::listen). La concurrencia real entre conexiones queda pendiente de Percona 8.4.
 */
class MotorReservasM92Test extends TestCase
{
    use ContextoActivos, ContextoRecursos, RefreshDatabase;

    private const MIGRACION = 'migrations/2027_07_02_000001_idempotencia_reservas_m92.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
    }

    private function utc(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, Operacion::ZONA)->utc();
    }

    /** Llamada directa a la acción. Devuelve los campos con error ([] si se creó). */
    private function crear(Recurso $recurso, string $inicio, string $fin, int $cantidad = 1, array $extra = [], ?User $actor = null): array
    {
        try {
            app(CrearReserva::class)->ejecutar($actor ?? $this->laura, $recurso->id, $extra + [
                'operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => $cantidad,
                'inicio' => $this->utc($inicio), 'fin' => $this->utc($fin),
            ]);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    }

    private function mensaje(callable $accion): string
    {
        try {
            $accion();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->implode(' ');
        }
        $this->fail('Se esperaba un rechazo.');
    }

    private function enviar(array $cambios = [], ?User $actor = null, ?Recurso $recurso = null)
    {
        $recurso ??= $this->taladro;

        return $this->actingAs($actor ?? $this->laura)->from(route('recursos.show', $recurso))
            ->post(route('recursos.reservas.store', $recurso), $cambios + $this->datosReserva());
    }

    private function consultar(Recurso $recurso, string $inicio, string $fin, int $cantidad = 1): array
    {
        return app(DisponibilidadRecurso::class)->consultar($recurso->fresh(['activo']), $this->utc($inicio), $this->utc($fin), $cantidad);
    }

    // Fase 2–3: períodos semiabiertos y recursos individuales

    public function test_recurso_individual_periodos_semiabiertos_y_periodos_invalidos(): void
    {
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'));
        $this->assertSame(['cantidad'], $this->crear($this->taladro, '2026-12-03 09:59', '2026-12-03 12:00'));
        $this->assertSame(['cantidad'], $this->crear($this->taladro, '2026-12-03 07:00', '2026-12-03 08:01'));
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 10:00', '2026-12-03 12:00'), 'Contigua posterior');
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 06:00', '2026-12-03 08:00'), 'Contigua anterior');
        $this->assertSame(['fin'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 08:00'), 'Inicio igual al fin');
        $this->assertSame(['fin'], $this->crear($this->taladro, '2026-12-04 10:00', '2026-12-04 08:00'), 'Período invertido');
        $this->assertSame(['cantidad'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00', 2), 'Individual con cantidad manipulada');
        $this->assertSame(3, $this->taladro->reservas()->count());

        // HTTP aplica el mismo criterio antes de llegar a la acción.
        $this->enviar(['inicio' => '2026-12-05T08:00', 'fin' => '2026-12-05T08:00'])->assertSessionHasErrorsIn('reserva', ['fin']);
        $this->enviar(['inicio' => '2026-12-05T10:00', 'fin' => '2026-12-05T08:00'])->assertSessionHasErrorsIn('reserva', ['fin']);
        $this->enviar(['cantidad' => 0])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $this->assertSame(3, $this->taladro->reservas()->count());
    }

    // Fase 4: capacidad por cantidad con máximo simultáneo

    public function test_ejemplos_de_capacidad_por_cantidad_sin_suma_ingenua_ni_falsos_conflictos(): void
    {
        // Ejemplo A: 4 (08–12) + 5 (09–11) → 2 más en 10–11 sumaría 11.
        $this->assertSame([], $this->crear($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', 4));
        $this->assertSame([], $this->crear($this->andamios, '2026-12-03 09:00', '2026-12-03 11:00', 5));
        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-03 10:00', '2026-12-03 11:00', 2));
        $this->assertSame([], $this->crear($this->andamios, '2026-12-03 10:00', '2026-12-03 11:00', 1), 'Exactamente la capacidad');
        // Parcialmente solapada: 11:00–12:00 solo tiene 4 ocupadas.
        $this->assertSame([], $this->crear($this->andamios, '2026-12-03 11:00', '2026-12-03 13:00', 6));
        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-03 11:59', '2026-12-03 13:00', 1));

        // Ejemplo B: dos de 6 contiguas son válidas.
        $this->assertSame([], $this->crear($this->andamios, '2026-12-04 08:00', '2026-12-04 10:00', 6));
        $this->assertSame([], $this->crear($this->andamios, '2026-12-04 10:00', '2026-12-04 12:00', 6));

        // Ejemplo C: 6 (08–09) y 6 (09–10); 4 en 08–10 da máximo 10, no 16.
        $this->assertSame([], $this->crear($this->andamios, '2026-12-05 08:00', '2026-12-05 09:00', 6));
        $this->assertSame([], $this->crear($this->andamios, '2026-12-05 09:00', '2026-12-05 10:00', 6));
        $this->assertSame([], $this->crear($this->andamios, '2026-12-05 08:00', '2026-12-05 10:00', 4));
        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-05 08:00', '2026-12-05 10:00', 1));

        // Alternadas: tres bloques de 6 separados; una reserva que los cruza todos con 4 cabe, con 5 no.
        foreach (['08', '10', '12'] as $hora) {
            $this->assertSame([], $this->crear($this->andamios, "2026-12-06 {$hora}:00", '2026-12-06 '.($hora + 1).':00', 6));
        }
        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-06 08:00', '2026-12-06 13:00', 5));
        $this->assertSame([], $this->crear($this->andamios, '2026-12-06 08:00', '2026-12-06 13:00', 4));

        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-07 08:00', '2026-12-07 10:00', 11), 'Mayor que la existencia');
        $mensaje = $this->mensaje(fn () => app(CrearReserva::class)->ejecutar($this->laura, $this->andamios->id, ['operacion_id' => $this->operacion->id,
            'actividad_id' => null, 'cantidad' => 2, 'inicio' => $this->utc('2026-12-03 10:00'), 'fin' => $this->utc('2026-12-03 11:00')]));
        $this->assertStringContainsString('quedan 0 cuerpos de 10 cuerpos', $mensaje);
    }

    // Fase 3 y 10: estado administrativo y técnico

    public function test_estado_administrativo_y_tecnico_impiden_reservas_nuevas(): void
    {
        foreach ([EstadoRecurso::Mantenimiento, EstadoRecurso::FueraServicio] as $estado) {
            $this->taladro->forceFill(['estado' => $estado])->save();
            $this->assertSame(['recurso'], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'), $estado->value);
            $this->enviar()->assertSessionHasErrorsIn('reserva', ['recurso']);
        }
        $this->taladro->forceFill(['estado' => EstadoRecurso::Disponible])->save();
        app(InactivarRecurso::class)->ejecutar($this->laura, $this->taladro, (int) $this->taladro->fresh()->version, 'Retiro del inventario');
        try {
            $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00');
            $this->fail('Un recurso inactivo no se reserva.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->enviar()->assertForbidden();

        [$recurso, $bomba] = $this->recursoConActivo();
        foreach ([EstadoTecnico::Averiado, EstadoTecnico::EnMantenimiento, EstadoTecnico::FueraDeServicio] as $tecnico) {
            $bomba->forceFill(['estado_tecnico' => $tecnico, 'activo' => true])->save();
            $this->assertSame(['recurso'], $this->crear($recurso, '2026-12-03 08:00', '2026-12-03 10:00'), $tecnico->value);
        }
        $bomba->forceFill(['estado_tecnico' => EstadoTecnico::Operativo, 'activo' => false])->save();
        $this->assertSame(['recurso'], $this->crear($recurso, '2026-12-03 08:00', '2026-12-03 10:00'), 'Activo inhabilitado');
        $this->assertSame(0, Reserva::query()->count());
    }

    /** @return array{Recurso, Activo} */
    private function recursoConActivo(): array
    {
        $proceso = $this->proceso(['codigo' => 'HIDRO', 'area_id' => $this->area->id]);
        $proceso->usuarios()->attach($this->laura->id, ['activo' => true]);
        $bomba = $this->activo($proceso, $this->tipo([$proceso]), ['codigo' => 'ACT-BOMBA']);
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'BOM-REC', 'proceso_id' => $proceso->id, 'activo_id' => $bomba->id]);

        return [$recurso, $bomba];
    }

    /** Ejecuta $intercalar una vez, justo después de la lectura sin bloqueo del vínculo recurso → activo. */
    private function intercalarTrasLeerVinculo(callable $intercalar): void
    {
        $hecho = false;
        DB::listen(function (QueryExecuted $consulta) use (&$hecho, $intercalar) {
            if (! $hecho && str_contains($consulta->sql, 'select "activo_id" from "recursos"')) {
                $hecho = true;
                $intercalar();
            }
        });
    }

    public function test_cambios_intercalados_de_estado_tecnico_vinculo_y_capacidad_se_ven_bajo_bloqueo(): void
    {
        // Estado técnico: cambia entre la lectura del vínculo y el bloqueo del activo → la acción ve «averiado».
        [$recurso, $bomba] = $this->recursoConActivo();
        $this->intercalarTrasLeerVinculo(fn () => DB::table('activos')->where('id', $bomba->id)->update(['estado_tecnico' => 'averiado']));
        $this->assertStringContainsString('averiado', $this->mensaje(fn () => app(CrearReserva::class)->ejecutar($this->laura, $recurso->id, [
            'operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => 1,
            'inicio' => $this->utc('2026-12-03 08:00'), 'fin' => $this->utc('2026-12-03 10:00')])));
        $this->assertSame(0, $recurso->reservas()->count());
    }

    public function test_vinculo_con_el_activo_cambiado_tras_la_lectura_inicial_se_rechaza(): void
    {
        [$recurso] = $this->recursoConActivo();
        $this->intercalarTrasLeerVinculo(fn () => DB::table('recursos')->where('id', $recurso->id)->update(['activo_id' => null]));
        $this->assertStringContainsString('activo M3 vinculado al recurso cambió', $this->mensaje(fn () => app(CrearReserva::class)->ejecutar($this->laura, $recurso->id, [
            'operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => 1,
            'inicio' => $this->utc('2026-12-03 08:00'), 'fin' => $this->utc('2026-12-03 10:00')])));
        $this->assertSame(0, $recurso->reservas()->count());
    }

    public function test_capacidad_reducida_durante_la_solicitud_se_revalida_con_datos_actuales(): void
    {
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 4]);
        $this->assertTrue($this->consultar($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', 2)['reservable']);
        $this->intercalarTrasLeerVinculo(fn () => DB::table('recursos')->where('id', $this->andamios->id)->update(['cantidad_total' => 5]));
        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', 2));
        $this->assertSame(1, $this->andamios->reservas()->count());
    }

    // Fase 5: reservas vencidas, en uso, canceladas y liberadas

    public function test_entregas_vencidas_ocupan_y_nada_se_libera_o_cancela_automaticamente(): void
    {
        $uso = $this->reserva($this->taladro, '2026-11-29 08:00', '2026-11-29 12:00', ['estado' => EstadoReserva::EnUso,
            'activada_por_id' => $this->laura->id, 'activada_at' => now()->subDay()]);
        $sinEntrega = $this->reserva($this->andamios, '2026-11-29 08:00', '2026-11-29 12:00', ['cantidad' => 10]);

        $this->assertStringContainsString('uso vencido sin liberar', $this->mensaje(fn () => $this->crearOFallar($this->taladro)));
        $this->assertSame([1, false], [$this->consultar($this->taladro, '2026-12-20 08:00', '2026-12-20 10:00')['ocupacion_maxima'],
            $this->consultar($this->taladro, '2026-12-20 08:00', '2026-12-20 10:00')['reservable']]);
        // Un período terminado sin entrega no ocupa el futuro (ya no puede entregarse), pero sigue vigente.
        $this->assertSame([], $this->crear($this->andamios, '2026-12-20 08:00', '2026-12-20 10:00', 10));

        // Visitas y consultas no cambian estados: ni devolución ficticia ni cancelación automática.
        $this->travel(3)->days();
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))->assertOk()->assertSee('Uso vencido');
        $this->actingAs($this->laura)->get(route('recursos.index'))->assertOk();
        $this->assertSame([EstadoReserva::EnUso, EstadoReserva::Reservada], [$uso->fresh()->estado, $sinEntrega->fresh()->estado]);
        $this->assertTrue($sinEntrega->fresh()->vencidaSinEntrega());

        // Solo una transición formal libera la capacidad, y conserva la historia.
        app(CambiarEstadoReserva::class)->liberar($this->laura, $uso);
        $this->assertSame([], $this->crear($this->taladro, '2026-12-20 08:00', '2026-12-20 10:00'));
        $liberada = $uso->fresh();
        $this->assertSame([EstadoReserva::Liberada, $this->laura->id], [$liberada->estado, $liberada->liberada_por_id]);
        $this->assertNotNull($liberada->activada_at);
    }

    private function crearOFallar(Recurso $recurso): void
    {
        app(CrearReserva::class)->ejecutar($this->laura, $recurso->id, ['operacion_id' => $this->operacion->id, 'actividad_id' => null,
            'cantidad' => 1, 'inicio' => $this->utc('2026-12-20 08:00'), 'fin' => $this->utc('2026-12-20 10:00')]);
    }

    public function test_una_cancelada_no_ocupa_y_conserva_motivo_e_historia(): void
    {
        $reserva = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00');
        $this->assertSame(['cantidad'], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'));
        app(CambiarEstadoReserva::class)->cancelar($this->laura, $reserva, 'Cambio de programación');
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'));
        $this->assertSame(0, $this->consultar($this->taladro, '2026-12-03 10:00', '2026-12-03 11:00')['ocupacion_maxima']);
        $cancelada = $reserva->fresh();
        $this->assertSame([EstadoReserva::Cancelada, 'Cambio de programación'], [$cancelada->estado, $cancelada->motivo_cancelacion]);
        $this->assertSame(2, DB::table('reservas_recursos')->count());
    }

    // Fase 6: asociación con órdenes M5

    public function test_asociacion_con_orden_y_actividad_y_manipulacion_de_ids(): void
    {
        $propia = $this->actividadDe(atributos: ['fecha_inicio' => '2026-12-02', 'fecha_limite' => '2026-12-10']);
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00', 1, ['actividad_id' => $propia->id]));
        $this->assertSame($propia->id, Reserva::query()->sole()->actividad_id);

        $deOtraOrden = Actividad::factory()->en($this->otraOperacion, $this->otroOperador)->create(['fecha_inicio' => '2026-12-02', 'fecha_limite' => '2026-12-10']);
        $this->assertSame(['actividad_id'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00', 1, ['actividad_id' => $deOtraOrden->id]));
        $this->enviar(['actividad_id' => $deOtraOrden->id])->assertSessionHasErrorsIn('reserva', ['actividad_id']);
        $this->assertSame(['actividad_id'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00', 1, ['actividad_id' => 999999]));
        $this->assertSame(['operacion_id'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00', 1, ['operacion_id' => $this->otraOperacion->id]));
        $this->assertSame(['operacion_id'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00', 1, ['operacion_id' => 999999]));
        // Fuera de la planificación de la orden (diciembre) y de la actividad (2–10 de diciembre).
        $this->assertSame(['inicio'], $this->crear($this->taladro, '2027-01-05 08:00', '2027-01-05 10:00'));
        $this->assertSame(['inicio'], $this->crear($this->taladro, '2026-12-15 08:00', '2026-12-15 10:00', 1, ['actividad_id' => $propia->id]));

        try {
            $this->crear($this->ajeno, '2026-12-04 08:00', '2026-12-04 10:00');
            $this->fail('Un recurso ajeno no se reserva.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->enviar(recurso: $this->ajeno)->assertForbidden();

        $this->operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        $this->assertSame(['operacion_id'], $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00'));
        $this->assertSame(1, Reserva::query()->count());
    }

    public function test_reservar_planifica_pero_no_autoriza_ni_inicia_la_ejecucion(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->travelTo($this->utc('2026-12-02 10:00'));
        $this->assertSame([], $this->crear($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00'));
        $reserva = Reserva::query()->sole();
        $this->assertSame(EstadoOperacion::Planificada, $this->operacion->fresh()->estado);
        $this->assertStringContainsString('debe estar en ejecución', $this->mensaje(fn () => app(CambiarEstadoReserva::class)->activar($this->laura, $reserva)));
        $this->assertSame(EstadoReserva::Reservada, $reserva->fresh()->estado);
    }

    // Fase 8: idempotencia

    public function test_reenvio_identico_devuelve_la_misma_reserva_y_otros_usos_del_token_se_rechazan(): void
    {
        $token = (string) Str::uuid();
        $datos = ['token_envio' => $token, 'version_recurso' => $this->taladro->fresh()->version];
        $this->enviar($datos)->assertSessionHasNoErrors();
        $reserva = Reserva::query()->sole();
        $this->enviar($datos)->assertSessionHasNoErrors()->assertSessionHas('status', "La reserva {$reserva->codigo} ya estaba registrada con estos datos: no se creó otra.");
        // Mayúsculas: el mismo token para cualquier intercalación del motor.
        $this->enviar(['token_envio' => strtoupper($token)] + $datos)->assertSessionHasNoErrors();
        $this->assertSame([1, $token], [Reserva::query()->count(), $reserva->fresh()->token_envio]);

        $otraOrden = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::EnEjecucion)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->enviar($datos + ['cantidad' => 1, 'fin' => '2026-12-02T11:00'])->assertSessionHasErrorsIn('reserva', ['token_envio']);
        $this->enviar(['operacion_id' => $otraOrden->id] + $datos)->assertSessionHasErrorsIn('reserva', ['token_envio']);
        $this->enviar($datos, recurso: $this->andamios)->assertSessionHasErrorsIn('reserva', ['token_envio']);
        // Otro actor con el mismo token y los mismos datos: rechazo sin revelar la reserva.
        // B-30: el otro actor es otra supervisora del área (el Administrador ya no reserva y recibiría 403).
        $marta = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($marta->id);
        $this->enviar($datos, $marta)->assertSessionHasErrorsIn('reserva', ['token_envio']);
        $this->assertStringNotContainsString($reserva->codigo, collect(session('errors')->getBag('reserva')->all())->implode(' '));
        $this->assertSame(1, Reserva::query()->count());

        // Tras un error de token, la ficha entrega un token nuevo (el formulario no queda inservible).
        $html = $this->actingAs($this->laura)->followingRedirects()->from(route('recursos.show', $this->taladro))
            ->post(route('recursos.reservas.store', $this->taladro), $datos + $this->datosReserva(['fin' => '2026-12-02T11:00']))->getContent();
        $this->assertStringContainsString('ya fue utilizado', $html);
        $this->assertStringNotContainsString('value="'.$token.'"', $html);
        $this->assertSame(1, Reserva::query()->count());
    }

    public function test_un_token_invalido_y_el_token_de_la_accion_directa(): void
    {
        $this->enviar(['token_envio' => 'no-es-un-uuid'])->assertSessionHasErrorsIn('reserva', ['token_envio']);
        $this->enviar(['token_envio' => null])->assertSessionHasErrorsIn('reserva', ['token_envio']);
        $this->enviar(['version_recurso' => 0])->assertSessionHasErrorsIn('reserva', ['version_recurso' => 'El formulario de reserva no es válido o está desactualizado. Actualiza la página.']);
        $this->assertSame(['token_envio'], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00', 1, ['token_envio' => 'x']));
        // Sin token (uso interno), cada llamada es una solicitud distinta y la capacidad decide.
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'));
        $this->assertSame(['cantidad'], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'));
    }

    // Fase 9: disponibilidad por período

    public function test_la_consulta_coincide_con_la_accion_y_no_afirma_datos_incoherentes(): void
    {
        $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 4]);
        $this->reserva($this->andamios, '2026-12-03 09:00', '2026-12-03 11:00', ['cantidad' => 5]);
        $consulta = $this->consultar($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', 1);
        $this->assertSame([10, 9, 1, true, true, 'Disponible', null], [$consulta['capacidad'], $consulta['ocupacion_maxima'], $consulta['disponible'],
            $consulta['reservable'], $consulta['verificable'], $consulta['estado'], $consulta['restriccion_tecnica']]);
        foreach ([1, 2, 3] as $cantidad) {
            $reservable = $this->consultar($this->andamios, '2026-12-03 10:00', '2026-12-03 11:00', $cantidad)['reservable'];
            DB::beginTransaction();
            $creada = $this->crear($this->andamios, '2026-12-03 10:00', '2026-12-03 11:00', $cantidad) === [];
            DB::rollBack();
            $this->assertSame($reservable, $creada, "cantidad {$cantidad}");
        }
        $this->assertStringContainsString('ya terminó', $this->consultar($this->andamios, '2026-11-29 08:00', '2026-11-29 10:00')['motivo']);
        $this->assertFalse($this->consultar($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00', 2)['reservable']);

        // Dato incoherente (solapamiento heredado en un recurso individual): «No verificable», nunca disponibilidad.
        $this->reserva($this->taladro, '2026-12-04 08:00', '2026-12-04 12:00');
        $this->reserva($this->taladro, '2026-12-04 09:00', '2026-12-04 10:00');
        $consulta = $this->consultar($this->taladro, '2026-12-04 08:00', '2026-12-04 12:00');
        $this->assertSame([false, false, 0], [$consulta['verificable'], $consulta['reservable'], $consulta['disponible']]);
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro).'?desde=2026-12-04T08%3A00&hasta=2026-12-04T12%3A00&cantidad_consulta=1')
            ->assertOk()->assertSeeText('No verificable')->assertSeeText('Máxima ocupación simultánea: 2');
        $this->actingAs($this->laura)->get(route('recursos.index', ['desde' => '2026-12-04T08:00', 'hasta' => '2026-12-04T12:00']))
            ->assertOk()->assertSeeText('No verificable de 1')->assertSee('#consulta-disponibilidad', false);
    }

    public function test_la_ficha_muestra_el_resultado_con_estado_y_restriccion_tecnica(): void
    {
        $this->reserva($this->andamios, '2026-12-02 08:00', '2026-12-02 10:00', ['cantidad' => 6]);
        $this->reserva($this->andamios, '2026-12-02 10:00', '2026-12-02 12:00', ['cantidad' => 6]);
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios).'?desde=2026-12-02T08%3A00&hasta=2026-12-02T12%3A00&cantidad_consulta=4')
            ->assertOk()->assertSeeText('Hay disponibilidad para la cantidad consultada')->assertSeeText('Máxima ocupación simultánea: 6')
            ->assertSeeText('Disponible durante todo el período: 4')->assertSeeText('Estado administrativo: Disponible');
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios).'?desde=2026-12-02T08%3A00&hasta=2026-12-02T12%3A00&cantidad_consulta=5')
            ->assertOk()->assertSeeText('No se puede reservar en este período')->assertSeeText('solo quedan 4 cuerpos');
        $this->actingAs($this->laura)->get(route('recursos.show', $this->andamios).'?desde=2026-12-02T12%3A00&hasta=2026-12-02T08%3A00&cantidad_consulta=1')
            ->assertOk()->assertSeeText('Indica un período válido');

        [$recurso, $bomba] = $this->recursoConActivo();
        $bomba->forceFill(['estado_tecnico' => EstadoTecnico::Averiado])->save();
        $this->actingAs($this->laura)->get(route('recursos.show', $recurso).'?desde=2026-12-02T08%3A00&hasta=2026-12-02T12%3A00&cantidad_consulta=1')
            ->assertOk()->assertSeeText('Restricción técnica M3: El activo M3 ACT-BOMBA está «averiado»');
    }

    // Formularios obsoletos: capacidad y estado cambiados entre la consulta y el guardado

    public function test_capacidad_o_estado_cambiados_despues_de_abrir_el_formulario(): void
    {
        $version = $this->andamios->fresh()->version;
        app(ActualizarRecurso::class)->ejecutar($this->laura, $this->andamios, $this->edicion($this->andamios, ['cantidad_total' => 5]));
        $this->enviar(['version_recurso' => $version, 'cantidad' => 6], recurso: $this->andamios)->assertSessionHasErrorsIn('reserva', ['version_recurso']);
        $this->assertSame(['cantidad'], $this->crear($this->andamios, '2026-12-03 08:00', '2026-12-03 10:00', 6));

        $version = $this->andamios->fresh()->version;
        app(ActualizarRecurso::class)->ejecutar($this->laura, $this->andamios, $this->edicion($this->andamios, ['estado' => 'mantenimiento']));
        // El motivo concreto (estado) prevalece sobre el genérico de formulario obsoleto.
        $this->enviar(['version_recurso' => $version], recurso: $this->andamios)
            ->assertSessionHasErrorsIn('reserva', ['recurso' => 'El recurso está «En mantenimiento» y no admite reservas.']);
        $this->assertSame(['recurso'], $this->crear($this->andamios, '2026-12-03 08:00', '2026-12-03 10:00'));
        $this->assertSame(0, Reserva::query()->count());
    }

    private function edicion(Recurso $recurso, array $cambios): array
    {
        $recurso->refresh();

        return $cambios + ['nombre' => $recurso->nombre, 'categoria' => $recurso->categoria->value, 'tipo' => $recurso->tipo->value,
            'cantidad_total' => $recurso->cantidad_total, 'unidad' => $recurso->unidad, 'estado' => $recurso->estado->value,
            'area_id' => $recurso->area_id, 'proceso_id' => $recurso->proceso_id, 'subarea_id' => $recurso->subarea_id,
            'activo_id' => $recurso->activo_id, 'version' => $recurso->version];
    }

    // Fase 11: permisos

    public function test_permisos_por_rol_en_rutas_y_acciones(): void
    {
        foreach (['operador' => $this->pedro, 'auditor' => $this->auditor, 'otro supervisor' => $this->otroSupervisor] as $rol => $actor) {
            $this->enviar(actor: $actor)->assertForbidden();
            try {
                $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00', actor: $actor);
                $this->fail("{$rol} no debía reservar.");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->actingAs($this->auditor)->get(route('recursos.show', $this->taladro))->assertForbidden();

        // B-30 (D-02 §2.4): el Administrador no reserva por su rol, ni por ruta ni por la acción.
        $this->enviar(actor: $this->admin)->assertForbidden();
        try {
            $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00', actor: $this->admin);
            $this->fail('El Administrador no debía reservar.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        // La supervisora del área tampoco se salta las reglas (orden de otra área rechazada).
        $this->assertSame(['operacion_id'], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00', 1, ['operacion_id' => $this->otraOperacion->id]));
        $this->assertSame([], $this->crear($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00'));

        // Supervisión revocada y cuenta desactivada.
        $this->area->supervisores()->detach($this->laura->id);
        $this->enviar()->assertForbidden();
        $this->area->supervisores()->attach($this->laura->id);
        $this->laura->forceFill(['activo' => false])->save();
        $this->enviar()->assertRedirect(route('login'));
        try {
            $this->crear($this->taladro, '2026-12-04 08:00', '2026-12-04 10:00');
            $this->fail('Una cuenta inactiva no reserva.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame(1, Reserva::query()->count());
    }

    // Auditoría y trazabilidad

    public function test_auditoria_registra_solo_reservas_reales_sin_token(): void
    {
        $token = (string) Str::uuid();
        $this->enviar(['token_envio' => $token])->assertSessionHasNoErrors();
        $this->enviar(['token_envio' => $token])->assertSessionHasNoErrors();
        $this->enviar(['inicio' => '2026-12-02T09:00'])->assertSessionHasErrorsIn('reserva', ['cantidad']);
        $eventos = DB::table('eventos_auditoria')->where('accion', 'recurso.reserva_creada')->get();
        $this->assertCount(1, $eventos);
        $this->assertStringNotContainsString($token, (string) $eventos->sole()->valores);
        $this->assertStringNotContainsString('huella', (string) $eventos->sole()->valores);
        $this->assertSame(Reserva::query()->sole()->creado_por_id, $this->laura->id);
    }

    // Fase 13: migración e integridad SQL

    public function test_migracion_es_aditiva_y_no_revierte_con_historia(): void
    {
        $this->assertTrue(Schema::hasColumns('reservas_recursos', ['token_envio', 'huella_envio']));
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 10:00');
        $migracion = require database_path(self::MIGRACION);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No se revierte M9.2');
        $migracion->down();
    }

    public function test_migracion_revierte_vacia_reaplica_y_se_detiene_ante_datos_heredados_incoherentes(): void
    {
        $migracion = require database_path(self::MIGRACION);
        $migracion->down();
        $this->assertFalse(Schema::hasColumn('reservas_recursos', 'token_envio'));
        // Fila heredada incoherente (sin las restricciones M9.2 la base la acepta).
        $id = DB::table('reservas_recursos')->insertGetId(['recurso_id' => $this->taladro->id, 'operacion_id' => $this->operacion->id,
            'cantidad' => 0, 'inicio' => '2026-12-02 14:00:00', 'fin' => '2026-12-02 16:00:00', 'estado' => 'reservada']);
        try {
            $migracion->up();
            $this->fail('La migración debía detenerse.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 reservas heredadas', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('reservas_recursos', 'token_envio'));
        $this->assertSame(1, DB::table('reservas_recursos')->where('id', $id)->count(), 'No corrige ni borra datos');
        DB::table('reservas_recursos')->where('id', $id)->delete();
        $migracion->up();
        $this->assertTrue(Schema::hasColumns('reservas_recursos', ['token_envio', 'huella_envio']));
    }

    public function test_integridad_sql_rechaza_intervalos_cantidad_estado_y_tokens_duplicados(): void
    {
        $primera = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 10:00');
        $segunda = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 10:00');
        foreach ([['cantidad' => 0], ['fin' => $primera->getRawOriginal('inicio')], ['estado' => 'inventado'],
            ['token_envio' => (string) Str::uuid()]] as $cambio) {
            try {
                DB::table('reservas_recursos')->where('id', $primera->id)->update($cambio);
                $this->fail('La base debía rechazar: '.json_encode($cambio));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
        $token = (string) Str::uuid();
        DB::table('reservas_recursos')->where('id', $primera->id)->update(['token_envio' => $token, 'huella_envio' => str_repeat('a', 64)]);
        $this->expectException(QueryException::class);
        DB::table('reservas_recursos')->where('id', $segunda->id)->update(['token_envio' => $token, 'huella_envio' => str_repeat('b', 64)]);
    }
}
