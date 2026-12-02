<?php

namespace Tests\Feature\Seguridad;

use App\Actions\Actividades\CrearActividad;
use App\Actions\Operaciones\CrearOperacion;
use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CambiarEstadoReserva;
use App\Actions\Recursos\CrearReserva;
use App\Actions\Recursos\InactivarRecurso;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoReserva;
use App\Enums\FacultadEconomica;
use App\Enums\Rol;
use App\Models\Actividad;
use App\Models\DesignacionEconomica;
use App\Models\MovimientoReserva;
use App\Models\Operacion;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Recursos\ContextoRecursos;
use Tests\TestCase;

/**
 * B-30 (D-02 §2.4, D-04, A-03): el Administrador no ejecuta decisiones operativas por su rol en M5 ni en M9, ni por la
 * pantalla, ni por la ruta directa, ni mediante las acciones. Conserva consulta, historial y, en M9, solo la asignación
 * del área custodia (D-12 §3.4; Ronda 1, decisión 5: el alta y los datos del recurso físico pasan al Supervisor).
 */
class FacultadesOperativasAdministradorB30Test extends TestCase
{
    use ContextoRecursos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->prepararRecursos();
    }

    private function datosOrden(array $cambios = []): array
    {
        return $cambios + ['area_id' => $this->area->id, 'accion' => 'borrador', 'token_envio' => (string) Str::uuid(),
            'nombre' => 'Revisión de bombas', 'objetivo' => 'Revisar el estado de las bombas del área.', 'descripcion' => null,
            'supervisor_id' => $this->laura->id, 'prioridad' => 'media', 'fecha_inicio' => '2026-12-03', 'fecha_limite' => '2026-12-20'];
    }

    private function datosRecurso(Recurso $recurso, array $cambios = []): array
    {
        $recurso = $recurso->fresh();

        return $cambios + ['version' => $recurso->version, 'nombre' => $recurso->nombre, 'categoria' => $recurso->categoria->value,
            'tipo' => $recurso->tipo->value, 'estado' => $recurso->estado->value, 'area_id' => $recurso->area_id,
            'cantidad_total' => $recurso->cantidad_total, 'unidad' => $recurso->unidad];
    }

    private function auditoria(User $actor): int
    {
        return DB::table('eventos_auditoria')->where('actor_id', $actor->id)->count();
    }

    // --- M5 -----------------------------------------------------------------------------------------------

    public function test_m5_administrador_no_crea_edita_ni_cambia_estado_de_ordenes_pero_las_consulta(): void
    {
        foreach (['operaciones.gestionar', 'actividades.gestionar'] as $permiso) {
            $this->assertFalse(Rol::Administrador->permite($permiso), $permiso);
            $this->assertTrue(Rol::Supervisor->permite($permiso), $permiso);
        }
        $ordenes = Operacion::query()->count();
        $auditoria = $this->auditoria($this->admin);

        $this->actingAs($this->admin)->get(route('operaciones.create'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('operaciones.store'), $this->datosOrden())->assertForbidden();
        $this->actingAs($this->admin)->get(route('operaciones.edit', $this->operacion))->assertForbidden();
        $this->actingAs($this->admin)->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Cancelación administrativa'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('operaciones.autorizaciones.store', $this->operacion), [])->assertForbidden();
        $this->actingAs($this->admin)->post(route('operaciones.recepciones.store', $this->operacion), [])->assertForbidden();
        $this->assertSame([$ordenes, EstadoOperacion::EnEjecucion], [Operacion::query()->count(), $this->operacion->fresh()->estado]);
        $this->assertSame($auditoria, $this->auditoria($this->admin));

        // Consulta e historial conservados; la ficha no ofrece acciones de gestión.
        $this->actingAs($this->admin)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertDontSee(route('operaciones.edit', $this->operacion));
        $this->assertTrue(Gate::forUser($this->admin)->allows('verHistorial', $this->operacion));

        // El Supervisor del área sí crea la orden.
        $this->actingAs($this->laura)->post(route('operaciones.store'), $this->datosOrden())->assertSessionHasNoErrors();
        $this->assertSame($ordenes + 1, Operacion::query()->count());
    }

    public function test_m5_llamada_directa_a_crear_orden_rechaza_al_administrador_y_a_cuentas_sin_alcance(): void
    {
        $datos = $this->datosOrden();
        unset($datos['accion'], $datos['token_envio']);
        $ordenes = Operacion::query()->count();
        foreach ([$this->admin, $this->auditor, $this->pedro, $this->otroSupervisor] as $actor) {
            try {
                app(CrearOperacion::class)->ejecutar($actor, $datos);
                $this->fail("{$actor->rol} no debía crear la orden.");
            } catch (AuthorizationException|ValidationException) {
            }
        }
        // Supervisor desactivado con una sesión o una petición preparada antes de la desactivación.
        $this->laura->forceFill(['activo' => false])->save();
        $this->assertThrows(fn () => app(CrearOperacion::class)->ejecutar($this->laura->fresh(), $datos), AuthorizationException::class);
        $this->assertSame($ordenes, Operacion::query()->count());

        $this->laura->forceFill(['activo' => true])->save();
        app(CrearOperacion::class)->ejecutar($this->laura->fresh(), $datos);
        $this->assertSame($ordenes + 1, Operacion::query()->count());
    }

    public function test_m5_actividades_administrador_rechazado_operador_conserva_su_ejecucion_y_no_aprueba(): void
    {
        $actividad = $this->actividadDe(EstadoActividad::Pendiente);
        $this->actingAs($this->admin)->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
        $this->assertThrows(fn () => app(CrearActividad::class)->ejecutar($this->admin, $this->operacion->id, $this->datosActividad()), AuthorizationException::class);
        $this->actingAs($this->admin)->patch(route('actividades.estado', $actividad), ['estado' => 'en_ejecucion'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('actividades.notas.store', $actividad), ['nota' => 'Nota del administrador en la actividad.'])->assertForbidden();
        $this->assertSame(EstadoActividad::Pendiente, $actividad->fresh()->estado);
        $this->actingAs($this->admin)->get(route('actividades.show', $actividad))->assertOk();
        $this->assertTrue(Gate::forUser($this->admin)->allows('verHistorial', $actividad));

        // Auditor no modifica; Operador ejecuta su actividad, pero no decide autorizaciones.
        $this->actingAs($this->auditor)->patch(route('actividades.estado', $actividad), ['estado' => 'en_ejecucion'])->assertForbidden();
        $this->assertFalse(Gate::forUser($this->pedro)->allows('decidirAutorizacion', $this->operacion));
        $this->assertFalse(Gate::forUser($this->pedro)->allows('update', $this->operacion));
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $actividad), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoActividad::EnEjecucion, $actividad->fresh()->estado);

        // Supervisor fuera de alcance rechazado; el del área gestiona.
        $this->actingAs($this->otroSupervisor)->post(route('actividades.store'), $this->datosActividad())->assertForbidden();
        $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad())->assertSessionHasNoErrors();
        $this->assertSame(2, Actividad::query()->where('operacion_id', $this->operacion->id)->count());
    }

    // --- M9 -----------------------------------------------------------------------------------------------

    public function test_m9_administrador_no_reserva_ni_entrega_ni_devuelve_ni_cancela(): void
    {
        $reservas = Reserva::query()->count();
        $auditoria = $this->auditoria($this->admin);
        $this->actingAs($this->admin)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertForbidden();
        $this->assertThrows(fn () => app(CrearReserva::class)->ejecutar($this->admin, $this->taladro->id, [
            'operacion_id' => $this->operacion->id, 'actividad_id' => null, 'cantidad' => 1, 'inicio' => CarbonImmutable::parse('2026-12-02 14:00:00', 'UTC'),
            'fin' => CarbonImmutable::parse('2026-12-02 18:00:00', 'UTC'),
            'token_envio' => (string) Str::uuid()]), AuthorizationException::class);
        $this->assertSame($reservas, Reserva::query()->count());

        $pendiente = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 08:30', Operacion::ZONA));
        $this->actingAs($this->admin)->patch(route('recursos.reservas.activar', [$this->taladro, $pendiente]), $this->datosEntrega())->assertForbidden();
        $this->assertThrows(fn () => app(CambiarEstadoReserva::class)->activar($this->admin, $pendiente, $this->datosEntrega()), AuthorizationException::class);
        $this->actingAs($this->admin)->patch(route('recursos.reservas.cancelar', [$this->taladro, $pendiente]), ['motivo' => 'Cancelación administrativa'])->assertForbidden();
        $this->assertSame([EstadoReserva::Reservada, 0], [$pendiente->fresh()->estado, MovimientoReserva::query()->count()]);

        // El Supervisor del área custodia entrega; el Administrador no registra la devolución ni la libera.
        $this->actingAs($this->laura)->patch(route('recursos.reservas.activar', [$this->taladro, $pendiente]), $this->datosEntrega())->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('recursos.reservas.devolver', [$this->taladro, $pendiente]),
            ['cantidad' => 1, 'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->admin)->patch(route('recursos.reservas.liberar', [$this->taladro, $pendiente]))->assertForbidden();
        $this->assertSame([EstadoReserva::EnUso, 1], [$pendiente->fresh()->estado, MovimientoReserva::query()->count()]);
        $this->assertSame($auditoria, $this->auditoria($this->admin));

        // La ficha sigue visible, sin formularios de reserva ni movimientos.
        $this->actingAs($this->admin)->get(route('recursos.show', $this->taladro))->assertOk()
            ->assertDontSee(route('recursos.reservas.store', $this->taladro))
            ->assertDontSee(route('recursos.reservas.devolver', [$this->taladro, $pendiente]));
    }

    public function test_m9_reintento_de_un_movimiento_historico_del_administrador_no_le_devuelve_facultades_ni_altera_la_historia(): void
    {
        // Entrega heredada registrada por el Administrador antes del cambio (historia confirmada).
        $reserva = $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 08:30', Operacion::ZONA));
        $datos = $this->datosEntrega();
        app(CambiarEstadoReserva::class)->activar($this->laura, $reserva, $datos);
        $movimiento = MovimientoReserva::query()->sole();
        $movimiento->forceFill(['actor_id' => $this->admin->id])->save();
        $reserva->forceFill(['activada_por_id' => $this->admin->id])->save();
        $antes = [$movimiento->fresh()->toArray(), $reserva->fresh()->toArray()];

        // El mismo formulario reenviado por el Administrador: denegado, sin duplicar ni modificar.
        $this->assertThrows(fn () => app(CambiarEstadoReserva::class)->activar($this->admin, $reserva, $datos), AuthorizationException::class);
        $this->assertSame($antes, [$movimiento->fresh()->toArray(), $reserva->fresh()->toArray()]);
        $this->assertSame(1, MovimientoReserva::query()->count());
        // La historia sigue consultable para el Administrador y para el Supervisor.
        $this->actingAs($this->admin)->get(route('recursos.show', $this->taladro))->assertOk()->assertSee($movimiento->codigo);
        $this->actingAs($this->laura)->get(route('recursos.show', $this->taladro))->assertOk()->assertSee($movimiento->codigo);
    }

    public function test_m9_administrador_no_declara_bajas_ni_cambia_disponibilidad_ni_datos_y_conserva_solo_la_custodia(): void
    {
        $this->actingAs($this->admin)->patch(route('recursos.inactivar', $this->taladro), ['version' => $this->taladro->version,
            'motivo' => 'Baja administrativa del recurso.'])->assertForbidden();
        $this->assertThrows(fn () => app(InactivarRecurso::class)->ejecutar($this->admin, $this->taladro, (int) $this->taladro->fresh()->version,
            'Baja administrativa del recurso.'), AuthorizationException::class);
        $this->assertFalse($this->taladro->fresh()->inactivo());

        // Cambiar la disponibilidad (estado) es una decisión operativa: rechazada sin cambios.
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datosRecurso($this->taladro, ['estado' => 'fuera_servicio']))
            ->assertSessionHasErrors('estado');
        $this->assertSame('disponible', $this->taladro->fresh()->estado->value);

        // B-30/B-17 (decisión 5; D-12 §3.4): los datos del recurso físico ya no son del Administrador; solo la custodia.
        $version = (int) $this->taladro->fresh()->version;
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datosRecurso($this->taladro, ['nombre' => 'Taladro percutor industrial']))
            ->assertSessionHasErrors('nombre');
        $this->assertSame(['Taladro percutor', $version], [$this->taladro->fresh()->nombre, (int) $this->taladro->fresh()->version]);
        $this->assertThrows(fn () => app(ActualizarRecurso::class)->ejecutar($this->admin, $this->taladro->fresh(),
            $this->datosRecurso($this->taladro->fresh(), ['ubicacion' => 'Bodega norte'])), ValidationException::class);
        $taladro = $this->taladro->fresh();
        $this->actingAs($this->admin)->put(route('recursos.update', $taladro), $this->datosRecurso($taladro, ['area_id' => $this->otraArea->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame($this->otraArea->id, (int) $this->taladro->fresh()->area_id);
        $this->assertSame('Taladro percutor', $this->taladro->fresh()->nombre);
        $this->assertFalse(Gate::forUser($this->admin)->allows('create', Recurso::class));
        $this->actingAs($this->admin)->get(route('recursos.create'))->assertForbidden();
        $this->assertTrue(Gate::forUser($this->admin)->allows('asignarCustodia', $this->taladro->fresh()));
        $this->assertTrue(Gate::forUser($this->admin)->allows('verHistorial', $this->taladro->fresh()));
        // Operador y Auditor no asignan custodia.
        foreach ([$this->pedro, $this->auditor] as $actor) {
            $this->assertFalse(Gate::forUser($actor)->allows('asignarCustodia', $this->taladro->fresh()));
            $this->assertFalse(Gate::forUser($actor)->allows('update', $this->taladro->fresh()));
        }

        // El Supervisor del área custodia sí cambia la disponibilidad.
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $this->datosRecurso($this->andamios, ['estado' => 'mantenimiento']))
            ->assertSessionHasNoErrors();
        $this->assertSame('mantenimiento', $this->andamios->fresh()->estado->value);
    }

    public function test_m9_formulario_muestra_al_administrador_la_disponibilidad_sin_ofrecerla_como_editable(): void
    {
        // B-30/D-12 §3.4: para el Administrador la edición es solo el acto de custodia; estado y datos físicos, consulta.
        $html = $this->actingAs($this->admin)->get(route('recursos.edit', $this->taladro))->assertOk()
            ->assertSee('data-solo-custodia', false)->assertSee('Asignar área custodia')
            ->assertDontSee('<select id="estado"', false)
            ->assertSee('<input type="hidden" name="estado" value="disponible">', false)
            ->assertSee($this->taladro->estado->etiqueta())
            ->assertSee('La disponibilidad la decide el Supervisor del área custodia.')
            ->assertSee('<select id="area_id"', false)->getContent();
        foreach (['nombre', 'descripcion', 'observaciones', 'ubicacion'] as $campo) {
            $this->assertStringNotContainsString('id="'.$campo.'"', $html, $campo);
        }
        $this->assertStringNotContainsString('data-tipo-recurso', $html);

        // El alta ya no es del Administrador.
        $this->actingAs($this->admin)->get(route('recursos.create'))->assertForbidden();

        // El Supervisor del área custodia conserva el formulario completo.
        $this->actingAs($this->laura)->get(route('recursos.edit', $this->andamios))->assertOk()
            ->assertSee('<select id="estado"', false)->assertDontSee('La disponibilidad la decide', false)->assertDontSee('data-solo-custodia', false);

        // Enviar el formulario tal como se muestra (sin cambios) se acepta sin versión nueva; manipularlo sigue rechazado.
        $version = (int) $this->taladro->fresh()->version;
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->datosRecurso($this->taladro))->assertSessionHasNoErrors();
        $this->assertSame($version, (int) $this->taladro->fresh()->version);
        $taladro = $this->taladro->fresh();
        $this->actingAs($this->admin)->put(route('recursos.update', $taladro), $this->datosRecurso($taladro, ['estado' => 'mantenimiento']))
            ->assertSessionHasErrors('estado');
        $this->assertSame(['Taladro percutor', 'disponible'], [$taladro->fresh()->nombre, $taladro->fresh()->estado->value]);
    }

    public function test_m9_supervisor_en_alcance_reserva_y_fuera_de_alcance_o_con_designaciones_economicas_no(): void
    {
        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertSessionHasNoErrors();
        $this->assertSame(1, Reserva::query()->count());

        // Supervisor de otra área con designaciones económicas vigente, revocada y vencida sobre esta área: no habilitan M9.
        foreach ([['activa' => true, 'vigente_hasta' => null, 'facultad' => FacultadEconomica::Gestor->value],
            ['activa' => false, 'revocada_at' => now(), 'causa_revocacion' => 'manual', 'vigente_hasta' => null, 'facultad' => FacultadEconomica::Aprobador->value],
            ['activa' => true, 'vigente_hasta' => now()->subDay(), 'facultad' => FacultadEconomica::Conciliador->value]] as $i => $estado) {
            (new DesignacionEconomica)->forceFill($estado + ['user_id' => $this->otroSupervisor->id,
                'area_id' => $this->area->id, 'operacion_id' => $this->operacion->id, 'vigente_desde' => now()->subMonth(),
                'clave_alcance' => $estado['activa'] ? 'b30-'.$i : null])->save();
        }
        $this->actingAs($this->otroSupervisor)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva(['inicio' => '2026-12-03T08:00', 'fin' => '2026-12-03T12:00']))
            ->assertForbidden();
        $this->assertFalse(Gate::forUser($this->otroSupervisor)->allows('gestiona', $this->taladro));
        // Operador y Auditor solo consultan.
        foreach ([$this->pedro, $this->auditor] as $actor) {
            $this->actingAs($actor)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertForbidden();
        }
        $this->assertSame(1, Reserva::query()->count());

        // Revocación inmediata: retirar la supervisión del área corta la facultad en la siguiente petición.
        $this->area->supervisores()->detach($this->laura->id);
        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->andamios), $this->datosReserva())->assertForbidden();
        $this->assertSame(1, Reserva::query()->count());
    }

    public function test_m9_prestamos_b17_siguen_bloqueados_y_el_administrador_no_los_solicita(): void
    {
        $this->actingAs($this->admin)->get(route('prestamos.index'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('prestamos.store'), ['codigo_recurso' => $this->taladro->codigo])->assertForbidden();
        // Sin rutas de aprobación, entrega ni devolución de préstamos.
        foreach (['prestamos.aprobar', 'prestamos.rechazar', 'prestamos.entregar', 'prestamos.devolver', 'prestamos.decidir'] as $ruta) {
            $this->assertFalse(app('router')->has($ruta), $ruta);
        }
    }
}
