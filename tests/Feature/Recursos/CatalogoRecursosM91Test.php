<?php

namespace Tests\Feature\Recursos;

use App\Actions\Recursos\ActualizarRecurso;
use App\Actions\Recursos\CrearRecurso;
use App\Actions\Recursos\InactivarRecurso;
use App\Enums\EstadoRecurso;
use App\Enums\EstadoReserva;
use App\Enums\TipoRecurso;
use App\Models\Activo;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Subarea;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * M9.1 (RF-072, UX-42–44): catálogo de recursos individuales y por cantidad, contexto organizativo
 * (área → proceso → subárea → activo M3), capacidad, estado administrativo, inactivación, concurrencia
 * optimista, idempotencia y permisos de los cuatro roles. No crea reservas: el motor formal es M9.2.
 */
class CatalogoRecursosM91Test extends TestCase
{
    use ContextoActivos, ContextoRecursos, RefreshDatabase;

    private Proceso $hidro;

    private Proceso $electrico;

    private Proceso $logistica;

    private Subarea $bombeo;

    private Subarea $tableros;

    private Activo $bomba;

    private Activo $tablero;

    private User $custodio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararRecursos();
        // Laura supervisa Mantenimiento y solo tiene asignado HIDRO; ELEC es del área pero no suyo.
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidrosanitario', 'area_id' => $this->area->id]);
        $this->electrico = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico', 'area_id' => $this->area->id]);
        $this->logistica = $this->proceso(['codigo' => 'LOGI', 'nombre' => 'Logística', 'area_id' => $this->otraArea->id]);
        $this->hidro->usuarios()->attach($this->laura->id, ['activo' => true]);
        $this->logistica->usuarios()->attach($this->otroSupervisor->id, ['activo' => true]);
        $this->bombeo = $this->subarea($this->hidro, ['codigo' => 'BOMB', 'nombre' => 'Bombeo']);
        $this->tableros = $this->subarea($this->electrico, ['codigo' => 'TAB', 'nombre' => 'Tableros']);
        $tipo = $this->tipo([$this->hidro, $this->electrico]);
        $this->bomba = $this->activo($this->hidro, $tipo, ['codigo' => 'ACT-BOMBA', 'nombre' => 'Bomba principal', 'subarea_id' => $this->bombeo->id,
            'especificaciones' => 'Grundfos 15 HP']);
        $this->tablero = $this->activo($this->electrico, $tipo, ['codigo' => 'ACT-TAB', 'nombre' => 'Tablero general']);
        // B-30/D-12 §3.4: el alta y la edición de recursos físicos son del Supervisor del área custodia, no del Administrador.
        // Un custodio con ambas áreas y los tres procesos permite probar las validaciones del catálogo con el actor vigente.
        $this->custodio = User::factory()->rol('supervisor')->create(['name' => 'Custodio de recursos', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->custodio->id);
        $this->otraArea->supervisores()->attach($this->custodio->id);
        foreach ([$this->hidro, $this->electrico, $this->logistica] as $proceso) {
            $proceso->usuarios()->attach($this->custodio->id, ['activo' => true]);
        }
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'codigo' => 'BOM-REC-01',
            'token_envio' => (string) Str::uuid(),
            'nombre' => 'Bomba portátil de achique',
            'categoria' => 'equipos',
            'tipo' => 'individual',
            'estado' => 'disponible',
            'area_id' => $this->area->id,
        ];
    }

    private function cantidad(array $cambios = []): array
    {
        return $this->datos($cambios + ['codigo' => 'AND-REC-01', 'nombre' => 'Andamios tubulares', 'categoria' => 'herramientas',
            'tipo' => 'cantidad', 'cantidad_total' => 25, 'unidad' => 'cuerpos']);
    }

    private function edicion(Recurso $recurso, array $cambios = []): array
    {
        $recurso->refresh();

        return $cambios + [
            'nombre' => $recurso->nombre, 'categoria' => $recurso->categoria->value, 'tipo' => $recurso->tipo->value,
            'cantidad_total' => $recurso->cantidad_total, 'unidad' => $recurso->unidad, 'estado' => $recurso->estado->value,
            'area_id' => $recurso->area_id, 'proceso_id' => $recurso->proceso_id, 'subarea_id' => $recurso->subarea_id,
            'activo_id' => $recurso->activo_id, 'version' => $recurso->version,
        ];
    }

    /** Errores de validación de una llamada directa a una acción (sin Form Request). */
    private function erroresDe(callable $llamada): array
    {
        try {
            $llamada();
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }
        $this->fail('Se esperaba un error de validación.');
    }

    private function crearDirecto(array $datos): Recurso
    {
        return app(CrearRecurso::class)->ejecutar($this->custodio, $datos);
    }

    /** B-30: inactivar es una baja operativa; la registra el Supervisor del área custodia (no el Administrador). */
    private function inactivar(Recurso $recurso, string $motivo = 'Equipo dado de baja por obsolescencia'): void
    {
        $custodio = (int) $recurso->fresh()->area_id === $this->otraArea->id ? $this->otroSupervisor : $this->laura;
        $this->actingAs($custodio)->patch(route('recursos.inactivar', $recurso), ['version' => $recurso->fresh()->version, 'motivo' => $motivo])
            ->assertSessionHasNoErrors();
    }

    // Creación

    public function test_crea_un_recurso_individual_con_capacidad_uno_auditoria_y_sin_reservas(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['codigo' => ' bom-rec-01 ', 'cantidad_total' => 7, 'unidad' => 'kg']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $recurso = Recurso::query()->where('codigo', 'BOM-REC-01')->firstOrFail();
        $this->assertSame([TipoRecurso::Individual, 1, null, 1, EstadoRecurso::Disponible], [$recurso->tipo, $recurso->cantidad_total, $recurso->unidad, $recurso->version, $recurso->estado]);
        $this->assertSame($this->custodio->id, $recurso->creado_por_id);
        $this->assertSame(0, $recurso->reservas()->count());
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.creado')->where('entidad_id', $recurso->id)->first();
        $this->assertStringContainsString('BOM-REC-01', (string) $evento->valores);
    }

    public function test_crea_un_recurso_por_cantidad_con_capacidad_entera_y_unidad(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad())->assertSessionHasNoErrors();
        $recurso = Recurso::query()->where('codigo', 'AND-REC-01')->firstOrFail();
        $this->assertSame([TipoRecurso::Cantidad, 25, 'cuerpos'], [$recurso->tipo, $recurso->cantidad_total, $recurso->unidad]);
    }

    public function test_el_codigo_es_unico_sin_distinguir_mayusculas_y_el_mensaje_no_revela_el_registro(): void
    {
        // VE-00003 pertenece a otra área: Laura no lo ve, pero el código sigue siendo único globalmente.
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['codigo' => 've-00003']))->assertSessionHasErrors('codigo');
        $mensaje = session('errors')->first('codigo');
        $this->assertStringNotContainsString('Camión', $mensaje);
        $this->assertStringNotContainsString('Logística', $mensaje);
        $this->assertSame(['codigo'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['codigo' => 'eq-00001', 'cantidad_total' => 1]))));
        $this->assertSame(['codigo'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['codigo' => '-MAL-', 'cantidad_total' => 1]))));
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_el_nombre_es_obligatorio_tambien_en_la_accion(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['nombre' => '  ']))->assertSessionHasErrors('nombre');
        $this->assertSame(['nombre'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['nombre' => null, 'cantidad_total' => 1]))));
        $this->assertSame(3, Recurso::query()->count());
    }

    // Capacidad

    public function test_un_recurso_individual_solo_admite_capacidad_uno_en_la_accion(): void
    {
        $this->assertSame(['cantidad_total'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['cantidad_total' => 5]))));
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_la_capacidad_por_cantidad_debe_ser_un_entero_positivo(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['cantidad_total' => 1]))->assertSessionHasNoErrors();
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['codigo' => 'AND-2', 'cantidad_total' => '2.5']))->assertSessionHasErrors('cantidad_total');
        $this->assertSame(['cantidad_total'], $this->erroresDe(fn () => $this->crearDirecto($this->cantidad(['codigo' => 'AND-3', 'cantidad_total' => '2.5']))));
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['codigo' => 'AND-4', 'cantidad_total' => 1000001]))->assertSessionHasErrors('cantidad_total');
    }

    public function test_la_capacidad_cero_se_rechaza(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['cantidad_total' => 0]))->assertSessionHasErrors('cantidad_total');
        $this->assertSame(['cantidad_total'], $this->erroresDe(fn () => $this->crearDirecto($this->cantidad(['cantidad_total' => 0]))));
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_la_capacidad_negativa_se_rechaza(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['cantidad_total' => -4]))->assertSessionHasErrors('cantidad_total');
        $this->assertSame(['cantidad_total'], $this->erroresDe(fn () => $this->crearDirecto($this->cantidad(['cantidad_total' => -4]))));
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_una_modalidad_inexistente_se_rechaza(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['tipo' => 'lote']))->assertSessionHasErrors('tipo');
        $this->assertSame(['tipo'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['tipo' => 'lote', 'cantidad_total' => 1]))));
        // Estado «inactivo» u ocupación manual («reservado») tampoco se eligen al registrar.
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['estado' => 'inactivo']))->assertSessionHasErrors('estado');
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['estado' => 'reservado']))->assertSessionHasErrors('estado');
        $this->assertSame(['estado'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['estado' => 'inactivo', 'cantidad_total' => 1]))));
    }

    public function test_la_unidad_debe_ser_coherente_con_la_modalidad_y_no_monetaria(): void
    {
        $this->assertSame(['unidad'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['cantidad_total' => 1, 'unidad' => 'kg']))));
        foreach (['USD', 'Lempiras', 'L. 500', '12', '$'] as $unidad) {
            $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['unidad' => $unidad]))->assertSessionHasErrors('unidad');
        }
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['unidad' => '']))->assertSessionHasErrors('unidad');
        $this->assertSame(3, Recurso::query()->count());
    }

    // Contexto organizativo

    public function test_el_area_es_obligatoria_y_activa(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['area_id' => null]))->assertSessionHasErrors('area_id');
        $this->assertSame(['area_id'], $this->erroresDe(fn () => $this->crearDirecto($this->datos(['area_id' => null, 'cantidad_total' => 1]))));
    }

    public function test_subarea_o_activo_sin_proceso_se_rechazan(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['subarea_id' => $this->bombeo->id]))->assertSessionHasErrors('proceso_id');
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['activo_id' => $this->bomba->id]))->assertSessionHasErrors('proceso_id');
        // Un proceso de otra área custodio tampoco se acepta.
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->logistica->id]))->assertSessionHasErrors('proceso_id');
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_una_subarea_de_otro_proceso_se_rechaza(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->hidro->id, 'subarea_id' => $this->tableros->id]))
            ->assertSessionHasErrors('subarea_id');
        $inactiva = $this->subarea($this->hidro, ['activo' => false]);
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->hidro->id, 'subarea_id' => $inactiva->id]))
            ->assertSessionHasErrors('subarea_id');
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_un_activo_de_otro_proceso_se_rechaza_con_el_mismo_mensaje_que_uno_inexistente(): void
    {
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->hidro->id, 'activo_id' => $this->tablero->id]))
            ->assertSessionHasErrors('activo_id');
        $ajeno = session('errors')->first('activo_id');
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->hidro->id, 'activo_id' => 999999]))
            ->assertSessionHasErrors('activo_id');
        $this->assertSame($ajeno, session('errors')->first('activo_id'));
        // Un recurso por cantidad no representa un activo.
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad(['proceso_id' => $this->hidro->id, 'activo_id' => $this->bomba->id]))
            ->assertSessionHasErrors('activo_id');
        $this->assertSame(3, Recurso::query()->count());
    }

    public function test_vincula_un_activo_m3_valido_tomando_su_subarea_sin_duplicar_su_ficha(): void
    {
        $antes = DB::table('activos')->where('id', $this->bomba->id)->first();
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->hidro->id, 'activo_id' => $this->bomba->id]))
            ->assertSessionHasNoErrors();
        $recurso = Recurso::query()->where('codigo', 'BOM-REC-01')->firstOrFail();
        $this->assertSame([$this->hidro->id, $this->bombeo->id, $this->bomba->id], [$recurso->proceso_id, $recurso->subarea_id, $recurso->activo_id]);
        $this->assertEquals($antes, DB::table('activos')->where('id', $this->bomba->id)->first());

        $this->actingAs($this->laura)->get(route('recursos.show', $recurso))->assertOk()
            ->assertSee('ACT-BOMBA')->assertSee('Ver ficha del activo')->assertDontSee('Grundfos 15 HP');
        // Marca y serie se leen del activo; un segundo recurso no puede representar el mismo activo.
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['codigo' => 'OTRO', 'proceso_id' => $this->hidro->id, 'activo_id' => $this->bomba->id]))
            ->assertSessionHasErrors('activo_id');
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['codigo' => 'OTRO', 'proceso_id' => $this->electrico->id,
            'activo_id' => $this->tablero->id, 'numero_serie' => 'SN-1']))->assertSessionHasErrors('numero_serie');
        // Subárea distinta de la del activo.
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->datos(['codigo' => 'OTRO', 'proceso_id' => $this->electrico->id,
            'subarea_id' => $this->tableros->id, 'activo_id' => $this->tablero->id]))->assertSessionHasErrors('activo_id');
    }

    // Edición, concurrencia y doble envío

    public function test_la_edicion_autorizada_incrementa_la_version_y_audita_los_cambios(): void
    {
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $this->edicion($this->andamios, [
            'nombre' => 'Andamio modular certificado', 'cantidad_total' => 12, 'proceso_id' => $this->hidro->id, 'observaciones' => 'Nota privada']))
            ->assertRedirect(route('recursos.show', $this->andamios))->assertSessionHasNoErrors();
        $fresco = $this->andamios->fresh();
        $this->assertSame(['Andamio modular certificado', 12, $this->hidro->id, 2], [$fresco->nombre, $fresco->cantidad_total, $fresco->proceso_id, $fresco->version]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->where('entidad_id', $this->andamios->id)->latest('id')->first();
        $this->assertStringContainsString('proceso_id', (string) $evento->valores);
        $this->assertStringNotContainsString('Nota privada', (string) $evento->valores.$evento->campos);
        // El código es permanente.
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), $this->edicion($this->andamios, ['codigo' => 'NUEVO']))->assertSessionHasErrors('codigo');
        $this->assertSame('IN-00002', $this->andamios->fresh()->codigo);
    }

    public function test_un_formulario_obsoleto_no_sobrescribe_cambios_ajenos(): void
    {
        $leido = $this->edicion($this->andamios);
        $this->actingAs($this->custodio)->put(route('recursos.update', $this->andamios), ['nombre' => 'Cambio del custodio'] + $leido)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put(route('recursos.update', $this->andamios), ['nombre' => 'Cambio de Laura'] + $leido)->assertSessionHasErrors('version');
        $this->assertSame(['Cambio del custodio', 2], [$this->andamios->fresh()->nombre, $this->andamios->fresh()->version]);
        $this->assertSame(['version'], $this->erroresDe(fn () => app(ActualizarRecurso::class)->ejecutar($this->laura, $this->andamios, ['nombre' => 'Otro'] + $leido)));
    }

    public function test_el_doble_envio_no_duplica_altas_ni_versiones(): void
    {
        $datos = $this->datos();
        $this->actingAs($this->custodio)->post(route('recursos.store'), $datos)->assertSessionHasNoErrors();
        $primero = Recurso::query()->where('codigo', 'BOM-REC-01')->firstOrFail();
        // El mismo formulario reenviado devuelve el recurso ya registrado (aunque el código ya exista).
        $this->assertTrue($primero->is($this->crearDirecto($datos + ['cantidad_total' => 1])));
        $this->assertSame(1, Recurso::query()->where('token_envio', $datos['token_envio'])->count());
        // Otro actor no puede reutilizar el token.
        $this->assertSame(['token_envio'], $this->erroresDe(fn () => app(CrearRecurso::class)->ejecutar($this->laura, ['codigo' => 'X-2', 'cantidad_total' => 1] + $datos)));

        $edicion = $this->edicion($this->andamios, ['nombre' => 'Andamio editado']);
        $this->actingAs($this->custodio)->put(route('recursos.update', $this->andamios), $edicion)->assertSessionHasNoErrors();
        $this->actingAs($this->custodio)->put(route('recursos.update', $this->andamios), $edicion)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->andamios->fresh()->version);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.actualizado')->where('entidad_id', $this->andamios->id)->count());
    }

    // Inactivación

    public function test_la_inactivacion_exige_motivo_y_registra_actor_fecha_y_estados(): void
    {
        $this->actingAs($this->laura)->patch(route('recursos.inactivar', $this->taladro), ['version' => 1, 'motivo' => 'corto'])->assertSessionHasErrors('motivo', null, 'inactivacion');
        $this->actingAs($this->laura)->patch(route('recursos.inactivar', $this->taladro), ['version' => 1, 'motivo' => 'Equipo con daño irreparable en el motor'])->assertSessionHasNoErrors();
        $fresco = $this->taladro->fresh();
        $this->assertSame([EstadoRecurso::Inactivo, $this->laura->id, 'Equipo con daño irreparable en el motor', 2],
            [$fresco->estado, $fresco->inactivado_por_id, $fresco->motivo_inactivacion, $fresco->version]);
        $this->assertTrue($fresco->inactivado_at->equalTo(now()));
        $evento = DB::table('eventos_auditoria')->where('accion', 'recurso.inactivado')->where('entidad_id', $this->taladro->id)->first();
        $valores = json_decode((string) $evento->valores, true);
        $this->assertSame(['antes' => 'disponible', 'despues' => 'inactivo'], $valores['estado']);
        $this->assertStringNotContainsString('motor', (string) $evento->valores);
        // Repetir el mismo envío no genera otro evento; con reservas vigentes se rechaza.
        app(InactivarRecurso::class)->ejecutar($this->laura, $this->taladro, 1, 'Equipo con daño irreparable en el motor');
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.inactivado')->count());
        $reserva = $this->reserva($this->andamios, '2026-12-03 08:00', '2026-12-03 12:00', ['cantidad' => 2]);
        $this->actingAs($this->laura)->patch(route('recursos.inactivar', $this->andamios), ['version' => 1, 'motivo' => 'Retiro del inventario operativo'])
            ->assertSessionHasErrors('motivo', null, 'inactivacion');
        $this->assertStringContainsString($reserva->codigo, session('errors')->getBag('inactivacion')->first('motivo'));
        $this->assertSame(EstadoRecurso::Disponible, $this->andamios->fresh()->estado);
    }

    public function test_un_recurso_inactivo_conserva_reservas_historicas_y_no_se_edita_ni_reserva(): void
    {
        $historica = $this->reserva($this->taladro, '2026-12-03 08:00', '2026-12-03 12:00', ['estado' => EstadoReserva::Cancelada,
            'cancelada_por_id' => $this->laura->id, 'cancelada_at' => now(), 'motivo_cancelacion' => 'Cambio de plan']);
        $this->inactivar($this->taladro);
        $this->assertSame(1, $this->taladro->reservas()->count());
        $this->assertSame(EstadoReserva::Cancelada, $historica->fresh()->estado);
        $this->actingAs($this->admin)->get(route('recursos.edit', $this->taladro))->assertForbidden();
        $this->actingAs($this->admin)->put(route('recursos.update', $this->taladro), $this->edicion($this->taladro))->assertForbidden();
        $this->actingAs($this->admin)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertForbidden();
        $this->actingAs($this->admin)->patch(route('recursos.inactivar', $this->taladro), ['version' => 2, 'motivo' => 'Segunda inactivación'])->assertForbidden();
        // B-30: la supervisora custodia (que sí gestiona recursos activos) tampoco reserva ni reinactiva un recurso inactivo.
        $this->actingAs($this->laura)->get(route('recursos.edit', $this->taladro))->assertForbidden();
        $this->actingAs($this->laura)->post(route('recursos.reservas.store', $this->taladro), $this->datosReserva())->assertForbidden();
        $this->actingAs($this->laura)->patch(route('recursos.inactivar', $this->taladro), ['version' => 2, 'motivo' => 'Segunda inactivación'])->assertForbidden();
        $this->assertSame(1, $this->taladro->reservas()->count());
        $this->actingAs($this->admin)->delete(route('recursos.show', $this->taladro))->assertStatus(405);
        $this->actingAs($this->admin)->get(route('recursos.show', $this->taladro))->assertOk()
            ->assertSee('Recurso inactivo')->assertSee($historica->codigo)->assertSee('Recurso inactivado')->assertDontSee('Editar recurso');
    }

    public function test_la_inactivacion_fuera_de_alcance_se_rechaza(): void
    {
        $proceso = Recurso::factory()->en($this->area)->create(['codigo' => 'ELE-01', 'proceso_id' => $this->electrico->id]);
        foreach ([[$this->laura, $this->ajeno], [$this->laura, $proceso], [$this->otroSupervisor, $this->taladro], [$this->pedro, $this->taladro], [$this->auditor, $this->taladro]] as [$actor, $recurso]) {
            $this->actingAs($actor)->patch(route('recursos.inactivar', $recurso), ['version' => 1, 'motivo' => 'Intento fuera de alcance'])->assertForbidden();
        }
        $this->expectException(AuthorizationException::class);
        app(InactivarRecurso::class)->ejecutar($this->laura, $proceso, 1, 'Llamada directa fuera de alcance');
    }

    // Permisos por rol

    /**
     * B-30/D-12 §3.4 (antes «el Administrador gestiona recursos de cualquier área»): el Administrador consulta todos y
     * asigna o cambia el área custodia como acto administrativo, pero no registra recursos ni edita sus datos físicos.
     */
    public function test_el_administrador_consulta_y_asigna_custodia_sin_registrar_ni_editar_datos(): void
    {
        $this->actingAs($this->admin)->get(route('recursos.create'))->assertForbidden();
        $this->actingAs($this->admin)->post(route('recursos.store'), $this->datos(['area_id' => $this->otraArea->id, 'proceso_id' => $this->logistica->id]))
            ->assertForbidden();
        $this->assertFalse(Recurso::query()->where('codigo', 'BOM-REC-01')->exists());
        $this->actingAs($this->admin)->put(route('recursos.update', $this->ajeno), $this->edicion($this->ajeno, ['nombre' => 'Renombrado por administración']))
            ->assertSessionHasErrors('nombre');
        $this->actingAs($this->admin)->put(route('recursos.update', $this->ajeno), $this->edicion($this->ajeno, ['proceso_id' => $this->logistica->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame([(int) $this->logistica->id, 'Camión grúa'], [(int) $this->ajeno->fresh()->proceso_id, $this->ajeno->fresh()->nombre]);
        $this->actingAs($this->admin)->get(route('recursos.index'))->assertOk()->assertSee('VE-00003')->assertSee('LOGI');
    }

    public function test_el_supervisor_gestiona_en_su_area_y_proceso_asignado(): void
    {
        $this->actingAs($this->laura)->get(route('recursos.create'))->assertOk()->assertSee('HIDRO')->assertDontSee('ELEC · Eléctrico')->assertDontSee('LOGI')
            ->assertSee('ACT-BOMBA')->assertDontSee('ACT-TAB');
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->hidro->id, 'subarea_id' => $this->bombeo->id]))->assertSessionHasNoErrors();
        $recurso = Recurso::query()->where('codigo', 'BOM-REC-01')->firstOrFail();
        $this->actingAs($this->laura)->get(route('recursos.edit', $recurso))->assertOk();
        $this->actingAs($this->laura)->put(route('recursos.update', $recurso), $this->edicion($recurso, ['nombre' => 'Bomba de achique 2"']))->assertSessionHasNoErrors();
    }

    public function test_el_supervisor_no_accede_a_procesos_no_asignados_ni_a_otras_areas(): void
    {
        $electrico = Recurso::factory()->en($this->area)->create(['codigo' => 'ELE-01', 'nombre' => 'Megóhmetro', 'proceso_id' => $this->electrico->id]);
        $this->actingAs($this->laura)->get(route('recursos.index'))->assertOk()->assertSee('EQ-00001')->assertDontSee('ELE-01')->assertDontSee('VE-00003');
        $this->actingAs($this->laura)->get(route('recursos.show', $electrico))->assertForbidden();
        $this->actingAs($this->laura)->get(route('recursos.edit', $electrico))->assertForbidden();
        $this->actingAs($this->laura)->put(route('recursos.update', $electrico), $this->edicion($electrico))->assertForbidden();
        // Un proceso no asignado y uno inexistente responden igual (sin enumeración).
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['proceso_id' => $this->electrico->id]))->assertSessionHasErrors('proceso_id');
        $noAsignado = session('errors')->first('proceso_id');
        $this->actingAs($this->laura)->post(route('recursos.store'), $this->datos(['proceso_id' => 999999]))->assertSessionHasErrors('proceso_id');
        $this->assertSame($noAsignado, session('errors')->first('proceso_id'));
        // Mover un recurso propio a un proceso ajeno tampoco.
        $this->actingAs($this->laura)->put(route('recursos.update', $this->taladro), $this->edicion($this->taladro, ['proceso_id' => $this->electrico->id]))->assertSessionHasErrors('proceso_id');
        $this->assertNull($this->taladro->fresh()->proceso_id);
        // Revocar la asignación retira el acceso a los recursos del proceso.
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'HID-01', 'proceso_id' => $this->hidro->id]);
        $this->actingAs($this->laura)->get(route('recursos.show', $recurso))->assertOk();
        $this->hidro->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->actingAs($this->laura)->get(route('recursos.show', $recurso))->assertForbidden();
    }

    public function test_el_operador_consulta_lo_vinculado_a_su_trabajo_y_no_gestiona(): void
    {
        $actividad = $this->actividadDe();
        $this->reserva($this->taladro, '2026-12-02 08:00', '2026-12-02 12:00', ['actividad_id' => $actividad->id]);
        $this->actingAs($this->pedro)->get(route('recursos.show', $this->taladro))->assertOk()->assertDontSee('Inactivar…')->assertDontSee('Editar recurso');
        $this->actingAs($this->pedro)->get(route('recursos.show', $this->andamios))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('recursos.create'))->assertForbidden();
        $this->actingAs($this->pedro)->post(route('recursos.store'), $this->datos())->assertForbidden();
        $this->actingAs($this->pedro)->put(route('recursos.update', $this->taladro), $this->edicion($this->taladro))->assertForbidden();
        $this->expectException(AuthorizationException::class);
        $this->crearDirectoComo($this->pedro);
    }

    private function crearDirectoComo($actor): void
    {
        app(CrearRecurso::class)->ejecutar($actor, $this->datos(['cantidad_total' => 1]));
    }

    public function test_el_auditor_consulta_solo_recursos_de_procesos_asignados_incluido_historial_sin_acciones(): void
    {
        $this->ajeno->forceFill(['proceso_id' => $this->logistica->id])->save();
        $this->logistica->usuarios()->attach($this->auditor->id, ['activo' => true]);
        $this->inactivar($this->ajeno);
        $this->actingAs($this->auditor)->get(route('recursos.index', ['estado' => 'inactivo']))->assertOk()->assertSee('VE-00003')->assertDontSee('Nuevo recurso');
        $this->actingAs($this->auditor)->get(route('recursos.show', $this->ajeno))->assertOk()->assertSee('Historial de auditoría')
            ->assertSee('Recurso inactivado')->assertDontSee('Inactivar…')->assertDontSee('Editar recurso')->assertDontSee('Nueva reserva');
        $this->actingAs($this->auditor)->post(route('recursos.store'), $this->datos())->assertForbidden();
        $this->actingAs($this->auditor)->patch(route('recursos.inactivar', $this->taladro), ['version' => 1, 'motivo' => 'Auditor intentando cambiar'])->assertForbidden();
        $this->get(route('recursos.show', $this->taladro))->assertForbidden();
        $this->assertSame(EstadoRecurso::Disponible, $this->taladro->fresh()->estado);
    }

    // Catálogo (UX-42)

    public function test_el_listado_filtra_por_proceso_estado_y_modalidad_sin_ampliar_alcance(): void
    {
        Recurso::factory()->en($this->area)->create(['codigo' => 'HID-01', 'nombre' => 'Bomba dosificadora', 'proceso_id' => $this->hidro->id]);
        Recurso::factory()->en($this->otraArea)->create(['codigo' => 'LOG-01', 'proceso_id' => $this->logistica->id]);
        $this->inactivar($this->andamios);

        $this->actingAs($this->laura)->get(route('recursos.index', ['proceso' => $this->hidro->id]))->assertOk()->assertSee('HID-01')->assertDontSee('EQ-00001');
        $this->actingAs($this->laura)->get(route('recursos.index', ['proceso' => $this->logistica->id]))->assertDontSee('LOG-01')->assertSee('No se encontraron recursos');
        $this->actingAs($this->laura)->get(route('recursos.index', ['estado' => 'inactivo']))->assertSee('IN-00002')->assertDontSee('EQ-00001');
        $this->actingAs($this->laura)->get(route('recursos.index', ['tipo' => 'cantidad']))->assertSee('IN-00002')->assertDontSee('HID-01');
        $this->actingAs($this->laura)->get(route('recursos.index'))->assertSee('Capacidad total no es disponibilidad')
            ->assertViewHas('procesos', fn ($p) => $p->pluck('codigo')->all() === ['HIDRO']);
        $this->actingAs($this->laura)->get(route('recursos.index', ['proceso' => 'x']))->assertSessionHasErrors('proceso');
    }

    public function test_el_listado_pagina_los_resultados(): void
    {
        Recurso::factory()->count(20)->en($this->area)->sequence(fn ($s) => ['codigo' => sprintf('PAG-%02d', $s->index + 1)])->create();
        $this->actingAs($this->admin)->get(route('recursos.index'))->assertOk()->assertSee('EQ-00001')->assertDontSee('PAG-20');
        $this->actingAs($this->admin)->get(route('recursos.index', ['page' => 2]))->assertOk()->assertSee('PAG-20')->assertDontSee('EQ-00001');
    }

    public function test_un_recurso_inactivo_permanece_en_el_catalogo_y_su_historial(): void
    {
        $this->inactivar($this->taladro, 'Baja definitiva registrada por inventario');
        $this->actingAs($this->admin)->get(route('recursos.index'))->assertSee('EQ-00001')->assertSee('Inactivo')
            ->assertViewHas('contadores', fn (array $c) => $c['total'] === 3 && $c['disponibles'] === 2 && $c['no_disponibles'] === 1);
        $this->actingAs($this->admin)->get(route('recursos.show', $this->taladro))->assertSee('Baja definitiva registrada por inventario')->assertSee('Laura Gómez');
        $this->assertNotNull($this->taladro->fresh());
    }

    public function test_crear_un_recurso_no_genera_reservas_ni_ordenes_ficticias(): void
    {
        $ordenes = Operacion::query()->count();
        $this->actingAs($this->custodio)->post(route('recursos.store'), $this->cantidad())->assertSessionHasNoErrors();
        $recurso = Recurso::query()->where('codigo', 'AND-REC-01')->firstOrFail();
        $this->assertSame([0, 0, $ordenes], [Reserva::query()->count(), $recurso->reservas()->count(), Operacion::query()->count()]);
        $this->actingAs($this->admin)->get(route('recursos.show', $recurso))->assertOk()
            ->assertSee('Reservas:')->assertSee('pendiente de M9.2')->assertSee('No hay reservas vigentes')
            ->assertSee('Todavía no hay reservas cerradas')->assertSee('25 cuerpos');
        $this->actingAs($this->admin)->get(route('recursos.index', ['q' => 'AND-REC']))->assertSee('25 de 25 cuerpos');
    }
}
