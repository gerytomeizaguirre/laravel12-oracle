<?php

namespace Tests\Feature\Proyectos;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoTicket;
use App\Enums\TipoEjecucion;
use App\Models\Area;
use App\Models\AsignacionEjecutor;
use App\Models\Evidencia;
use App\Models\EvidenciaTicket;
use App\Models\Operacion;
use App\Models\Proyecto;
use App\Models\Ticket;
use App\Models\User;
use App\Models\VinculoTicketProyecto;
use App\Policies\ProyectoPolicy;
use App\Queries\Operaciones\IncidenciasDeOrden;
use App\Queries\Proyectos\CondicionesEjecutorEntregable;
use App\Queries\Proyectos\IndicadoresEntregablesProyecto;
use App\Queries\Tickets\VigenciaResolucionTicket;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

class SeguimientoM85Test extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $supervisor;

    private User $operador;

    private Proyecto $proyecto;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $area = Area::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $this->supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $this->operador = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $area->supervisores()->attach($this->supervisor);
        $proceso->usuarios()->attach($this->supervisor, ['activo' => true]);
        $proceso->usuarios()->attach($this->operador, ['activo' => true]);
        $orden = Operacion::factory()->en($area, $this->supervisor)->create(['proceso_id' => $proceso->id]);
        $this->proyecto = Proyecto::query()->forceCreate([
            'codigo' => 'PRY-T-001', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $orden->id,
            'alcance' => 'Alcance de prueba', 'modalidad' => 'interna', 'creado_por_id' => $this->supervisor->id,
        ]);
        $this->ticket = Ticket::query()->forceCreate([
            'codigo' => 'TK-T-001', 'token_envio' => (string) Str::uuid(), 'tipo' => 'falla',
            'titulo' => 'Falla en el proceso', 'descripcion' => 'Reporte original que debe conservarse.',
            'proceso_id' => $proceso->id, 'creado_por_id' => $this->operador->id,
            'prioridad' => 'media', 'estado' => EstadoTicket::Asignado->value,
            'responsable_id' => $this->operador->id, 'clasificado_por_id' => $this->supervisor->id,
            'clasificado_at' => now(),
        ]);
    }

    private function vincular(array $cambios = []): TestResponse
    {
        return $this->actingAs($this->supervisor)->post(route('tickets.proyecto.store', $this->ticket), $cambios + [
            'proyecto_id' => $this->proyecto->id, 'version' => $this->ticket->fresh()->version,
            'token_envio' => (string) Str::uuid(),
        ]);
    }

    public function test_asociacion_auditoria_e_idempotencia_sin_alterar_reporte(): void
    {
        $token = (string) Str::uuid();
        $datos = ['token_envio' => $token];
        $this->vincular($datos)->assertRedirect(route('tickets.show', $this->ticket));
        $this->vincular($datos + ['version' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('vinculos_ticket_proyecto', 1);
        $this->assertSame('Reporte original que debe conservarse.', $this->ticket->fresh()->descripcion);
        $this->assertDatabaseHas('eventos_auditoria', ['entidad_tipo' => 'ticket', 'entidad_id' => $this->ticket->id,
            'accion' => 'ticket.proyecto_vinculado']);
    }

    public function test_tickets_abiertos_bloquean_m7_y_sin_asociaciones_la_consulta_completa_cumple(): void
    {
        $control = app(IncidenciasDeOrden::class);
        $this->assertSame(EstadoRequisito::Cumplido, $control->requisito($this->proyecto->operacion)->estado);
        $this->vincular()->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Pendiente, $control->requisito($this->proyecto->operacion)->estado);
        $this->assertSame(EstadoOperacion::Borrador, $this->proyecto->operacion->fresh()->estado);
        $this->assertSame(EstadoRequisito::Pendiente, app(VigenciaResolucionTicket::class)
            ->requisitoTecnico($this->ticket->fresh())['estado']);
        $this->assertSame(0, $this->proyecto->operacion->recepciones()->count());
    }

    public function test_sin_clasificacion_o_con_proyecto_cancelado_se_rechaza(): void
    {
        $this->ticket->forceFill(['clasificado_at' => null, 'estado' => EstadoTicket::PendienteClasificacion])->save();
        $this->vincular()->assertSessionHasErrors('ticket');
        $this->ticket->forceFill(['clasificado_at' => now(), 'estado' => EstadoTicket::Asignado])->save();
        $this->proyecto->operacion->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        $this->vincular()->assertSessionHasErrors('proyecto_id');
        $this->assertDatabaseCount('vinculos_ticket_proyecto', 0);
    }

    public function test_alcance_y_roles_impiden_vinculacion_ajena(): void
    {
        $otro = $this->proceso(['area_id' => Area::factory()->create()->id]);
        $this->ticket->forceFill(['proceso_id' => $otro->id])->saveQuietly();
        $this->vincular()->assertForbidden();
        $this->ticket->forceFill(['proceso_id' => $this->proyecto->operacion->proceso_id])->saveQuietly();
        $this->actingAs($this->operador)->post(route('tickets.proyecto.store', $this->ticket), [
            'proyecto_id' => $this->proyecto->id, 'version' => 1, 'token_envio' => (string) Str::uuid(),
        ])->assertForbidden();
    }

    public function test_metricas_sin_entregables_no_inventan_porcentaje_ni_finanzas(): void
    {
        $indicadores = app(IndicadoresEntregablesProyecto::class)->paraProyectos(collect([$this->proyecto]));
        $this->assertNull($indicadores[$this->proyecto->id]['porcentaje']);
        $this->assertSame(0, $indicadores[$this->proyecto->id]['total']);
        $this->actingAs($this->supervisor)->get(route('proyectos.show', $this->proyecto))
            ->assertOk()->assertSee('Avance financiero no disponible')->assertSee('No disponible');
    }

    public function test_migracion_protegida_y_restriccion_unica(): void
    {
        $this->vincular()->assertSessionHasNoErrors();
        $this->expectException(QueryException::class);
        DB::table('vinculos_ticket_proyecto')->insert([
            'ticket_id' => $this->ticket->id, 'proyecto_id' => $this->proyecto->id,
            'ticket_activo_id' => $this->ticket->id, 'token_envio' => (string) Str::uuid(),
            'vinculado_por_id' => $this->supervisor->id, 'vinculado_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_indicador_cuenta_solo_conformidades_vigentes_y_excluye_retirados(): void
    {
        $hito = $this->proyecto->hitos()->forceCreate([
            'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H01',
            'nombre' => 'Hito de prueba', 'nombre_vigente' => 'Hito de prueba',
            'resultado_esperado' => 'Dos documentos verificados', 'fecha_inicio' => Operacion::hoy(),
            'fecha_fin' => now(Operacion::ZONA)->addDays(5)->toDateString(), 'orden' => 1,
            'estado' => 'planificado', 'creado_por_id' => $this->supervisor->id,
        ]);
        $crear = function (int $secuencia, string $estado = 'planificado') use ($hito) {
            return $hito->entregables()->forceCreate([
                'proyecto_id' => $this->proyecto->id, 'token_envio' => (string) Str::uuid(),
                'secuencia' => $secuencia, 'codigo' => 'H01-E0'.$secuencia,
                'nombre' => 'Documento '.$secuencia, 'nombre_vigente' => $estado === 'planificado' ? 'Documento '.$secuencia : null,
                'descripcion' => 'Documento verificable', 'criterio_aceptacion' => 'Criterio documentado',
                'fecha_comprometida' => Operacion::hoy(), 'tipo_ejecucion' => 'interna',
                'estado' => $estado, 'creado_por_id' => $this->supervisor->id,
            ]);
        };
        $conforme = $crear(1);
        $crear(2);
        $crear(3, 'retirado');
        $presentacion = $conforme->presentaciones()->forceCreate([
            'proyecto_id' => $this->proyecto->id, 'token_envio' => (string) Str::uuid(),
            'numero' => 1, 'entregable_version' => 1,
            'criterio_hash' => CondicionesEjecutorEntregable::huellaCriterio($conforme),
            'tipo_ejecucion' => 'interna', 'ejecutor_usuario_id' => $this->operador->id,
            'resultado' => 'Documento entregado', 'condiciones' => [],
            'registrada_por_id' => $this->operador->id, 'created_at' => now(),
        ]);
        $presentacion->decision()->forceCreate([
            'entregable_id' => $conforme->id, 'decision' => 'conforme', 'resultado' => 'Verificado',
            'entregable_version' => 1, 'criterio_hash' => CondicionesEjecutorEntregable::huellaCriterio($conforme),
            'condiciones' => [], 'verificada_por_id' => $this->supervisor->id, 'created_at' => now(),
        ]);
        $medida = app(IndicadoresEntregablesProyecto::class)->paraProyectos(collect([$this->proyecto]))[$this->proyecto->id];
        $this->assertSame(2, $medida['total']);
        $this->assertSame(1, $medida['conforme']);
        $this->assertSame(50.0, $medida['porcentaje']);
        $conforme->forceFill(['criterio_aceptacion' => 'Criterio nuevo', 'version' => 2])->save();
        $medida = app(IndicadoresEntregablesProyecto::class)->paraProyectos(collect([$this->proyecto]))[$this->proyecto->id];
        $this->assertSame(0, $medida['conforme']);
        $this->assertSame(0.0, $medida['porcentaje']);
    }

    public function test_rectificacion_y_desvinculacion_conservan_historia_y_exigen_motivo(): void
    {
        $this->vincular()->assertSessionHasNoErrors();
        $segundaOrden = Operacion::factory()->en($this->proyecto->operacion->area, $this->supervisor)
            ->create(['proceso_id' => $this->ticket->proceso_id]);
        $segundo = Proyecto::query()->forceCreate([
            'codigo' => 'PRY-T-002', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $segundaOrden->id,
            'alcance' => 'Otro alcance', 'modalidad' => 'interna', 'creado_por_id' => $this->supervisor->id,
        ]);
        $this->vincular(['proyecto_id' => $segundo->id])->assertSessionHasErrors('motivo');
        $this->vincular(['proyecto_id' => $segundo->id, 'motivo' => 'Proyecto correcto para esta incidencia.'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('vinculos_ticket_proyecto', 2);
        $this->assertSame($segundo->id, $this->ticket->fresh()->proyectoVigente->proyecto_id);
        $this->actingAs($this->supervisor)->delete(route('tickets.proyecto.destroy', $this->ticket), [
            'version' => $this->ticket->fresh()->version, 'motivo' => 'La incidencia se atiende sin proyecto.',
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('vinculos_ticket_proyecto', 2);
        $this->assertNull($this->ticket->fresh()->proyectoVigente);
        $this->assertSame(2, $this->ticket->vinculosProyecto()->whereNotNull('retirado_at')->count());
    }

    public function test_version_obsoleta_y_correctivo_incompatible_no_crean_relacion(): void
    {
        $this->vincular(['version' => 999])->assertSessionHasErrors('version');
        $this->assertDatabaseCount('vinculos_ticket_proyecto', 0);
        $otra = Operacion::factory()->en($this->proyecto->operacion->area, $this->supervisor)
            ->create(['proceso_id' => $this->ticket->proceso_id]);
        $otra->ordenCorrectiva()->forceCreate([
            'origen' => 'ticket', 'ticket_id' => $this->ticket->id,
            'falla_reportada' => 'Falla', 'fecha_reporte' => now(),
            'reportado_por_id' => $this->operador->id,
        ]);
        $this->vincular()->assertSessionHasErrors('ticket');
        $this->assertDatabaseCount('vinculos_ticket_proyecto', 0);
    }

    public function test_ticket_de_otro_proyecto_del_mismo_proceso_no_bloquea_la_orden(): void
    {
        $this->vincular()->assertSessionHasNoErrors();
        $otraOrden = Operacion::factory()->en($this->proyecto->operacion->area, $this->supervisor)
            ->create(['proceso_id' => $this->ticket->proceso_id]);
        $otroProyecto = Proyecto::query()->forceCreate([
            'codigo' => 'PRY-T-003', 'token_envio' => (string) Str::uuid(), 'operacion_id' => $otraOrden->id,
            'alcance' => 'Otro proyecto del proceso', 'modalidad' => 'interna',
            'creado_por_id' => $this->supervisor->id,
        ]);
        $control = app(IncidenciasDeOrden::class);
        $this->assertSame(EstadoRequisito::Pendiente, $control->requisito($this->proyecto->operacion)->estado);
        $this->assertSame(EstadoRequisito::Cumplido, $control->requisito($otroProyecto->operacion)->estado);
    }

    public function test_rollback_de_migracion_rechaza_historia(): void
    {
        $this->vincular()->assertSessionHasNoErrors();
        $migracion = require database_path('migrations/2027_06_01_000001_crear_vinculos_ticket_proyecto_m85.php');
        $this->expectException(\RuntimeException::class);
        $migracion->down();
    }

    public function test_ficha_del_ticket_ofrece_proyecto_autorizado_y_muestra_enlace_bidireccional(): void
    {
        $this->actingAs($this->supervisor)->get(route('tickets.show', $this->ticket))->assertOk()
            ->assertSee('Asociar al proyecto')->assertSee($this->proyecto->codigo);
        $this->vincular()->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('tickets.show', $this->ticket))->assertOk()
            ->assertSee(route('proyectos.show', $this->proyecto), false);
        $this->get(route('proyectos.show', $this->proyecto))->assertOk()
            ->assertSee(route('tickets.show', $this->ticket), false);
    }

    public function test_busqueda_de_proyecto_filtra_candidatos_sin_revelar_otros(): void
    {
        $this->actingAs($this->supervisor)->get(route('tickets.show', [$this->ticket, 'proyecto_q' => 'PRY-T-001']))
            ->assertOk()->assertSee('Asociar al proyecto')->assertSee($this->proyecto->codigo);
        $this->get(route('tickets.show', [$this->ticket, 'proyecto_q' => 'INEXISTENTE']))
            ->assertOk()->assertSee('No hay proyectos autorizados que coincidan');
    }

    public function test_base_rechaza_ticket_activo_de_otra_fila_y_referencia_inexistente(): void
    {
        $this->expectException(QueryException::class);
        DB::table('vinculos_ticket_proyecto')->insert([
            'ticket_id' => $this->ticket->id, 'proyecto_id' => $this->proyecto->id,
            'ticket_activo_id' => $this->ticket->id + 999, 'token_envio' => (string) Str::uuid(),
            'vinculado_por_id' => $this->supervisor->id, 'vinculado_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_migracion_reversible_sin_historia_en_sqlite_temporal(): void
    {
        $migracion = require database_path('migrations/2027_06_01_000001_crear_vinculos_ticket_proyecto_m85.php');
        $migracion->down();
        $this->assertFalse(Schema::hasTable('vinculos_ticket_proyecto'));
        $migracion->up();
        $this->assertTrue(Schema::hasTable('vinculos_ticket_proyecto'));
    }

    /**
     * Ticket vinculado al proyecto que un Operador asignado al mismo proyecto no puede consultar (no lo creó ni lo atiende):
     * el control M7 lo cuenta, pero la consulta del Operador no lo divulga ni le permite actuar sobre él.
     */
    public function test_ticket_ajeno_del_mismo_proyecto_bloquea_m7_sin_divulgarse_al_operador_asignado(): void
    {
        Storage::fake(Evidencia::DISCO);
        $this->vincular()->assertSessionHasNoErrors();
        $ejecutor = User::factory()->rol('operador')->create(['area_id' => $this->proyecto->operacion->area_id]);
        $this->proyecto->operacion->proceso->usuarios()->attach($ejecutor, ['activo' => true]);
        $hito = $this->proyecto->hitos()->forceCreate([
            'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H01', 'nombre' => 'Hito', 'nombre_vigente' => 'Hito',
            'resultado_esperado' => 'Documento verificado', 'fecha_inicio' => Operacion::hoy(),
            'fecha_fin' => now(Operacion::ZONA)->addDays(5)->toDateString(), 'orden' => 1, 'estado' => 'planificado',
            'creado_por_id' => $this->supervisor->id,
        ]);
        $entregable = $hito->entregables()->forceCreate([
            'proyecto_id' => $this->proyecto->id, 'token_envio' => (string) Str::uuid(), 'secuencia' => 1, 'codigo' => 'H01-E01',
            'nombre' => 'Documento', 'nombre_vigente' => 'Documento', 'descripcion' => 'Documento verificable',
            'criterio_aceptacion' => 'Criterio documentado', 'fecha_comprometida' => Operacion::hoy(), 'tipo_ejecucion' => 'interna',
            'estado' => 'planificado', 'creado_por_id' => $this->supervisor->id,
        ]);
        AsignacionEjecutor::query()->forceCreate([
            'proyecto_id' => $this->proyecto->id, 'entregable_id' => $entregable->id, 'token_envio' => (string) Str::uuid(),
            'tipo' => 'interna', 'usuario_id' => $ejecutor->id, 'responsabilidad' => 'Elaborar el documento.', 'activa' => true,
            'clave_activa' => AsignacionEjecutor::clave($entregable, TipoEjecucion::Interna, $ejecutor->id, null),
            'creado_por_id' => $this->supervisor->id,
        ]);
        $seguimiento = $this->ticket->seguimientos()->forceCreate(['user_id' => $this->operador->id, 'tipo' => 'actuacion',
            'nota' => 'Fotografía del tablero dañado', 'created_at' => now()]);
        $evidencia = EvidenciaTicket::query()->forceCreate(['ticket_id' => $this->ticket->id, 'seguimiento_ticket_id' => $seguimiento->id,
            'user_id' => $this->operador->id, 'nombre_original' => 'tablero.jpg', 'ruta' => 'tickets/'.$this->ticket->id.'/tablero.jpg',
            'mime' => 'image/jpeg', 'tamano' => 10, 'created_at' => now()]);
        Storage::disk(Evidencia::DISCO)->put($evidencia->ruta, 'contenido');
        $descarga = route('tickets.evidencias.show', [$this->ticket, $seguimiento->id, $evidencia->id]);
        $this->actingAs($this->operador)->get($descarga)->assertOk();

        // El control interno M5/M7 cuenta el ticket aunque el Operador asignado no pueda verlo.
        $this->assertTrue(app(ProyectoPolicy::class)->view($ejecutor, $this->proyecto->fresh()));
        $this->assertFalse($ejecutor->can('view', $this->ticket->fresh()));
        $this->assertSame(EstadoRequisito::Pendiente, app(IncidenciasDeOrden::class)->requisito($this->proyecto->operacion)->estado);

        $this->actingAs($ejecutor);
        $ficha = $this->get(route('proyectos.show', $this->proyecto))->assertOk()
            ->assertSee('No hay tickets vinculados que puedas consultar.')->assertSee('Incidencias pendientes visibles: 0');
        foreach ([$this->ticket->codigo, $this->ticket->titulo, route('tickets.show', $this->ticket), $this->operador->name] as $privado) {
            $ficha->assertDontSee($privado, false);
        }
        $bandeja = $this->get(route('proyectos.index'))->assertOk();
        $bandeja->assertDontSee($this->ticket->codigo, false);
        $this->assertStringContainsString('data-incidencias-pendientes="0"', $bandeja->getContent());
        $this->get(route('tickets.show', $this->ticket))->assertForbidden();
        $this->get($descarga)->assertForbidden();
        $this->get(route('tickets.index'))->assertOk()->assertDontSee($this->ticket->codigo, false);
        $version = $this->ticket->fresh()->version;
        $this->post(route('tickets.proyecto.store', $this->ticket), ['proyecto_id' => $this->proyecto->id, 'version' => $version,
            'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->delete(route('tickets.proyecto.destroy', $this->ticket), ['version' => $version, 'motivo' => 'Retiro no autorizado del vínculo.'])
            ->assertForbidden();
        // IDs manipulados: ticket inexistente y evidencia de otro seguimiento no revelan nada distinto de una denegación.
        $this->get(route('tickets.show', $this->ticket->id + 999))->assertNotFound();
        $this->get(route('tickets.evidencias.show', [$this->ticket, $seguimiento->id + 999, $evidencia->id]))->assertForbidden();
        $this->assertSame(1, VinculoTicketProyecto::query()->whereNotNull('ticket_activo_id')->count());
        $this->assertSame($version, $this->ticket->fresh()->version);
    }

    public function test_sin_esquema_de_vinculos_el_control_m7_no_acredita_ausencia(): void
    {
        $migracion = require database_path('migrations/2027_06_01_000001_crear_vinculos_ticket_proyecto_m85.php');
        $migracion->down();
        $resultado = app(IncidenciasDeOrden::class)->requisito($this->proyecto->operacion);
        $this->assertSame(EstadoRequisito::NoVerificable, $resultado->estado);
    }
}
