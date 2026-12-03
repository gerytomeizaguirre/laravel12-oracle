<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\GestionAsignaciones;
use App\Actions\Proyectos\GestionCronograma;
use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\AsignacionEjecutor;
use App\Models\Contrato;
use App\Models\EntregableProyecto;
use App\Models\HistorialCronograma;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * M8.3: hitos, entregables, asignaciones de ejecutores y preparación de modalidades. SQLite :memory:, fecha fija,
 * almacenamiento privado de pruebas (TestCase). Período de las órdenes: 2027-04-10 – 2027-05-30.
 */
class CronogramaM83Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoCatalogo, ContratacionD06ParaPruebas, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $responsableContractual;

    private User $pedro;

    private User $marta;

    private User $ana;

    private User $ajeno;

    private Area $area;

    private Proceso $elec;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2027, 4, 5, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->laura->id);
        $this->responsableContractual = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->responsableContractual->id);
        $this->elec->usuarios()->attach($this->responsableContractual->id, ['activo' => true]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->pedro, $this->marta, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    // ---------------------------------------------------------------- Ayudantes

    private function proyecto(string $modalidad = 'interna', array $cambios = []): Proyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.store'), $cambios + [
            'nombre' => 'Modernización del tablero '.Str::random(4), 'objetivo' => 'Sustituir protecciones obsoletas del tablero principal.',
            'alcance' => 'Ingeniería, sustitución de interruptores y pruebas.', 'modalidad' => $modalidad,
            'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function datosHito(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Ingeniería de detalle', 'resultado_esperado' => 'Planos y memoria de cálculo aprobables.',
            'descripcion' => '', 'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-04-30', 'token_envio' => (string) Str::uuid(),
        ];
    }

    private function hito(Proyecto $proyecto, array $cambios = [], ?User $actor = null): HitoProyecto
    {
        $this->actingAs($actor ?? $this->laura)->post(route('proyectos.hitos.store', $proyecto), $this->datosHito($cambios))->assertSessionHasNoErrors();

        return HitoProyecto::query()->latest('id')->firstOrFail();
    }

    private function datosEntregable(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Planos eléctricos', 'descripcion' => 'Juego completo de planos unifilares firmados.',
            'criterio_aceptacion' => 'Revisados por el supervisor del área sin observaciones abiertas.',
            'fecha_comprometida' => '2027-04-25', 'tipo_ejecucion' => 'interna', 'actividad_id' => '', 'token_envio' => (string) Str::uuid(),
        ];
    }

    private function entregable(Proyecto $proyecto, HitoProyecto $hito, array $cambios = []): EntregableProyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable($cambios))->assertSessionHasNoErrors();

        return EntregableProyecto::query()->latest('id')->firstOrFail();
    }

    private function asignar(Proyecto $proyecto, EntregableProyecto $entregable, array $datos, ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('proyectos.asignaciones.store', [$proyecto, $entregable]), $datos + [
            'token_envio' => (string) Str::uuid(), 'responsabilidad' => 'Elaborar y entregar el resultado comprometido.',
        ]);
    }

    private function interno(Proyecto $proyecto, EntregableProyecto $entregable, User $usuario, ?User $actor = null)
    {
        return $this->asignar($proyecto, $entregable, ['tipo' => 'interna', 'usuario_id' => $usuario->id], $actor);
    }

    private function externo(Proyecto $proyecto, EntregableProyecto $entregable, Contrato $contrato, Proveedor $proveedor, array $cambios = [])
    {
        return $this->asignar($proyecto, $entregable, $cambios + ['tipo' => 'externa', 'contrato_proveedor' => $contrato->id.':'.$proveedor->id]);
    }

    private function proveedor(string $razon = 'Servicios Técnicos Norte'): Proveedor
    {
        return $this->proveedorContratacionParaPrueba($this->admin, $this->laura, $this->responsableContractual,
            $this->area, $this->elec, $razon);
    }

    private function contrato(Proyecto $proyecto, Proveedor $proveedor, array $cambios = [], bool $formalizar = true): Contrato
    {
        $this->actingAs($this->laura)->post(route('contratos.store', $proyecto), $cambios + [
            'referencia' => 'REF-'.Str::random(6), 'objeto' => 'Montaje eléctrico', 'alcance' => 'Montaje y pruebas del tablero.',
            'valor' => '1000.00', 'moneda' => 'HNL', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31',
            'proveedor_ids' => [$proveedor->id], 'token_envio' => (string) Str::uuid(), 'requiere_garantia' => false,
        ])->assertSessionHasNoErrors();
        $contrato = Contrato::query()->latest('id')->firstOrFail();
        if ($formalizar) {
            $this->formalizarContratoParaPrueba($this->laura, $this->responsableContractual, $contrato, '2027-04-02');
        }

        return $contrato->fresh();
    }

    private function requisitos(Proyecto $proyecto)
    {
        return collect(app(ControlPreparacionProyecto::class)->requisitos($proyecto->fresh()))->keyBy('clave');
    }

    private function listo(Proyecto $proyecto): bool
    {
        return app(ControlPreparacionProyecto::class)->impedimentoParaIniciar($proyecto->fresh()->operacion) === null;
    }

    private function planificarYAutorizar(Proyecto $proyecto): Operacion
    {
        $orden = $proyecto->operacion->fresh();
        Actividad::factory()->create(['operacion_id' => $orden->id, 'responsable_id' => $this->pedro->id, 'estado' => EstadoActividad::Pendiente,
            'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30']);
        $orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        $this->autorizarAlcanceVigente($orden);

        return $orden->fresh();
    }

    // ---------------------------------------------------------------- Hitos

    public function test_crea_hito_valido_con_codigo_historial_y_auditoria(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), $this->datosHito())
            ->assertSessionHasNoErrors()->assertRedirect(route('proyectos.hitos.show', [$proyecto, HitoProyecto::query()->sole()]));
        $hito = HitoProyecto::query()->sole();
        $this->assertSame(['H01', 1, 1, 'planificado', 'ingeniería de detalle'], [$hito->codigo, $hito->secuencia, $hito->orden, $hito->estado->value, $hito->nombre_vigente]);
        $this->assertSame($this->laura->id, $hito->creado_por_id);
        $this->assertSame(1, HistorialCronograma::query()->where('entidad', 'hito')->where('accion', 'creado')->count());
        $evento = DB::table('eventos_auditoria')->where('accion', 'hito.creado')->sole();
        $this->assertSame('hito', $evento->entidad_tipo);
        $this->assertStringNotContainsString('memoria de cálculo', (string) $evento->valores.$evento->campos);
        $this->assertSame('H02', $this->hito($proyecto, ['nombre' => 'Montaje', 'fecha_inicio' => '2027-05-01', 'fecha_fin' => '2027-05-30'])->codigo);
    }

    public function test_hito_de_proyecto_inexistente_responde_404(): void
    {
        $this->actingAs($this->laura)->post('/proyectos/999999/hitos', $this->datosHito())->assertNotFound();
        $this->assertSame(0, HitoProyecto::query()->count());
    }

    public function test_fechas_de_hito_incompatibles_se_rechazan(): void
    {
        $proyecto = $this->proyecto();
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['fecha_inicio' => '2027-04-01']))
            ->assertSessionHasErrors('fecha_inicio');
        $this->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['fecha_fin' => '2027-06-15']))->assertSessionHasErrors('fecha_fin');
        $this->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['fecha_inicio' => '2027-04-20', 'fecha_fin' => '2027-04-15']))
            ->assertSessionHasErrors(['fecha_fin' => 'La finalización del hito no puede ser anterior a su inicio.']);
        $this->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['resultado_esperado' => '']))->assertSessionHasErrors('resultado_esperado');
        $this->assertSame(0, HitoProyecto::query()->count());
        $this->assertSame(0, HistorialCronograma::query()->count());
    }

    public function test_supervisor_de_otro_proceso_no_planifica_ni_ve_hitos_ajenos(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $this->actingAs($this->ajeno)->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['nombre' => 'Intrusión']))->assertForbidden();
        $this->get(route('proyectos.hitos.show', [$proyecto, $hito]))->assertForbidden();
        // Un hito de otro proyecto no se alcanza cambiando el ID de la URL.
        $otro = $this->proyecto();
        $this->actingAs($this->laura)->get(route('proyectos.hitos.show', [$otro, $hito]))->assertNotFound();
        $this->put(route('proyectos.hitos.update', [$otro, $hito]), $this->datosHito(['token_envio' => null, 'version' => 1]))->assertNotFound();
        $this->assertSame(1, HitoProyecto::query()->count());
    }

    public function test_nombre_de_hito_repetido_y_doble_envio_no_duplican(): void
    {
        $proyecto = $this->proyecto();
        $datos = $this->datosHito();
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), $datos)->assertSessionHasNoErrors();
        $this->post(route('proyectos.hitos.store', $proyecto), $datos)->assertSessionHasNoErrors();
        $this->assertSame(1, HitoProyecto::query()->count());
        $this->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['nombre' => '  ingeniería   DE detalle ']))->assertSessionHasErrors('nombre');
        // El token de un hito no sirve para registrar en otro proyecto.
        $this->post(route('proyectos.hitos.store', $this->proyecto()), $datos)->assertSessionHasErrors('token_envio');
        $this->assertSame(1, HitoProyecto::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'hito.creado')->count());
    }

    public function test_edicion_de_hito_versiona_rechaza_obsoletos_y_conserva_historial(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $edicion = $this->datosHito(['token_envio' => null, 'version' => 1, 'nombre' => 'Ingeniería y permisos', 'motivo' => 'Se incorporan permisos']);
        unset($edicion['token_envio']);
        $this->actingAs($this->laura)->put(route('proyectos.hitos.update', [$proyecto, $hito]), $edicion)->assertSessionHasNoErrors();
        $this->put(route('proyectos.hitos.update', [$proyecto, $hito]), [...$edicion, 'nombre' => 'Cambio con formulario viejo'])
            ->assertSessionHasErrors(['version' => GestionCronograma::OBSOLETO]);
        $hito->refresh();
        $this->assertSame(['Ingeniería y permisos', 2], [$hito->nombre, $hito->version]);
        $historial = HistorialCronograma::query()->where('entidad', 'hito')->orderBy('version')->get();
        $this->assertSame(['Ingeniería de detalle', 'Ingeniería y permisos'], $historial->pluck('datos.nombre')->all());
        $this->assertSame('Se incorporan permisos', $historial[1]->motivo);
        $this->expectException(LogicException::class);
        $historial[0]->forceFill(['motivo' => 'reescrito'])->save();
    }

    // ---------------------------------------------------------------- Entregables

    public function test_crea_entregable_con_criterio_de_aceptacion_y_codigo_del_hito(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['criterio_aceptacion' => '']))
            ->assertSessionHasErrors('criterio_aceptacion');
        $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['criterio_aceptacion' => 'corto']))
            ->assertSessionHasErrors('criterio_aceptacion');
        $entregable = $this->entregable($proyecto, $hito);
        $this->assertSame(['H01-E01', 'interna', 'planificado', $proyecto->id], [$entregable->codigo, $entregable->tipo_ejecucion->value, $entregable->estado->value, $entregable->proyecto_id]);
        // No hay estado «aceptado»: el campo estado no se acepta del formulario.
        $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['nombre' => 'Otro', 'estado' => 'aceptado']))
            ->assertSessionHasErrors('estado');
        $this->assertSame(0, Actividad::query()->count());
    }

    public function test_entregable_de_hito_ajeno_fuera_de_fechas_o_de_otra_modalidad_se_rechaza(): void
    {
        $proyecto = $this->proyecto();
        $otro = $this->proyecto();
        $hitoAjeno = $this->hito($otro);
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hitoAjeno]), $this->datosEntregable())->assertNotFound();
        $hito = $this->hito($proyecto);
        $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['fecha_comprometida' => '2027-05-10']))
            ->assertSessionHasErrors('fecha_comprometida');
        $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['tipo_ejecucion' => 'externa']))
            ->assertSessionHasErrors('tipo_ejecucion');
        // Actividad de otra orden: rechazada.
        $ajena = Actividad::factory()->create(['operacion_id' => $otro->operacion_id, 'responsable_id' => $this->pedro->id]);
        $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['actividad_id' => $ajena->id]))
            ->assertSessionHasErrors('actividad_id');
        $this->assertSame(0, EntregableProyecto::query()->where('proyecto_id', $proyecto->id)->count());
        // Integridad en base: un entregable no puede apuntar a un hito de otro proyecto.
        $this->expectException(QueryException::class);
        DB::table('entregables_proyecto')->insert(['proyecto_id' => $proyecto->id, 'hito_id' => $hitoAjeno->id, 'token_envio' => (string) Str::uuid(),
            'secuencia' => 9, 'codigo' => 'X', 'nombre' => 'X', 'descripcion' => 'X', 'criterio_aceptacion' => 'X', 'fecha_comprometida' => '2027-04-20',
            'tipo_ejecucion' => 'interna', 'estado' => 'planificado', 'version' => 1, 'creado_por_id' => $this->laura->id, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- Asignaciones internas

    public function test_asigna_usuario_interno_autorizado_y_rechaza_inactivo_sin_acceso_o_de_otra_area(): void
    {
        $proyecto = $this->proyecto();
        $entregable = $this->entregable($proyecto, $this->hito($proyecto));
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasNoErrors();
        // La ficha del hito y la del proyecto aplican el mismo criterio de validez.
        $this->get(route('proyectos.hitos.show', [$proyecto, $entregable->hito_id]))->assertSee('data-preparacion-entregable="con-ejecutor"', false);
        $this->get(route('proyectos.show', $proyecto))->assertSee('Ejecutor válido')->assertDontSee('Sin ejecutor válido');
        $asignacion = AsignacionEjecutor::query()->sole();
        $this->assertSame(['interna', $this->pedro->id, null, null, true], [$asignacion->tipo->value, $asignacion->usuario_id, $asignacion->proveedor_id, $asignacion->contrato_id, $asignacion->activa]);

        $inactivo = User::factory()->rol('operador')->create(['area_id' => $this->area->id, 'activo' => false]);
        $this->elec->usuarios()->attach($inactivo, ['activo' => true]);
        $this->interno($proyecto, $entregable, $inactivo)->assertSessionHasErrors('usuario_id');
        $sinAcceso = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->interno($proyecto, $entregable, $sinAcceso)->assertSessionHasErrors('usuario_id');
        $this->interno($proyecto, $entregable, $this->ajeno)->assertSessionHasErrors('usuario_id');
        $this->interno($proyecto, $entregable, $this->ana)->assertSessionHasErrors('usuario_id');
        // Mezclar usuario y proveedor en la misma asignación se rechaza antes de llegar a la acción.
        $this->asignar($proyecto, $entregable, ['tipo' => 'interna', 'usuario_id' => $this->marta->id, 'contrato_proveedor' => '1:1'])
            ->assertSessionHasErrors('contrato_proveedor');
        $this->asignar($proyecto, $entregable, ['tipo' => 'externa', 'usuario_id' => $this->marta->id])->assertSessionHasErrors('usuario_id');
        $this->assertSame(1, AsignacionEjecutor::query()->count());
    }

    public function test_asignacion_duplicada_doble_envio_y_retiro_con_historial(): void
    {
        $proyecto = $this->proyecto();
        $entregable = $this->entregable($proyecto, $this->hito($proyecto));
        $token = (string) Str::uuid();
        $this->asignar($proyecto, $entregable, ['tipo' => 'interna', 'usuario_id' => $this->pedro->id, 'token_envio' => $token])->assertSessionHasNoErrors();
        $this->asignar($proyecto, $entregable, ['tipo' => 'interna', 'usuario_id' => $this->pedro->id, 'token_envio' => $token])->assertSessionHasNoErrors();
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasErrors('ejecutor');
        $this->assertSame(1, AsignacionEjecutor::query()->count());

        $asignacion = AsignacionEjecutor::query()->sole();
        $this->actingAs($this->laura)->patch(route('proyectos.asignaciones.retirar', [$proyecto, $asignacion]), ['motivo' => 'Reasignado a otra persona'])
            ->assertSessionHasNoErrors();
        $this->patch(route('proyectos.asignaciones.retirar', [$proyecto, $asignacion]), ['motivo' => 'Segundo intento'])->assertSessionHasErrors('asignacion');
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasNoErrors();
        $this->assertSame(2, AsignacionEjecutor::query()->count());
        $retirada = $asignacion->fresh();
        $this->assertFalse($retirada->activa);
        $this->assertSame(['Reasignado a otra persona', $this->laura->id], [$retirada->motivo_retiro, $retirada->retirada_por_id]);
        $this->assertSame(['creada', 'retirada'], HistorialCronograma::query()->where('entidad', 'asignacion_ejecutor')->where('entidad_id', $asignacion->id)
            ->orderBy('version')->pluck('accion')->all());
        // Las filas no se editan ni se borran.
        $this->assertThrows(fn () => $retirada->forceFill(['usuario_id' => $this->marta->id])->save(), LogicException::class);
        $this->assertThrows(fn () => $retirada->delete(), LogicException::class);
    }

    // ---------------------------------------------------------------- Asignaciones externas

    public function test_asigna_proveedor_externo_con_contrato_valido_y_rechaza_relaciones_invalidas(): void
    {
        $proyecto = $this->proyecto('externa');
        $entregable = $this->entregable($proyecto, $this->hito($proyecto), ['tipo_ejecucion' => 'externa']);
        $proveedor = $this->proveedor();
        $ajeno = $this->proveedor('Taller Ajeno');
        $contrato = $this->contrato($proyecto, $proveedor);

        // Proveedor que no es parte del contrato (no tiene contrato en el proyecto).
        $this->externo($proyecto, $entregable, $contrato, $ajeno)->assertSessionHasErrors('proveedor_id');
        // Contrato de otro proyecto.
        $otro = $this->proyecto('externa');
        $contratoAjeno = $this->contrato($otro, $proveedor);
        $this->externo($proyecto, $entregable, $contratoAjeno, $proveedor)->assertSessionHasErrors('contrato_id');
        // Vigencia que no cubre la participación.
        $corto = $this->contrato($proyecto, $proveedor, ['fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-04-15'], false);
        $this->externo($proyecto, $entregable, $corto, $proveedor)->assertSessionHasErrors('contrato_id');
        $this->assertStringContainsString('no cubre la participación', session('errors')->first('contrato_id'));
        // Tipo distinto del entregable.
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasErrors('tipo');

        $this->externo($proyecto, $entregable, $contrato, $proveedor)->assertSessionHasNoErrors();
        $asignacion = AsignacionEjecutor::query()->sole();
        $this->assertSame(['externa', null, $proveedor->id, $contrato->id], [$asignacion->tipo->value, $asignacion->usuario_id, $asignacion->proveedor_id, $asignacion->contrato_id]);
    }

    public function test_contrato_terminado_o_cancelado_y_proveedor_inactivo_no_admiten_asignaciones(): void
    {
        $proyecto = $this->proyecto('externa');
        $entregable = $this->entregable($proyecto, $this->hito($proyecto), ['tipo_ejecucion' => 'externa']);
        $proveedor = $this->proveedor();
        $cancelado = $this->contrato($proyecto, $proveedor);
        $this->actingAs($this->responsableContractual)->patch(route('contratos.estado', $cancelado), ['version' => $cancelado->version, 'estado' => 'cancelado', 'motivo' => 'Rescindido'])
            ->assertSessionHasNoErrors();
        $this->externo($proyecto, $entregable, $cancelado->fresh(), $proveedor)->assertSessionHasErrors('contrato_id');
        $this->assertStringContainsString('no admite asignaciones', session('errors')->first('contrato_id'));

        $vigente = $this->contrato($proyecto, $proveedor);
        $this->actingAs($this->laura)->patch(route('proveedores.desactivar', $proveedor), ['version' => $proveedor->fresh()->version, 'motivo' => 'Sin operaciones'])
            ->assertSessionHasNoErrors();
        $this->externo($proyecto, $entregable, $vigente, $proveedor)->assertSessionHasErrors('proveedor_id');
        $this->assertSame(0, AsignacionEjecutor::query()->count());
    }

    public function test_integridad_en_base_impide_contrato_de_otro_proyecto_y_mezcla_de_ejecutores(): void
    {
        $proyecto = $this->proyecto('externa');
        $entregable = $this->entregable($proyecto, $this->hito($proyecto), ['tipo_ejecucion' => 'externa']);
        $proveedor = $this->proveedor();
        $contratoAjeno = $this->contrato($this->proyecto('externa'), $proveedor, [], false);
        $fila = ['proyecto_id' => $proyecto->id, 'entregable_id' => $entregable->id, 'tipo' => 'externa', 'proveedor_id' => $proveedor->id,
            'contrato_id' => $contratoAjeno->id, 'responsabilidad' => 'X', 'activa' => true, 'creado_por_id' => $this->laura->id,
            'created_at' => now(), 'updated_at' => now()];
        $this->assertThrows(fn () => DB::table('asignaciones_ejecutor')->insert($fila + ['token_envio' => (string) Str::uuid()]), QueryException::class);
        $mezcla = (new AsignacionEjecutor)->forceFill(['proyecto_id' => $proyecto->id, 'entregable_id' => $entregable->id, 'token_envio' => (string) Str::uuid(),
            'tipo' => 'interna', 'usuario_id' => $this->pedro->id, 'proveedor_id' => $proveedor->id, 'responsabilidad' => 'X', 'creado_por_id' => $this->laura->id]);
        $this->assertThrows(fn () => $mezcla->save(), LogicException::class);
        $this->assertSame(0, AsignacionEjecutor::query()->count());
    }

    // ---------------------------------------------------------------- Preparación de modalidades

    public function test_proyecto_sin_hitos_no_esta_preparado(): void
    {
        foreach (['interna', 'externa', 'mixta'] as $modalidad) {
            $proyecto = $this->proyecto($modalidad);
            $requisitos = $this->requisitos($proyecto);
            $this->assertSame(EstadoRequisito::NoVerificable, $requisitos['cronograma']->estado);
            $this->assertFalse($this->listo($proyecto));
        }
        // Un hito sin entregables bloquea.
        $proyecto = $this->proyecto();
        $this->hito($proyecto);
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($proyecto)['cronograma']->estado);
        $this->assertSame(EstadoRequisito::NoVerificable, $this->requisitos($proyecto)['personal_interno']->estado);
    }

    public function test_proyecto_interno_preparado_y_con_responsables_faltantes(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $uno = $this->entregable($proyecto, $hito);
        $dos = $this->entregable($proyecto, $hito, ['nombre' => 'Memoria de cálculo']);
        $this->interno($proyecto, $uno, $this->pedro)->assertSessionHasNoErrors();
        $requisito = $this->requisitos($proyecto)['personal_interno'];
        $this->assertSame(EstadoRequisito::Pendiente, $requisito->estado);
        $this->assertStringContainsString($dos->codigo, $requisito->detalle);
        $this->assertFalse($this->listo($proyecto));

        // Reutiliza la responsabilidad de M5: actividad vinculada con responsable apto, sin asignación redundante.
        $actividad = Actividad::factory()->create(['operacion_id' => $proyecto->operacion_id, 'responsable_id' => $this->marta->id,
            'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-04-25']);
        $this->actingAs($this->laura)->put(route('proyectos.entregables.update', [$proyecto, $dos]), [
            ...collect($this->datosEntregable(['nombre' => 'Memoria de cálculo', 'actividad_id' => $actividad->id]))->except('token_envio')->all(), 'version' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitos($proyecto)['personal_interno']->estado);
        $this->assertTrue($this->listo($proyecto));
        $this->assertSame(1, Actividad::query()->count());

        // La pérdida de alcance afecta la preparación actual sin borrar la asignación histórica.
        $this->pedro->forceFill(['activo' => false])->save();
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($proyecto)['personal_interno']->estado);
        $this->assertTrue(AsignacionEjecutor::query()->where('usuario_id', $this->pedro->id)->where('activa', true)->exists());
    }

    public function test_proyecto_externo_con_contrato_sin_ejecutores_y_con_asignaciones_verificables(): void
    {
        $proyecto = $this->proyecto('externa');
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proyecto, $proveedor);
        $requisitos = $this->requisitos($proyecto);
        $this->assertSame(EstadoRequisito::Cumplido, $requisitos['contratos']->estado);
        $this->assertSame(EstadoRequisito::NoVerificable, $requisitos['ejecutores_externos']->estado);
        $this->assertStringContainsString('un contrato sin trabajo asignado no acredita ejecutores', $requisitos['ejecutores_externos']->detalle);

        $entregable = $this->entregable($proyecto, $this->hito($proyecto), ['tipo_ejecucion' => 'externa']);
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($proyecto)['ejecutores_externos']->estado);
        $this->externo($proyecto, $entregable, $contrato, $proveedor)->assertSessionHasNoErrors();
        $requisitos = $this->requisitos($proyecto);
        $this->assertSame(EstadoRequisito::Cumplido, $requisitos['ejecutores_externos']->estado);
        $this->assertSame(EstadoRequisito::Cumplido, $requisitos['cronograma']->estado);
        $this->assertTrue($this->listo($proyecto));

        // Desactivar después al proveedor conserva la asignación pero bloquea la preparación actual.
        $this->actingAs($this->laura)->patch(route('proveedores.desactivar', $proveedor), ['version' => $proveedor->fresh()->version, 'motivo' => 'Baja comercial'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($proyecto)['ejecutores_externos']->estado);
        $this->assertTrue(AsignacionEjecutor::query()->sole()->activa);
    }

    public function test_asignacion_a_contrato_en_borrador_no_acredita_hasta_formalizar(): void
    {
        $proyecto = $this->proyecto('externa');
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proyecto, $proveedor, [], false);
        $entregable = $this->entregable($proyecto, $this->hito($proyecto), ['tipo_ejecucion' => 'externa']);
        $this->externo($proyecto, $entregable, $contrato, $proveedor)->assertSessionHasNoErrors();
        $requisitos = $this->requisitos($proyecto);
        $this->assertSame(EstadoRequisito::Pendiente, $requisitos['contratos']->estado);
        $this->assertSame(EstadoRequisito::Pendiente, $requisitos['ejecutores_externos']->estado);
        $this->assertFalse($this->listo($proyecto));
    }

    public function test_proyecto_mixto_exige_ambas_participaciones(): void
    {
        $proveedor = $this->proveedor();
        // Solo internos.
        $soloInternos = $this->proyecto('mixta');
        $this->contrato($soloInternos, $proveedor);
        $this->interno($soloInternos, $this->entregable($soloInternos, $this->hito($soloInternos)), $this->pedro)->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitos($soloInternos)['personal_interno']->estado);
        $this->assertSame(EstadoRequisito::NoVerificable, $this->requisitos($soloInternos)['ejecutores_externos']->estado);
        $this->assertFalse($this->listo($soloInternos));
        // Solo externos.
        $soloExternos = $this->proyecto('mixta');
        $contrato = $this->contrato($soloExternos, $proveedor);
        $this->externo($soloExternos, $this->entregable($soloExternos, $this->hito($soloExternos), ['tipo_ejecucion' => 'externa']), $contrato, $proveedor)
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::NoVerificable, $this->requisitos($soloExternos)['personal_interno']->estado);
        $this->assertFalse($this->listo($soloExternos));
        // Ambas, distribuidas en entregables distintos (sin exigir las dos en cada hito).
        $hitoExterno = HitoProyecto::query()->where('proyecto_id', $soloExternos->id)->sole();
        $hitoInterno = $this->hito($soloExternos, ['nombre' => 'Puesta en marcha', 'fecha_inicio' => '2027-05-01', 'fecha_fin' => '2027-05-30']);
        $interno = $this->entregable($soloExternos, $hitoInterno, ['nombre' => 'Pruebas de aceptación', 'fecha_comprometida' => '2027-05-20']);
        $this->interno($soloExternos, $interno, $this->marta)->assertSessionHasNoErrors();
        // Fase 2: con ambas partes cubiertas, todavía falta justificar la ejecución mixta.
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($soloExternos)['justificacion_mixta']->estado);
        $this->assertFalse($this->listo($soloExternos));
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $soloExternos), [
            'justificacion_mixta' => 'El personal institucional realiza las pruebas de aceptación; el proveedor ejecuta el montaje contratado.',
            'version' => $soloExternos->fresh()->version,
        ])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitos($soloExternos)['justificacion_mixta']->estado);
        $this->assertTrue($this->listo($soloExternos));
        $this->assertNotSame($hitoExterno->id, $hitoInterno->id);
        $this->actingAs($this->laura)->get(route('proyectos.show', $soloExternos))->assertOk()
            ->assertSee('Interno:')->assertSee('Marta Díaz')->assertSee('Externo:')->assertSee('Servicios Técnicos Norte · '.$contrato->codigo)
            ->assertSee('data-preparacion="lista"', false);
    }

    // ---------------------------------------------------------------- Edición tras planificar y permisos

    public function test_cronograma_y_responsables_se_bloquean_tras_planificar_tambien_al_administrador(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $entregable = $this->entregable($proyecto, $hito);
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasNoErrors();
        $asignacion = AsignacionEjecutor::query()->sole();
        $proyecto->operacion->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        foreach ([$this->laura, $this->admin] as $gestor) {
            $this->actingAs($gestor)->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['nombre' => 'Nuevo']))->assertForbidden();
            $this->put(route('proyectos.hitos.update', [$proyecto, $hito]), collect($this->datosHito(['version' => 1, 'nombre' => 'Cambio']))->except('token_envio')->all())->assertForbidden();
            $this->post(route('proyectos.entregables.store', [$proyecto, $hito]), $this->datosEntregable(['nombre' => 'Nuevo']))->assertForbidden();
            $this->interno($proyecto, $entregable, $this->marta, $gestor)->assertForbidden();
            $this->patch(route('proyectos.asignaciones.retirar', [$proyecto, $asignacion]), ['motivo' => 'Cambio silencioso'])->assertForbidden();
            $this->get(route('proyectos.hitos.edit', [$proyecto, $hito]))->assertForbidden();
            $this->get(route('proyectos.hitos.show', [$proyecto, $hito]))->assertOk()->assertDontSee('Asignar ejecutor')
                ->assertSee('el cronograma y sus responsables quedan protegidos');
        }
        // La acción también lo impide aunque se llame directamente.
        $this->assertThrows(fn () => app(GestionAsignaciones::class)->retirar($this->admin, $asignacion, 'Directo'), AuthorizationException::class);
        $this->assertTrue($asignacion->fresh()->activa);
        $this->assertSame(1, $hito->fresh()->version);
    }

    public function test_permisos_por_rol_operador_asignado_consulta_y_auditor_solo_lee(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $entregable = $this->entregable($proyecto, $hito);
        // Sin asignación, el operador no ve el proyecto.
        $this->actingAs($this->pedro)->get(route('proyectos.show', $proyecto))->assertForbidden();
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->get(route('proyectos.show', $proyecto))->assertOk()->assertSee($hito->nombre)->assertDontSee('Registrar hito');
        $this->get(route('proyectos.index'))->assertSee($proyecto->codigo);
        $this->get(route('proyectos.hitos.show', [$proyecto, $hito]))->assertOk()->assertSee($entregable->criterio_aceptacion)->assertDontSee('Asignar ejecutor');
        $this->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['nombre' => 'X']))->assertForbidden();
        $this->interno($proyecto, $entregable, $this->marta, $this->pedro)->assertForbidden();
        // Ver el proyecto no da acceso a los contratos ni a sus documentos privados.
        $this->get(route('contratos.index'))->assertForbidden();
        // Marta (no asignada) sigue sin acceso.
        $this->actingAs($this->marta)->get(route('proyectos.hitos.show', [$proyecto, $hito]))->assertForbidden();
        // Auditor: consulta e historial, sin modificar.
        $this->actingAs($this->ana)->get(route('proyectos.hitos.show', [$proyecto, $hito]))->assertOk()->assertSee('Historial del hito');
        $this->post(route('proyectos.hitos.store', $proyecto), $this->datosHito(['nombre' => 'Y']))->assertForbidden();
        $this->patch(route('proyectos.hitos.retirar', [$proyecto, $hito]), ['version' => 1, 'motivo' => 'Intento'])->assertForbidden();
        $this->assertSame(1, HitoProyecto::query()->count());
    }

    public function test_retiros_exigen_motivo_y_no_dejan_dependientes_colgando(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $entregable = $this->entregable($proyecto, $hito);
        $this->interno($proyecto, $entregable, $this->pedro)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('proyectos.hitos.retirar', [$proyecto, $hito]), ['version' => 1, 'motivo' => ''])->assertSessionHasErrors('motivo');
        $this->patch(route('proyectos.hitos.retirar', [$proyecto, $hito]), ['version' => 1, 'motivo' => 'Fuera de alcance'])->assertSessionHasErrors('hito');
        $this->patch(route('proyectos.entregables.retirar', [$proyecto, $entregable]), ['version' => 1, 'motivo' => 'Fuera de alcance'])->assertSessionHasErrors('entregable');
        $this->patch(route('proyectos.asignaciones.retirar', [$proyecto, AsignacionEjecutor::query()->sole()]), ['motivo' => 'Fuera de alcance'])->assertSessionHasNoErrors();
        $this->patch(route('proyectos.entregables.retirar', [$proyecto, $entregable]), ['version' => 1, 'motivo' => 'Fuera de alcance'])->assertSessionHasNoErrors();
        $this->patch(route('proyectos.hitos.retirar', [$proyecto, $hito]), ['version' => 1, 'motivo' => 'Fuera de alcance'])->assertSessionHasNoErrors();
        $this->assertSame('retirado', $hito->fresh()->estado->value);
        $this->assertSame(3, EntregableProyecto::query()->count() + HitoProyecto::query()->count() + AsignacionEjecutor::query()->count());
        // Retirado, el nombre puede reutilizarse sin perder el registro anterior.
        $this->hito($proyecto);
        $this->assertSame(2, HitoProyecto::query()->count());
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($proyecto)['cronograma']->estado);
    }

    public function test_edicion_de_la_ficha_no_deja_el_cronograma_incoherente(): void
    {
        $proyecto = $this->proyecto('mixta');
        $hito = $this->hito($proyecto);
        $this->entregable($proyecto, $hito, ['tipo_ejecucion' => 'externa']);
        $proyecto->refresh()->load('operacion');
        $edicion = ['nombre' => $proyecto->operacion->nombre, 'objetivo' => $proyecto->operacion->objetivo, 'alcance' => $proyecto->alcance,
            'modalidad' => 'mixta', 'coordinador_id' => '', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30', 'motivo' => 'Ajuste del proyecto', 'version' => 1];
        $this->actingAs($this->laura)->put(route('proyectos.update', $proyecto), [...$edicion, 'fecha_inicio' => '2027-04-15'])->assertSessionHasErrors('fecha_inicio');
        $this->put(route('proyectos.update', $proyecto), [...$edicion, 'modalidad' => 'interna'])->assertSessionHasErrors('modalidad');
        $this->assertSame(1, $proyecto->fresh()->version);
        $this->assertSame('2027-04-10', $proyecto->operacion->fresh()->getRawOriginal('fecha_inicio'));
        // Mover el hito con entregables fuera de su nuevo rango se rechaza.
        $this->put(route('proyectos.hitos.update', [$proyecto, $hito]), collect($this->datosHito(['version' => 1, 'fecha_fin' => '2027-04-20']))->except('token_envio')->all())
            ->assertSessionHasErrors('fecha_inicio');
        $this->assertSame('2027-04-30', $hito->fresh()->fecha_fin->format('Y-m-d'));
    }

    public function test_iniciar_ejecucion_sigue_exigiendo_la_autorizacion_tecnica_de_m5(): void
    {
        $proyecto = $this->proyecto();
        $this->interno($proyecto, $this->entregable($proyecto, $this->hito($proyecto)), $this->pedro)->assertSessionHasNoErrors();
        $this->assertTrue($this->listo($proyecto));
        $orden = $proyecto->operacion->fresh();
        Actividad::factory()->create(['operacion_id' => $orden->id, 'responsable_id' => $this->pedro->id, 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30']);
        $orden->forceFill(['estado' => EstadoOperacion::Planificada])->save();
        // M8 preparado, pero sin autorización técnica M5: no inicia.
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasErrors('estado');
        $this->assertStringNotContainsString("El proyecto {$proyecto->codigo}", session('errors')->first('estado'));
        $this->assertSame(EstadoOperacion::Planificada, $orden->fresh()->estado);
        $this->autorizarAlcanceVigente($orden);
        $this->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);
        // M10 sigue bloqueando el cierre financiero.
        // B-08: sin cierre financiero confirmado, M10 queda pendiente (ya no «no verificable»).$orden->fresh())->estado);
    }

    public function test_externo_sin_asignaciones_no_inicia_aunque_m5_este_autorizado(): void
    {
        $proyecto = $this->proyecto('externa');
        $this->contrato($proyecto, $this->proveedor());
        $orden = $this->planificarYAutorizar($proyecto);
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasErrors('estado');
        $mensaje = session('errors')->first('estado');
        $this->assertStringContainsString('Ejecutores externos asignados (M8.3) — no verificable', $mensaje);
        $this->assertSame(EstadoOperacion::Planificada, $orden->fresh()->estado);
    }

    public function test_interfaz_de_cronograma_formularios_y_alertas(): void
    {
        $proyecto = $this->proyecto('mixta');
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()->assertSee('Cronograma, entregables y ejecutores')
            ->assertSee('Todavía no hay hitos planificados.')->assertSee('data-alertas-planificacion', false)
            ->assertSee(route('proyectos.hitos.create', $proyecto), false)->assertDontSee('Pendiente · M8.3');
        $this->get(route('proyectos.hitos.create', $proyecto))->assertOk()->assertSee('Registrar hito');
        $hito = $this->hito($proyecto);
        $this->get(route('proyectos.entregables.create', [$proyecto, $hito]))->assertOk()->assertSee('Criterio de aceptación')->assertSee('Ejecución externa');
        $this->entregable($proyecto, $hito);
        $this->get(route('proyectos.hitos.show', [$proyecto, $hito]))->assertOk()->assertSee('Consultar presentaciones, evidencias y decisiones')
            ->assertSee('Asignar ejecutor institucional')->assertSee('Pedro Ruiz')->assertSee('Sin ejecutor válido');
        $this->get(route('proyectos.entregables.edit', [$proyecto, EntregableProyecto::query()->sole()]))->assertOk();
        $this->get(route('proyectos.hitos.edit', [$proyecto, $hito]))->assertOk()->assertSee('Guardar versión 2');
    }

    public function test_b01_revocacion_bloquea_hitos_y_entregables(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $entregable = $this->entregable($proyecto, $hito);

        $this->actingAs($this->ana)
            ->get(route('proyectos.hitos.show', [$proyecto, $hito]))
            ->assertOk();

        $this->get(route('proyectos.entregables.show', [
            $proyecto, $entregable,
        ]))->assertOk();

        $this->elec->usuarios()->updateExistingPivot(
            $this->ana->id,
            ['activo' => false]
        );

        $this->get(route('proyectos.hitos.show', [
            $proyecto, $hito,
        ]))->assertForbidden();

        $this->get(route('proyectos.entregables.show', [
            $proyecto, $entregable,
        ]))->assertForbidden();

        $this->assertFalse($this->ana->can('view', $proyecto));
        $this->assertFalse($this->ana->can('view', $entregable));
    }

    public function test_b01_ids_ajenos_no_permiten_consultar_dependientes(): void
    {
        $permitido = $this->proyecto();
        $otro = $this->proyecto();

        $hitoAjeno = $this->hito($otro);
        $entregableAjeno = $this->entregable($otro, $hitoAjeno);

        $this->actingAs($this->admin)
            ->get(route('proyectos.hitos.show', [
                $permitido, $hitoAjeno,
            ]))->assertNotFound();

        $this->get(route('proyectos.entregables.show', [
            $permitido, $entregableAjeno,
        ]))->assertNotFound();
    }
}
