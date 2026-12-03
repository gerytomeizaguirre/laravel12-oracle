<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Operaciones\ActualizarOperacion;
use App\Actions\Proyectos\CrearProyecto;
use App\Actions\Proyectos\ValidarCoordinadorProyecto;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Enums\ModalidadProyecto;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\SolicitudAutorizacion;
use App\Models\Subarea;
use App\Models\User;
use App\Models\VersionProyecto;
use App\Queries\Despacho\ContextoDespacho;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * M8.1 (RF-062, RF-063, UX-36, UX-37): proyectos sobre una orden central de M5. SQLite :memory:, fechas fijadas.
 */
class ProyectosM81Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoCatalogo, RefreshDatabase;

    private User $administrador;

    private User $laura;

    private User $diego;

    private User $pedro;

    private User $marta;

    private User $ana;

    private User $ajeno;

    private Area $area;

    private Proceso $elec;

    private Proceso $hidro;

    private Subarea $sala;

    private Subarea $cuarto;

    private Activo $tablero;

    private Activo $bomba;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 4, 5, 9, 0, 0, Operacion::ZONA));

        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->sala = $this->subarea($this->elec, ['codigo' => 'SALA', 'nombre' => 'Sala eléctrica']);
        $this->cuarto = $this->subarea($this->hidro, ['codigo' => 'CUARTO', 'nombre' => 'Cuarto de bombas']);
        $tipo = $this->tipo([$this->elec, $this->hidro]);
        $this->tablero = $this->activo($this->elec, $tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal', 'subarea_id' => $this->sala->id]);
        $this->bomba = $this->activo($this->hidro, $tipo, ['codigo' => 'BOM-01', 'nombre' => 'Bomba de pozo']);

        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->diego->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->diego, $this->pedro, $this->marta, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        // Supervisor de otra área y proceso: nunca ve ni gestiona los proyectos de ELEC.
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $this->hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Modernización del tablero', 'objetivo' => 'Sustituir protecciones obsoletas del tablero principal.',
            'alcance' => 'Incluye ingeniería, sustitución de interruptores y pruebas. Excluye obra civil.', 'modalidad' => 'interna',
            'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30',
            'token_envio' => (string) Str::uuid(),
        ];
    }

    private function registrar(?User $actor = null, array $cambios = [])
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('proyectos.store'), $this->datos($cambios));
    }

    private function proyecto(array $cambios = [], ?User $actor = null): Proyecto
    {
        $this->registrar($actor, $cambios)->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function edicion(Proyecto $proyecto, array $cambios = []): array
    {
        $proyecto = $proyecto->fresh('operacion');

        return $cambios + [
            'nombre' => $proyecto->operacion->nombre, 'objetivo' => $proyecto->operacion->objetivo, 'alcance' => $proyecto->alcance,
            'modalidad' => $proyecto->modalidad->value, 'coordinador_id' => (string) $proyecto->coordinador_id,
            'fecha_inicio' => $proyecto->operacion->getRawOriginal('fecha_inicio'), 'fecha_limite' => $proyecto->operacion->getRawOriginal('fecha_limite'),
            'motivo' => '', 'version' => $proyecto->version,
        ];
    }

    // 1–5, 10–12: alta y orden central.

    public function test_supervisor_registra_proyecto_interno_con_orden_central_en_borrador(): void
    {
        $respuesta = $this->registrar();
        $proyecto = Proyecto::query()->sole();
        $respuesta->assertRedirect(route('proyectos.show', $proyecto))->assertSessionHas('status');

        $orden = $proyecto->operacion;
        $this->assertSame(ModalidadProyecto::Interna, $proyecto->modalidad);
        $this->assertSame(EstadoOperacion::Borrador, $orden->estado);
        $this->assertSame($this->elec->id, $orden->proceso_id);
        $this->assertSame($this->area->id, (int) $orden->area_id);
        $this->assertNull($orden->subarea_id);
        $this->assertNull($orden->activo_id);
        $this->assertSame('Modernización del tablero', $orden->nombre);
        $this->assertSame($this->laura->id, $proyecto->creado_por_id);
        $this->assertSame(1, $proyecto->version);
        $this->assertMatchesRegularExpression('/^PRY-2027-\d{5}$/', $proyecto->codigo);
        // Sin autorizaciones, sin ejecución, sin actividades ni registros de mantenimiento.
        $this->assertSame(0, SolicitudAutorizacion::query()->count());
        $this->assertSame(1, $orden->transiciones()->count());
        $this->assertSame(0, $orden->actividades()->count());
        $this->assertFalse($orden->ordenCorrectiva()->exists());
        $this->assertFalse($orden->ocurrenciaPreventiva()->exists());
        $this->assertSame(1, $proyecto->versiones()->count());
    }

    public function test_registra_proyectos_externo_y_mixto_en_borrador_sin_contratistas_ni_autorizacion(): void
    {
        foreach (['externa', 'mixta'] as $modalidad) {
            $proyecto = $this->proyecto(['modalidad' => $modalidad]);
            $this->assertSame($modalidad, $proyecto->modalidad->value);
            $this->assertSame(EstadoOperacion::Borrador, $proyecto->operacion->estado);
        }
        $this->assertSame(0, SolicitudAutorizacion::query()->count());
        $this->assertSame(2, Operacion::query()->count());
    }

    public function test_registra_con_subarea_y_activo_o_solo_con_subarea(): void
    {
        $conActivo = $this->proyecto(['subarea_id' => $this->sala->id, 'activo_id' => $this->tablero->id]);
        $this->assertSame($this->sala->id, $conActivo->operacion->subarea_id);
        $this->assertSame($this->tablero->id, $conActivo->operacion->activo_id);

        $soloSubarea = $this->proyecto(['subarea_id' => $this->sala->id]);
        $this->assertSame($this->sala->id, $soloSubarea->operacion->subarea_id);
        $this->assertNull($soloSubarea->operacion->activo_id);
    }

    public function test_rechaza_subarea_y_activo_de_otro_proceso_sin_crear_nada(): void
    {
        $this->registrar(null, ['subarea_id' => $this->cuarto->id])->assertSessionHasErrors('subarea_id');
        $this->registrar(null, ['activo_id' => $this->bomba->id])->assertSessionHasErrors('activo_id');
        $this->assertSame(0, Proyecto::query()->count());
        $this->assertSame(0, Operacion::query()->count());
    }

    public function test_rechaza_proceso_inactivo_y_proceso_sin_acceso(): void
    {
        $this->elec->forceFill(['activo' => false])->save();
        $this->registrar()->assertSessionHasErrors('proceso_id');
        $this->elec->forceFill(['activo' => true])->save();

        // HIDRO no está asignado a Laura (ni es de su área): manipular el ID no crea nada.
        $this->registrar(null, ['proceso_id' => $this->hidro->id])->assertSessionHasErrors('proceso_id');
        // Acceso revocado al proceso.
        $this->elec->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->registrar()->assertSessionHasErrors('proceso_id');
        $this->assertSame(0, Operacion::query()->count());
    }

    public function test_rechaza_campos_de_control_enviados_por_el_formulario(): void
    {
        $this->registrar(null, ['estado' => 'planificada', 'codigo' => 'PRY-FALSO', 'operacion_id' => 99, 'area_id' => $this->area->id, 'creado_por_id' => $this->diego->id])
            ->assertSessionHasErrors(['estado', 'codigo', 'operacion_id', 'area_id', 'creado_por_id']);
        $this->registrar(null, ['modalidad' => 'subcontratada'])->assertSessionHasErrors('modalidad');
        $this->registrar(null, ['fecha_limite' => '2027-04-01'])->assertSessionHasErrors('fecha_limite');
        $this->registrar(null, ['alcance' => 'corto', 'objetivo' => ''])->assertSessionHasErrors(['alcance', 'objetivo']);
        $this->assertSame(0, Proyecto::query()->count());
    }

    public function test_mensajes_de_validacion_en_espanol(): void
    {
        $this->registrar(null, ['nombre' => '', 'alcance' => '', 'modalidad' => ''])
            ->assertSessionHasErrors(['nombre' => 'Indica el nombre del proyecto.', 'alcance' => 'Describe el alcance del proyecto.',
                'modalidad' => 'Selecciona la modalidad de ejecución.']);
    }

    // 13–15: duplicados, huérfanas y rollback.

    public function test_doble_envio_del_mismo_formulario_no_duplica_proyecto_ni_orden(): void
    {
        $datos = $this->datos();
        $this->actingAs($this->laura)->post(route('proyectos.store'), $datos)->assertSessionHasNoErrors();
        $primero = Proyecto::query()->sole();
        $this->actingAs($this->laura)->post(route('proyectos.store'), $datos)
            ->assertRedirect(route('proyectos.show', $primero))->assertSessionHas('status', fn ($s) => str_contains($s, 'no se creó un duplicado'));

        $this->assertSame(1, Proyecto::query()->count());
        $this->assertSame(1, Operacion::query()->count());
        $this->assertSame(1, VersionProyecto::query()->count());
    }

    public function test_token_de_otra_cuenta_no_revela_ni_duplica(): void
    {
        $datos = $this->datos();
        $this->actingAs($this->laura)->post(route('proyectos.store'), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->diego)->post(route('proyectos.store'), $datos)->assertSessionHasErrors('acceso');
        $this->assertSame(1, Proyecto::query()->count());
    }

    public function test_error_despues_de_crear_la_orden_revierte_todo_sin_ordenes_huerfanas(): void
    {
        // Coordinador no apto: la orden ya se creó dentro de la transacción y debe revertirse.
        $this->registrar(null, ['coordinador_id' => $this->ajeno->id])->assertSessionHasErrors('coordinador_id');
        $this->assertSame(0, Operacion::query()->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'operacion.creada')->count());

        // Fallo inesperado al auditar la ficha: nada queda guardado.
        $this->mock(RegistrarAuditoria::class, function ($mock) {
            $mock->shouldReceive('registrarOperacion')->andReturnNull();
            $mock->shouldReceive('registrarProyecto')->andThrow(new RuntimeException('Fallo simulado'));
        });
        $this->withoutExceptionHandling();
        try {
            app(CrearProyecto::class)->ejecutar($this->laura, [
                'nombre' => 'Proyecto fallido', 'objetivo' => 'Objetivo suficientemente largo.', 'alcance' => 'Alcance suficientemente largo.',
                'modalidad' => 'interna', 'proceso_id' => $this->elec->id, 'subarea_id' => null, 'activo_id' => null,
                'supervisor_id' => $this->laura->id, 'coordinador_id' => null, 'prioridad' => 'media',
                'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-04-20'], (string) Str::uuid());
            $this->fail('Se esperaba el fallo simulado.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo simulado', $e->getMessage());
        }
        $this->assertSame(0, Operacion::query()->count());
        $this->assertSame(0, Proyecto::query()->count());
        $this->assertSame(0, VersionProyecto::query()->count());
    }

    public function test_la_base_impide_dos_proyectos_sobre_la_misma_orden_y_ordenes_inexistentes(): void
    {
        $proyecto = $this->proyecto();
        $fila = ['token_envio' => (string) Str::uuid(), 'alcance' => 'Copia', 'modalidad' => 'interna', 'creado_por_id' => $this->laura->id,
            'version' => 1, 'created_at' => now(), 'updated_at' => now()];

        try {
            DB::table('proyectos')->insert($fila + ['operacion_id' => $proyecto->operacion_id]);
            $this->fail('La orden central no puede compartirse.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, Proyecto::query()->count());
        }
        $this->expectException(QueryException::class);
        DB::table('proyectos')->insert($fila + ['operacion_id' => 999999]);
    }

    public function test_una_orden_correctiva_o_preventiva_no_puede_ser_orden_de_proyecto(): void
    {
        // Las órdenes de mantenimiento se crean con su propio registro; vincular una a un proyecto se rechaza
        // también si se intenta fuera de CrearProyecto (la base exige orden única y la acción verifica su origen).
        $this->actingAs($this->laura)->post(route('correctivos.store'), [
            'titulo' => 'UPS sin respaldo', 'falla_reportada' => 'La UPS no conmuta a baterías durante los cortes.',
            'fecha_reporte' => '2027-04-05T08:30', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '',
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2027-04-05', 'fecha_limite' => '2027-04-06', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $correctiva = Operacion::query()->sole();
        $this->assertTrue($correctiva->ordenCorrectiva()->exists());
        $this->assertFalse($correctiva->proyecto()->exists());

        // El formulario de proyecto no acepta una orden existente.
        $this->registrar(null, ['operacion_id' => $correctiva->id])->assertSessionHasErrors('operacion_id');
        $this->assertSame(0, Proyecto::query()->count());
    }

    // 16: código.

    public function test_codigo_unico_e_inmutable(): void
    {
        $a = $this->proyecto();
        $b = $this->proyecto();
        $this->assertNotSame($a->codigo, $b->codigo);

        $this->expectException(LogicException::class);
        $a->forceFill(['codigo' => 'PRY-2027-99999'])->save();
    }

    public function test_orden_central_y_autor_permanentes_y_sin_borrado(): void
    {
        $proyecto = $this->proyecto();
        try {
            $proyecto->forceFill(['operacion_id' => $this->proyecto()->operacion_id])->save();
            $this->fail('La orden central es permanente.');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        $proyecto->fresh()->delete();
    }

    // 17, 22, 23: consultas, filtros, paginación y manipulación de IDs.

    public function test_alcance_de_consulta_por_rol(): void
    {
        $sinCoordinador = $this->proyecto(['nombre' => 'Proyecto sin coordinador']);
        $coordinado = $this->proyecto(['nombre' => 'Proyecto coordinado por Pedro', 'coordinador_id' => $this->pedro->id]);

        foreach ([$this->administrador, $this->ana, $this->laura, $this->diego] as $lector) {
            $this->actingAs($lector)->get(route('proyectos.index'))->assertOk()
                ->assertSee($sinCoordinador->codigo)->assertSee($coordinado->codigo);
            $this->actingAs($lector)->get(route('proyectos.show', $sinCoordinador))->assertOk();
        }
        // Operador: solo el que coordina.
        $this->actingAs($this->pedro)->get(route('proyectos.index'))->assertOk()->assertSee($coordinado->codigo)->assertDontSee($sinCoordinador->codigo);
        $this->actingAs($this->pedro)->get(route('proyectos.show', $coordinado))->assertOk();
        $this->actingAs($this->pedro)->get(route('proyectos.show', $sinCoordinador))->assertForbidden();
        $this->actingAs($this->marta)->get(route('proyectos.show', $coordinado))->assertForbidden();
        // Supervisor de otra área: ni listado ni ficha por URL.
        $this->actingAs($this->ajeno)->get(route('proyectos.index'))->assertOk()->assertDontSee($sinCoordinador->codigo);
        $this->actingAs($this->ajeno)->get(route('proyectos.show', $sinCoordinador))->assertForbidden();

        // Sin asignación vigente al proceso se pierde el acceso, aunque coordine.
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->actingAs($this->pedro)->get(route('proyectos.show', $coordinado))->assertForbidden();
        // Cuenta desactivada.
        $this->ana->forceFill(['activo' => false])->save();
        $this->actingAs($this->ana)->get(route('proyectos.index'))->assertRedirect();
    }

    public function test_ver_la_orden_no_da_acceso_al_proyecto_ni_a_la_inversa(): void
    {
        $proyecto = $this->proyecto(['coordinador_id' => $this->pedro->id]);
        // Marta es responsable de una actividad de la orden: ve la orden, pero no el proyecto.
        Actividad::factory()->create(['operacion_id' => $proyecto->operacion_id, 'responsable_id' => $this->marta->id,
            'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-04-12']);
        $this->actingAs($this->marta)->get(route('operaciones.show', $proyecto->operacion))->assertOk()
            ->assertSee($proyecto->codigo)->assertDontSee(route('proyectos.show', $proyecto));
        $this->actingAs($this->marta)->get(route('proyectos.show', $proyecto))->assertForbidden();
        // Pedro coordina el proyecto pero no tiene actividades: ve el proyecto, no la orden.
        $this->actingAs($this->pedro)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee('Tu acceso al proyecto no incluye la ficha de la orden central.')->assertDontSee(route('operaciones.show', $proyecto->operacion));
        $this->actingAs($this->pedro)->get(route('operaciones.show', $proyecto->operacion))->assertForbidden();
    }

    public function test_operador_y_auditor_no_registran_ni_editan(): void
    {
        $proyecto = $this->proyecto(['coordinador_id' => $this->pedro->id]);
        foreach ([$this->pedro, $this->ana] as $lector) {
            $this->actingAs($lector)->get(route('proyectos.create'))->assertForbidden();
            $this->registrar($lector)->assertForbidden();
            $this->actingAs($lector)->get(route('proyectos.edit', $proyecto))->assertForbidden();
            $this->actingAs($lector)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Intento']))->assertForbidden();
            $this->actingAs($lector)->get(route('proyectos.index'))->assertDontSee('Registrar proyecto');
        }
        $this->assertSame(1, Proyecto::query()->count());
    }

    public function test_coordinador_debe_ser_personal_apto_del_area_y_proceso(): void
    {
        $this->registrar(null, ['coordinador_id' => $this->ana->id])->assertSessionHasErrors('coordinador_id');
        $this->registrar(null, ['coordinador_id' => $this->administrador->id])->assertSessionHasErrors('coordinador_id');
        $inactivo = User::factory()->rol('operador')->create(['area_id' => $this->area->id, 'activo' => false]);
        $this->elec->usuarios()->attach($inactivo, ['activo' => true]);
        $this->registrar(null, ['coordinador_id' => $inactivo->id])->assertSessionHasErrors('coordinador_id');
        $this->registrar(null, ['coordinador_id' => 999999])->assertSessionHasErrors('coordinador_id');

        $this->assertSame($this->marta->id, $this->proyecto(['coordinador_id' => $this->marta->id])->coordinador_id);
        $this->assertSame($this->diego->id, $this->proyecto(['coordinador_id' => $this->diego->id])->coordinador_id);
    }

    public function test_filtros_busqueda_y_paginacion(): void
    {
        $externo = $this->proyecto(['nombre' => 'Ampliación de subestación', 'modalidad' => 'externa']);
        $interno = $this->proyecto(['nombre' => 'Rediseño de iluminación']);
        $interno->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();

        $this->actingAs($this->laura);
        $this->get(route('proyectos.index'));  // consume el aviso de alta, que nombra el último código
        $this->get(route('proyectos.index', ['modalidad' => 'externa']))->assertSee($externo->codigo)->assertDontSee($interno->codigo);
        $this->get(route('proyectos.index', ['estado' => 'planificada']))->assertSee($interno->codigo)->assertDontSee($externo->codigo);
        $this->get(route('proyectos.index', ['q' => 'subestación']))->assertSee($externo->codigo)->assertDontSee($interno->codigo);
        $this->get(route('proyectos.index', ['q' => $interno->codigo]))->assertSee($interno->codigo)->assertDontSee($externo->codigo);
        $this->get(route('proyectos.index', ['q' => '%']))->assertDontSee($interno->codigo);
        $this->get(route('proyectos.index', ['proceso_id' => $this->hidro->id]))->assertSee('No hay proyectos');
        $this->get(route('proyectos.index', ['modalidad' => 'otra', 'estado' => 'inventado']))->assertSessionHasErrors(['modalidad', 'estado']);

        for ($i = 0; $i < 15; $i++) {
            $this->proyecto(['nombre' => "Proyecto en serie {$i}"]);
        }
        $this->get(route('proyectos.index'))->assertOk()->assertViewHas('proyectos', fn ($p) => $p->count() === 15 && $p->total() === 17);
        $this->get(route('proyectos.index', ['page' => 2]))->assertViewHas('proyectos', fn ($p) => $p->count() === 2);
    }

    public function test_listado_muestra_avance_de_entregables_no_disponible_sin_cifras_financieras(): void
    {
        $this->proyecto();
        $this->actingAs($this->laura)->get(route('proyectos.index'))->assertOk()
            ->assertDontSee('L.')->assertSee('No disponible')->assertSee('Avance financiero no disponible');
    }

    // 18–21, 24: edición, auditoría y concurrencia.

    public function test_edicion_en_borrador_publica_version_nueva_y_actualiza_la_orden(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->diego)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, [
            'nombre' => 'Modernización integral del tablero', 'alcance' => 'Incluye ingeniería, sustitución completa y pruebas de aceptación.',
            'modalidad' => 'mixta', 'coordinador_id' => $this->marta->id, 'fecha_limite' => '2027-06-15', 'motivo' => 'Se suma un contratista para las pruebas.',
        ]))->assertRedirect(route('proyectos.show', $proyecto))->assertSessionHasNoErrors();

        $proyecto->refresh();
        $this->assertSame(2, $proyecto->version);
        $this->assertSame(ModalidadProyecto::Mixta, $proyecto->modalidad);
        $this->assertSame($this->marta->id, $proyecto->coordinador_id);
        $this->assertSame('Modernización integral del tablero', $proyecto->operacion->nombre);
        $this->assertSame('2027-06-15', $proyecto->operacion->getRawOriginal('fecha_limite'));
        $this->assertSame(EstadoOperacion::Borrador, $proyecto->operacion->estado);

        $versiones = $proyecto->versiones()->orderBy('version')->get();
        $this->assertSame([1, 2], $versiones->pluck('version')->all());
        $this->assertSame('Incluye ingeniería, sustitución de interruptores y pruebas. Excluye obra civil.', $versiones[0]->alcance);
        $this->assertSame('Se suma un contratista para las pruebas.', $versiones[1]->motivo);
        $this->assertSame($this->diego->id, $versiones[1]->registrada_por_id);

        $this->actingAs($this->ana)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee('Versión 2 · Modificación')->assertSee('Campos modificados: nombre, alcance, modalidad, coordinador, finalización prevista.')
            ->assertSee('Se suma un contratista para las pruebas.');
    }

    public function test_cambiar_alcance_o_modalidad_exige_motivo_y_sin_cambios_no_crea_version(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['modalidad' => 'externa']))
            ->assertSessionHasErrors('motivo');
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto))
            ->assertSessionHas('status', 'No había cambios que guardar; la versión vigente se conserva.');
        // Cambiar solo el nombre no exige motivo.
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Nombre corregido']))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $proyecto->fresh()->version);
        $this->assertSame(ModalidadProyecto::Interna, $proyecto->fresh()->modalidad);
    }

    public function test_edicion_rechazada_sin_permiso_o_fuera_de_borrador(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->ajeno)->get(route('proyectos.edit', $proyecto))->assertForbidden();
        $this->actingAs($this->ajeno)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Ajeno']))->assertForbidden();

        // Planificada: el alcance queda protegido hasta que exista reautorización (incluido el Administrador).
        $proyecto->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        foreach ([$this->laura, $this->administrador] as $gestor) {
            $this->actingAs($gestor)->get(route('proyectos.edit', $proyecto))->assertForbidden();
            $this->actingAs($gestor)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['alcance' => 'Alcance cambiado en silencio.', 'motivo' => 'Sin reautorizar']))
                ->assertForbidden();
        }
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertDontSee('Editar proyecto')->assertSee('el alcance queda protegido');
        $this->assertSame(1, $proyecto->fresh()->version);
    }

    public function test_edicion_no_cambia_contexto_estado_ni_supervisor_de_la_orden(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, [
            'proceso_id' => $this->hidro->id, 'subarea_id' => $this->cuarto->id, 'activo_id' => $this->bomba->id,
            'supervisor_id' => $this->diego->id, 'estado' => 'planificada', 'codigo' => 'PRY-X', 'prioridad' => 'alta',
        ]))->assertSessionHasErrors(['proceso_id', 'subarea_id', 'activo_id', 'supervisor_id', 'estado', 'codigo', 'prioridad']);
        $orden = $proyecto->operacion->fresh();
        $this->assertSame($this->elec->id, $orden->proceso_id);
        $this->assertSame(EstadoOperacion::Borrador, $orden->estado);
        $this->assertSame(1, $proyecto->fresh()->version);
    }

    public function test_formulario_obsoleto_se_rechaza_sin_sobrescribir(): void
    {
        $proyecto = $this->proyecto();
        $obsoleto = $this->edicion($proyecto, ['nombre' => 'Cambio de Laura']);
        $this->actingAs($this->diego)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Cambio de Diego']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $obsoleto)
            ->assertSessionHasErrors(['version' => 'El proyecto cambió desde que abriste el formulario. Vuelve a cargarlo y revisa la versión vigente antes de guardar.']);
        $this->assertSame('Cambio de Diego', $proyecto->fresh()->operacion->nombre);
        $this->assertSame(2, $proyecto->fresh()->version);
    }

    public function test_auditoria_de_creacion_y_modificacion_sin_textos_libres(): void
    {
        $proyecto = $this->proyecto(['modalidad' => 'externa']);
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, [
            'modalidad' => 'mixta', 'alcance' => 'Alcance secreto modificado para la prueba.', 'motivo' => 'Motivo confidencial', 'coordinador_id' => $this->pedro->id,
        ]))->assertSessionHasNoErrors();

        $eventos = DB::table('eventos_auditoria')->where('entidad_tipo', 'proyecto')->where('entidad_id', $proyecto->id)->orderBy('id')->get();
        $this->assertSame(['proyecto.creado', 'proyecto.actualizado'], $eventos->pluck('accion')->all());
        $this->assertSame($this->laura->id, (int) $eventos[0]->actor_id);
        $creado = json_decode($eventos[0]->valores, true);
        $this->assertSame($proyecto->codigo, $creado['codigo']['despues']);
        $this->assertSame($proyecto->operacion_id, $creado['operacion_id']['despues']);
        $actualizado = json_decode($eventos[1]->valores, true);
        $this->assertSame(['antes' => 'externa', 'despues' => 'mixta'], $actualizado['modalidad']);
        $this->assertSame(['antes' => 1, 'despues' => 2], $actualizado['version']);
        $this->assertSame(['antes' => null, 'despues' => $this->pedro->id], $actualizado['coordinador_id']);
        $this->assertEqualsCanonicalizing(['alcance', 'modalidad', 'coordinador_id', 'version', 'motivo'], json_decode($eventos[1]->campos, true));
        foreach ($eventos as $evento) {
            $this->assertStringNotContainsString('secreto', (string) $evento->valores.$evento->campos);
            $this->assertStringNotContainsString('confidencial', (string) $evento->valores.$evento->campos);
        }
        // La orden central se audita como operación.
        $this->assertTrue(DB::table('eventos_auditoria')->where('entidad_tipo', 'operacion')->where('entidad_id', $proyecto->operacion_id)
            ->where('accion', 'operacion.creada')->exists());
        // Historial: Operador coordinador no ve versiones; Auditor sí.
        $this->actingAs($this->pedro)->get(route('proyectos.show', $proyecto))->assertOk()->assertDontSee('Historial de creación y modificaciones');
        $this->actingAs($this->ana)->get(route('proyectos.show', $proyecto))->assertSee('Historial de creación y modificaciones');
    }

    // Modalidades: preparación para ejecución (punto de integración M8.2/M8.3) y controles M7/M10.

    public function test_externa_y_mixta_no_inician_ejecucion_sin_contratos_ni_ejecutores(): void
    {
        foreach (['externa', 'mixta'] as $modalidad) {
            $proyecto = $this->proyecto(['modalidad' => $modalidad]);
            $orden = $this->ordenPlanificadaAutorizada($proyecto);
            $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasErrors('estado');
            $mensaje = session('errors')->first('estado');
            $this->assertStringContainsString("No puedes iniciar el proyecto {$proyecto->codigo}", $mensaje);
            $this->assertStringContainsString('Contratistas y contratos vigentes (M8.2)', $mensaje);
            $this->assertSame(EstadoOperacion::Planificada, $orden->fresh()->estado);

            $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()
                ->assertSee('data-preparacion="no-lista"', false)->assertSee('Contratistas y contratos vigentes (M8.2)')
                ->assertSee('Ejecutores externos asignados (M8.3)');
        }
    }

    public function test_interna_con_personal_asignado_inicia_por_el_flujo_de_m5(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertSee('data-preparacion="no-lista"', false);
        // M8.3: la modalidad interna se acredita con trabajo identificable (hito y entregable) y su ejecutor institucional.
        $this->post(route('proyectos.hitos.store', $proyecto), ['nombre' => 'Sustitución', 'resultado_esperado' => 'Interruptores sustituidos y probados.',
            'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-05-30', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $hito = $proyecto->hitos()->sole();
        $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), ['nombre' => 'Protocolo de pruebas', 'descripcion' => 'Protocolo firmado de pruebas eléctricas.',
            'criterio_aceptacion' => 'Mediciones dentro de tolerancia documentada.', 'fecha_comprometida' => '2027-05-20', 'tipo_ejecucion' => 'interna',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->post(route('proyectos.asignaciones.store', [$proyecto, $proyecto->entregables()->sole()]), ['tipo' => 'interna', 'usuario_id' => $this->pedro->id,
            'responsabilidad' => 'Ejecutar las pruebas', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $orden = $this->ordenPlanificadaAutorizada($proyecto);
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertSee('data-preparacion="lista"', false);
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);
    }

    public function test_seleccionar_mixta_no_acredita_ejecutores_internos_ni_externos(): void
    {
        $proyecto = $this->proyecto(['modalidad' => 'mixta']);
        $requisitos = collect(app(ControlPreparacionProyecto::class)->requisitos($proyecto))->keyBy('clave');
        // M8.3: sin hitos ni entregables, ninguna participación es verificable.
        $this->assertSame(EstadoRequisito::NoVerificable, $requisitos['cronograma']->estado);
        $this->assertSame(EstadoRequisito::NoVerificable, $requisitos['personal_interno']->estado);
        $this->assertSame(EstadoRequisito::Pendiente, $requisitos['contratos']->estado);
        $this->assertSame(EstadoRequisito::NoVerificable, $requisitos['ejecutores_externos']->estado);
    }

    public function test_orden_de_proyecto_comprueba_ausencia_de_incidencias_y_m10_impide_cierre(): void
    {
        $proyecto = $this->proyecto();
        $orden = $proyecto->operacion;
        $requisitos = collect(app(RequisitosOrden::class)->cierreTecnico($orden, false))->keyBy('clave');
        $this->assertSame(EstadoRequisito::Cumplido, $requisitos['incidencias']->estado);
        // B-08: sin cierre financiero confirmado, M10 queda pendiente (ya no «no verificable»).$orden)->estado);

        // Aunque el trabajo se complete, la orden central no puede finalizarse mientras M10 no acredite el cierre.
        $orden->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
    }

    // Despacho (F1.4) y ficha de la orden.

    public function test_despacho_ofrece_crear_proyecto_con_contexto_revalidado(): void
    {
        $this->actingAs($this->laura)->withSession([ContextoDespacho::SESION => ['proceso_id' => $this->elec->id,
            'subarea_id' => $this->sala->id, 'activo_id' => ContextoDespacho::SIN, 'descripcion' => 'Mejorar el tablero']]);
        $this->get(route('despacho'))->assertOk()->assertSee('Crear proyecto')->assertSee(route('proyectos.create', ['desde' => 'despacho']), false);
        $this->get(route('proyectos.create', ['desde' => 'despacho']))->assertOk()
            ->assertSee('Contexto precargado desde')->assertViewHas('valores', fn ($v) => $v['proceso_id'] === $this->elec->id && $v['subarea_id'] === $this->sala->id && ! isset($v['activo_id']));

        // Una selección no autorizada en la sesión no precarga nada.
        $this->actingAs($this->laura)->withSession([ContextoDespacho::SESION => ['proceso_id' => $this->hidro->id]])
            ->get(route('proyectos.create', ['desde' => 'despacho']))->assertOk()
            ->assertSee('no está disponible para registrar proyectos')->assertViewHas('valores', fn ($v) => ! isset($v['proceso_id']));

        // Operador y Auditor no ven la acción.
        $this->actingAs($this->pedro)->withSession([ContextoDespacho::SESION => ['proceso_id' => $this->elec->id, 'subarea_id' => 0, 'activo_id' => 0, 'descripcion' => 'x']])
            ->get(route('despacho'))->assertOk()->assertDontSee(route('proyectos.create', ['desde' => 'despacho']), false);
    }

    public function test_formulario_de_alta_muestra_solo_opciones_autorizadas(): void
    {
        $this->actingAs($this->laura)->get(route('proyectos.create'))->assertOk()
            ->assertSee('ELEC · Servicios eléctricos')->assertDontSee('HIDRO · Hidráulica')->assertDontSee('BOM-01')
            ->assertSee('Pedro Ruiz · Operador')->assertDontSee('Ana Auditora')->assertDontSee('Supervisor ajeno');
    }

    public function test_menu_y_rutas_aplican_los_mismos_permisos(): void
    {
        foreach ([$this->administrador, $this->laura, $this->pedro, $this->ana] as $usuario) {
            $this->actingAs($usuario)->get(route('despacho'))->assertSee(route('proyectos.index'), false);
            $this->actingAs($usuario)->get(route('proyectos.index'))->assertOk();
        }
        // Solo quien puede registrar ve el acceso al alta.
        $this->actingAs($this->laura)->get(route('proyectos.index'))->assertSee(route('proyectos.create'), false);
        $this->actingAs($this->ana)->get(route('proyectos.index'))->assertDontSee(route('proyectos.create'), false);
    }

    // Integridad: los datos versionados del proyecto solo cambian por ActualizarProyecto (servidor, sin interfaz).

    /** Envío del formulario genérico de órdenes con los valores vigentes de la orden más los cambios indicados. */
    private function edicionOrden(Operacion $orden, array $cambios = []): array
    {
        $orden = $orden->fresh();

        return $cambios + [
            'nombre' => $orden->nombre, 'objetivo' => $orden->objetivo, 'descripcion' => (string) $orden->descripcion,
            'supervisor_id' => $orden->supervisor_id, 'prioridad' => $orden->prioridad->value,
            'fecha_inicio' => $orden->getRawOriginal('fecha_inicio'), 'fecha_limite' => $orden->getRawOriginal('fecha_limite'),
        ];
    }

    private function eventos(string $accion): int
    {
        return DB::table('eventos_auditoria')->where('accion', $accion)->count();
    }

    /**
     * B-30 en M8 (Ronda 1, decisión 5): el Administrador no registra proyectos, no edita la orden central ni los datos
     * propios de la ficha (alcance, modalidad, coordinador) y no planifica. Conserva la consulta y el historial.
     */
    public function test_b30_el_administrador_no_registra_edita_ni_planifica_proyectos_y_conserva_la_consulta(): void
    {
        // Registrar: rechazado por ruta y por acción, sin orden ni proyecto huérfanos.
        $this->actingAs($this->administrador)->get(route('proyectos.create'))->assertForbidden();
        $this->registrar($this->administrador)->assertForbidden();
        try {
            app(CrearProyecto::class)->ejecutar($this->administrador, array_diff_key($this->datos(), ['token_envio' => 1]), (string) Str::uuid());
            $this->fail('El Administrador no debía registrar el proyecto.');
        } catch (AuthorizationException) {
        }
        $this->assertSame([0, 0], [Proyecto::query()->count(), Operacion::query()->count()]);

        // La supervisora registra; el Administrador consulta y ve el historial.
        $proyecto = $this->proyecto();
        $this->actingAs($this->administrador)->get(route('proyectos.show', $proyecto))->assertOk();
        $this->assertTrue($this->administrador->can('verHistorial', $proyecto));

        // Datos de la orden central: rechazados (la acción reautoriza update de la orden), sin cambios ni versión nueva.
        $version = $proyecto->fresh()->version;
        $this->actingAs($this->administrador)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Cambio del administrador']))
            ->assertForbidden();
        $this->assertSame(['Modernización del tablero', $version], [$proyecto->operacion->fresh()->nombre, $proyecto->fresh()->version]);

        // Datos propios de la ficha: también rechazados (B-30, decisión 5), sin versión nueva; tampoco planifica.
        $alcance = $proyecto->fresh()->alcance;
        $this->actingAs($this->administrador)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['alcance' => 'Incluye ingeniería y pruebas; excluye obra civil y mobiliario.',
            'motivo' => 'Se excluye el mobiliario del alcance.']))
            ->assertForbidden();
        $this->assertSame([$alcance, $version], [$proyecto->fresh()->alcance, $proyecto->fresh()->version]);
        $this->assertFalse($this->administrador->can('update', $proyecto->fresh()));
        $this->assertFalse($this->administrador->can('planificar', $proyecto->fresh()));
        $this->actingAs($this->administrador)->get(route('proyectos.show', $proyecto))->assertOk()->assertDontSee(route('proyectos.edit', $proyecto), false);
        // La supervisora del área conserva la edición y la planificación.
        $this->assertTrue($this->laura->can('update', $proyecto->fresh()));
        $this->assertTrue($this->laura->can('planificar', $proyecto->fresh()));
    }

    /**
     * B-30 (interfaz, Ronda 1): el Administrador ya no abre el formulario de edición del proyecto (decisión 5). La
     * supervisora edita todos los campos.
     */
    public function test_b30_el_formulario_de_edicion_no_esta_disponible_para_el_administrador(): void
    {
        $proyecto = $this->proyecto();

        $this->actingAs($this->administrador)->get(route('proyectos.edit', $proyecto))->assertForbidden();

        $supervisora = $this->actingAs($this->laura)->get(route('proyectos.edit', $proyecto))->assertOk()
            ->assertDontSee('datos-orden-ayuda', false)->getContent();
        $this->assertStringNotContainsString('readonly', $supervisora);

        // La interfaz no sustituye al servidor: un envío manipulado sigue rechazado y sin versión nueva.
        $version = $proyecto->fresh()->version;
        $this->actingAs($this->administrador)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['objetivo' => 'Objetivo cambiado por el administrador.']))
            ->assertForbidden();
        $this->assertSame($version, $proyecto->fresh()->version);
    }

    public function test_m5_no_cambia_proceso_ni_contexto_de_una_orden_de_proyecto_en_borrador(): void
    {
        $orden = $this->proyecto()->operacion;
        foreach ([['proceso_id' => $this->hidro->id], ['proceso_id' => $this->elec->id, 'subarea_id' => $this->sala->id],
            ['proceso_id' => $this->elec->id, 'subarea_id' => $this->sala->id, 'activo_id' => $this->tablero->id], ['area_id' => Area::factory()->create()->id]] as $cambio) {
            $this->actingAs($this->laura)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, $cambio))->assertSessionHasErrors();
        }
        $fresca = $orden->fresh();
        $this->assertSame([$this->elec->id, null, null, $this->area->id], [$fresca->proceso_id, $fresca->subarea_id, $fresca->activo_id, (int) $fresca->area_id]);
        $this->assertSame(0, $this->eventos('operacion.actualizada'));
    }

    public function test_m5_no_cambia_nombre_objetivo_ni_fechas_sin_el_flujo_de_versiones(): void
    {
        $proyecto = $this->proyecto();
        $orden = $proyecto->operacion;
        foreach (['nombre' => 'Renombrada desde M5', 'objetivo' => 'Objetivo cambiado desde el formulario de órdenes.',
            'fecha_inicio' => '2027-04-12', 'fecha_limite' => '2027-06-30'] as $campo => $valor) {
            $this->actingAs($this->laura)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, [$campo => $valor]))
                ->assertSessionHasErrors([$campo => "Esta orden es la orden central del proyecto {$proyecto->codigo}: nombre, objetivo, área, proceso, subárea, activo y fechas solo se modifican desde la edición del proyecto, que registra una nueva versión."]);
        }
        $this->assertSame('Modernización del tablero', $orden->fresh()->nombre);
        $this->assertSame('2027-05-30', $orden->fresh()->getRawOriginal('fecha_limite'));
        $this->assertSame(1, $proyecto->fresh()->version);
        $this->assertSame(1, VersionProyecto::query()->count());
    }

    public function test_m5_admite_cambios_no_protegidos_y_reenvio_de_valores_sin_modificar(): void
    {
        $orden = $this->proyecto()->operacion;
        // Mismo nombre, objetivo y fechas (sin cambios) junto con supervisor, prioridad y descripción: se acepta.
        $this->actingAs($this->laura)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, [
            'supervisor_id' => $this->diego->id, 'prioridad' => 'alta', 'descripcion' => 'Notas operativas de la orden.',
        ]))->assertSessionHasNoErrors()->assertRedirect(route('operaciones.show', $orden));
        $fresca = $orden->fresh();
        $this->assertSame([$this->diego->id, 'alta', 'Notas operativas de la orden.'], [$fresca->supervisor_id, $fresca->prioridad->value, $fresca->descripcion]);
    }

    public function test_cambio_mixto_desde_m5_se_rechaza_entero_sin_cambios_parciales(): void
    {
        $orden = $this->proyecto()->operacion;
        $this->actingAs($this->laura)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, ['prioridad' => 'critica', 'nombre' => 'Otro nombre']))
            ->assertSessionHasErrors('nombre');
        $this->assertSame('media', $orden->fresh()->prioridad->value);
        $this->assertSame(0, $this->eventos('operacion.actualizada'));
    }

    public function test_orden_planificada_bloquea_identidad_y_alcance_tambien_al_administrador(): void
    {
        $proyecto = $this->proyecto();
        $orden = $proyecto->operacion;
        $orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        // B-30: el Administrador ya no edita la orden central (M5) por su rol; ni la orden ni la ficha cambian.
        $this->actingAs($this->administrador)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, ['nombre' => 'Cambio tras planificar']))
            ->assertForbidden();
        $this->actingAs($this->administrador)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Cambio tras planificar']))->assertForbidden();
        foreach ([$this->laura] as $gestor) {
            foreach (['nombre' => 'Cambio tras planificar', 'fecha_limite' => '2027-07-01'] as $campo => $valor) {
                $this->actingAs($gestor)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, [$campo => $valor, 'motivo_reprogramacion' => 'Ajuste de calendario']))
                    ->assertSessionHasErrors($campo);
            }
            $this->assertStringContainsString('quedan protegidos desde la planificación', session('errors')->first('fecha_limite'));
            // La ficha del proyecto tampoco admite la edición.
            $this->actingAs($gestor)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['nombre' => 'Cambio tras planificar']))->assertForbidden();
        }
        // Un cambio no protegido sigue las reglas de M5.
        $this->actingAs($this->laura)->put(route('operaciones.update', $orden), $this->edicionOrden($orden, ['prioridad' => 'alta']))->assertSessionHasNoErrors();
        $this->assertSame('Modernización del tablero', $orden->fresh()->nombre);
        $this->assertSame(1, $proyecto->fresh()->version);
    }

    public function test_cambio_autorizado_desde_m8_actualiza_la_orden_con_historial_y_auditoria_de_ambos(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, [
            'objetivo' => 'Objetivo ampliado mediante la edición del proyecto.', 'fecha_inicio' => '2027-04-15',
        ]))->assertSessionHasNoErrors();
        $orden = $proyecto->operacion->fresh();
        $this->assertSame('Objetivo ampliado mediante la edición del proyecto.', $orden->objetivo);
        $this->assertSame('2027-04-15', $orden->getRawOriginal('fecha_inicio'));
        $versiones = $proyecto->versiones()->orderBy('version')->get();
        $this->assertSame(['2027-04-10', '2027-04-15'], $versiones->map(fn ($v) => $v->getRawOriginal('fecha_inicio'))->all());
        $this->assertSame('Sustituir protecciones obsoletas del tablero principal.', $versiones[0]->objetivo);
        $evento = DB::table('eventos_auditoria')->where('accion', 'proyecto.actualizado')->sole();
        $this->assertSame(['antes' => '2027-04-10', 'despues' => '2027-04-15'], json_decode($evento->valores, true)['fecha_inicio']);
        $this->assertSame(1, $this->eventos('operacion.actualizada'));
    }

    public function test_entrada_reservada_al_proyecto_no_sirve_para_otra_orden_ni_fuera_de_borrador(): void
    {
        $proyecto = $this->proyecto();
        $general = Operacion::factory()->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id]);
        $datos = ['nombre' => 'X', 'objetivo' => 'Objetivo', 'descripcion' => null, 'area_id' => $this->area->id, 'supervisor_id' => $this->laura->id,
            'prioridad' => 'media', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-04-20'];
        try {
            app(ActualizarOperacion::class)->ejecutarDesdeProyecto($this->laura, $general, $datos, $proyecto);
            $this->fail('No debía actualizar una orden ajena al proyecto.');
        } catch (LogicException) {
        }
        $proyecto->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->expectException(LogicException::class);
        app(ActualizarOperacion::class)->ejecutarDesdeProyecto($this->laura, $proyecto->operacion, $datos, $proyecto);
    }

    public function test_coordinador_desactivado_sin_acceso_o_de_otra_area_se_rechaza_al_editar_sin_cambios_parciales(): void
    {
        $proyecto = $this->proyecto(['coordinador_id' => $this->pedro->id]);
        $editar = fn (array $cambios) => $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, $cambios));

        // Desactivado: aunque no se cambie el coordinador, la edición se rechaza entera (sin sustituto automático).
        $this->pedro->forceFill(['activo' => false])->save();
        $editar(['nombre' => 'Nombre que no debe guardarse'])->assertSessionHasErrors(['coordinador_id' => ValidarCoordinadorProyecto::MENSAJE]);
        $this->assertSame('Modernización del tablero', $proyecto->operacion->fresh()->nombre);
        $this->assertSame(1, $proyecto->fresh()->version);
        $this->assertSame($this->pedro->id, $proyecto->fresh()->coordinador_id);
        $this->assertSame(0, $this->eventos('proyecto.actualizado'));
        $this->assertSame(0, $this->eventos('operacion.actualizada'));

        // Sin acceso vigente al proceso.
        $this->pedro->forceFill(['activo' => true])->save();
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $editar(['nombre' => 'Nombre que no debe guardarse'])->assertSessionHasErrors('coordinador_id');
        // De otra área y proceso.
        $editar(['coordinador_id' => $this->ajeno->id])->assertSessionHasErrors('coordinador_id');
        $this->assertSame(1, $proyecto->fresh()->version);

        // Quitar el coordinador o elegir uno apto sí se acepta.
        $editar(['coordinador_id' => $this->marta->id, 'nombre' => 'Nombre corregido'])->assertSessionHasNoErrors();
        $this->assertSame([$this->marta->id, 2], [$proyecto->fresh()->coordinador_id, $proyecto->fresh()->version]);
    }

    public function test_doble_envio_de_la_edicion_crea_una_sola_version(): void
    {
        $proyecto = $this->proyecto();
        $envio = $this->edicion($proyecto, ['nombre' => 'Nombre editado una vez']);
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $envio)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $envio)->assertSessionHasErrors('version');
        $this->assertSame(2, VersionProyecto::query()->count());
        $this->assertSame(1, $this->eventos('proyecto.actualizado'));
    }

    public function test_errores_de_validacion_no_crean_versiones_ni_auditoria(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['alcance' => 'Nuevo alcance sin motivo informado.']))
            ->assertSessionHasErrors('motivo');
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), $this->edicion($proyecto, ['fecha_limite' => '2027-01-01']))
            ->assertSessionHasErrors('fecha_limite');
        $this->assertSame(1, VersionProyecto::query()->count());
        $this->assertSame(0, $this->eventos('proyecto.actualizado'));
        $this->assertSame(0, $this->eventos('operacion.actualizada'));
    }

    public function test_ordenes_generales_y_correctivas_conservan_la_edicion_de_m5(): void
    {
        $general = Operacion::factory()->create(['area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'proceso_id' => $this->elec->id]);
        $this->actingAs($this->laura)->put(route('operaciones.update', $general), $this->edicionOrden($general, [
            'nombre' => 'Orden general renombrada', 'objetivo' => 'Objetivo general modificado en borrador.', 'fecha_limite' => '2027-05-30',
            'proceso_id' => $this->elec->id, 'subarea_id' => $this->sala->id, 'activo_id' => '',
        ]))->assertSessionHasNoErrors();
        $this->assertSame(['Orden general renombrada', $this->sala->id], [$general->fresh()->nombre, $general->fresh()->subarea_id]);

        $this->actingAs($this->laura)->post(route('correctivos.store'), [
            'titulo' => 'Falla en breaker', 'falla_reportada' => 'El breaker principal se dispara sin carga aparente.',
            'fecha_reporte' => '2027-04-05T08:30', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '',
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2027-04-05', 'fecha_limite' => '2027-04-06', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $correctiva = Operacion::query()->whereHas('ordenCorrectiva')->sole();
        $this->actingAs($this->laura)->put(route('operaciones.update', $correctiva), $this->edicionOrden($correctiva, ['nombre' => 'Breaker principal', 'fecha_limite' => '2027-04-07']))
            ->assertSessionHasNoErrors();
        $this->assertSame('Breaker principal', $correctiva->fresh()->nombre);
        $this->actingAs($this->laura)->get(route('operaciones.edit', $correctiva))->assertOk()->assertDontSee('data-orden-proyecto', false);
    }

    public function test_formulario_m5_muestra_campos_protegidos_de_solo_lectura_en_orden_de_proyecto(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->get(route('operaciones.edit', $proyecto->operacion))->assertOk()
            ->assertSee('data-orden-proyecto', false)->assertSee("Orden central del proyecto {$proyecto->codigo}.")
            ->assertSee(route('proyectos.edit', $proyecto), false)->assertDontSee('name="proceso_id"', false)->assertDontSee('name="area_id"', false)
            ->assertSee('El contexto de un proyecto queda fijo desde su registro.');
    }

    public function test_mensaje_de_consulta_completa_de_incidencias_para_orden_de_proyecto(): void
    {
        $proyecto = $this->proyecto();
        $incidencias = collect(app(RequisitosOrden::class)->cierreTecnico($proyecto->operacion, false))->keyBy('clave')['incidencias'];
        $this->assertSame(EstadoRequisito::Cumplido, $incidencias->estado);
        $this->assertStringContainsString("Consulta completa de asociaciones activas del proyecto {$proyecto->codigo}", $incidencias->detalle);
        $this->assertStringNotContainsString('general o preventiva', $incidencias->detalle);
        // La ficha de la orden muestra los requisitos de cierre a partir de la revisión.
        $proyecto->operacion->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->laura)->get(route('operaciones.show', $proyecto->operacion))->assertSee('Consulta completa de asociaciones activas');
    }

    private function ordenPlanificadaAutorizada(Proyecto $proyecto): Operacion
    {
        $orden = $proyecto->operacion->fresh();
        Actividad::factory()->create(['operacion_id' => $orden->id, 'responsable_id' => $this->pedro->id, 'estado' => EstadoActividad::Pendiente,
            'fecha_inicio' => $orden->getRawOriginal('fecha_inicio'), 'fecha_limite' => $orden->getRawOriginal('fecha_limite')]);
        $orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->autorizarAlcanceVigente($orden);

        return $orden->fresh();
    }

    public function test_b01_auditor_conserva_historia_y_pierde_acceso_al_revocar(): void
    {
        $proyecto = $this->proyecto();

        $this->actingAs($this->ana)
            ->get(route('proyectos.show', $proyecto))
            ->assertOk();

        $this->get(route('proyectos.index'))
            ->assertOk()
            ->assertViewHas('proyectos', fn ($pagina) => $pagina->getCollection()->contains('id', $proyecto->id)
            );

        $this->assertTrue($this->ana->can('verHistorial', $proyecto));

        DB::table('procesos')
            ->where('id', $this->elec->id)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get(route('proyectos.show', $proyecto))
            ->assertOk();

        DB::table('proceso_usuario')
            ->where('proceso_id', $this->elec->id)
            ->where('user_id', $this->ana->id)
            ->update([
                'activo' => false,
                'updated_at' => now(),
            ]);

        $this->get(route('proyectos.show', $proyecto))
            ->assertForbidden();

        $this->get(route('proyectos.index'))
            ->assertOk()
            ->assertViewHas('proyectos', fn ($pagina) => ! $pagina->getCollection()->contains('id', $proyecto->id)
            );

        $this->assertFalse(
            Proyecto::query()
                ->visiblePara($this->ana)
                ->whereKey($proyecto->id)
                ->exists()
        );

        $this->assertFalse($this->ana->can('view', $proyecto));
        $this->assertFalse($this->ana->can('verHistorial', $proyecto));
    }

    public function test_b01_auditor_aisla_proyectos_de_la_misma_area(): void
    {
        $permitido = $this->proyecto();
        $ajeno = $this->proyecto();

        $otroProceso = $this->proceso([
            'codigo' => 'B01-OTRO',
            'nombre' => 'Otro proceso en la misma area',
            'area_id' => $this->area->id,
        ]);

        $ajeno->operacion->forceFill([
            'proceso_id' => $otroProceso->id,
        ])->save();

        $this->actingAs($this->ana)
            ->get(route('proyectos.index'))
            ->assertOk()
            ->assertViewHas('proyectos', fn ($pagina) => $pagina->getCollection()->contains('id', $permitido->id)
                && ! $pagina->getCollection()->contains('id', $ajeno->id)
            );

        $this->get(route('proyectos.show', $permitido))
            ->assertOk();

        $this->get(route('proyectos.show', $ajeno))
            ->assertForbidden();

        $this->assertTrue(
            Proyecto::query()
                ->visiblePara($this->ana)
                ->whereKey($permitido->id)
                ->exists()
        );

        $this->assertFalse(
            Proyecto::query()
                ->visiblePara($this->ana)
                ->whereKey($ajeno->id)
                ->exists()
        );

        $this->assertFalse($this->ana->can('verHistorial', $ajeno));
    }

    public function test_b01_auditor_no_ve_proyecto_sin_proceso(): void
    {
        $proyecto = $this->proyecto();

        $proyecto->operacion->forceFill([
            'proceso_id' => null,
        ])->save();

        $this->actingAs($this->ana)
            ->get(route('proyectos.index'))
            ->assertOk()
            ->assertViewHas('proyectos', fn ($pagina) => ! $pagina->getCollection()->contains('id', $proyecto->id)
            );

        $this->get(route('proyectos.show', $proyecto))
            ->assertForbidden();

        $this->assertFalse(
            Proyecto::query()
                ->visiblePara($this->ana)
                ->whereKey($proyecto->id)
                ->exists()
        );

        $this->assertFalse($this->ana->can('view', $proyecto));
        $this->assertFalse($this->ana->can('verHistorial', $proyecto));
    }

    /** Fase 1 (E): «¿Qué sigue?» muestra las acciones según estado y permisos y explica por qué no están disponibles. */
    public function test_fase1_que_sigue_explica_acciones_por_estado_y_rol(): void
    {
        $proyecto = $this->proyecto(['modalidad' => 'mixta']);
        $panel = fn (User $u) => $this->actingAs($u)->get(route('proyectos.show', $proyecto))->assertOk();

        $panel($this->laura)->assertSee('¿Qué sigue?')->assertSee('Planificar la orden central')
            ->assertSee(route('proyectos.edit', $proyecto), false)
            // Supervisar no basta para contratar: se explica la facultad contractual que falta.
            ->assertDontSee(route('contratos.create', $proyecto), false)->assertSee('requiere la facultad contractual de gestor');
        $panel($this->administrador)->assertSee('El Administrador consulta el proyecto, pero no realiza actos operativos')
            ->assertDontSee(route('proyectos.edit', $proyecto), false);

        // Fuera de borrador, la edición explica la protección del alcance; un proyecto interno no ofrece contratos.
        $proyecto->operacion->forceFill(['estado' => 'planificada'])->save();
        $panel($this->laura)->assertSee('el alcance queda protegido')->assertSee('Solicitar la autorización técnica');
        $interno = $this->proyecto(['nombre' => 'Interno']);
        $panel = $this->actingAs($this->laura)->get(route('proyectos.show', $interno))->assertOk();
        $panel->assertDontSee('Registrar un contrato (queda en borrador');

        // Terminal: sin acciones y con el motivo.
        $interno->operacion->forceFill(['estado' => 'cancelada'])->save();
        $this->actingAs($this->laura)->get(route('proyectos.show', $interno))->assertOk()->assertSee('no admite más cambios');
    }
}
