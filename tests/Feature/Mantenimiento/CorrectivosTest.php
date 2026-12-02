<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\NivelAplicacion;
use App\Enums\OrigenCorrectivo;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\IntervencionMantenimiento;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\SolicitudAutorizacion;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * M6.4: mantenimiento correctivo manual sobre el modelo central de órdenes (M5) y la intervención técnica (M6.3).
 * Fechas fijadas con travelTo. Los archivos van al disco temporal aislado de tests/TestCase.php.
 */
class CorrectivosTest extends TestCase
{
    use ConAutorizacionTecnica, ContextoCatalogo, RefreshDatabase;

    private User $administrador;

    private User $laura;

    private User $diego;

    private User $pedro;

    private User $marta;

    private User $ana;

    private Area $area;

    private Proceso $elec;

    private Proceso $hidro;

    private Subarea $sala;

    private Subarea $patio;

    private TipoActivo $tipo;

    private Activo $tablero;

    private Activo $ups;

    private Activo $bomba;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));

        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->sala = $this->subarea($this->elec, ['codigo' => 'SALA', 'nombre' => 'Sala eléctrica']);
        $this->patio = $this->subarea($this->elec, ['codigo' => 'PATIO', 'nombre' => 'Patio de equipos']);
        $this->tipo = $this->tipo([$this->elec, $this->hidro]);
        $this->tablero = $this->activo($this->elec, $this->tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal', 'subarea_id' => $this->sala->id]);
        $this->ups = $this->activo($this->elec, $this->tipo, ['codigo' => 'UPS-01', 'nombre' => 'UPS de sala', 'subarea_id' => $this->sala->id]);
        $this->bomba = $this->activo($this->hidro, $this->tipo, ['codigo' => 'BOM-01', 'nombre' => 'Bomba de pozo']);

        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->diego->id]);
        $this->area->aprobadores()->attach($this->diego->id, ['activo' => true, 'designado_por_id' => $this->administrador->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->diego, $this->pedro, $this->marta, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'titulo' => 'UPS sin respaldo', 'falla_reportada' => 'La UPS no conmuta a baterías durante los cortes de energía.',
            'fecha_reporte' => '2027-03-01T08:30', 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => $this->ups->id,
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03', 'token_envio' => (string) Str::uuid(),
        ];
    }

    private function registrar(?User $actor = null, array $cambios = [])
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('correctivos.store'), $this->datos($cambios));
    }

    /** Orden correctiva registrada por HTTP y llevada a ejecución con autorización vigente (atajo de M5.3). */
    private function correctivoEnEjecucion(array $cambios = []): Operacion
    {
        $this->registrar(null, $cambios)->assertSessionHasNoErrors();
        $orden = Operacion::query()->latest('id')->first();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        // El trabajo se registra después de realizarse (no se admiten fechas futuras).
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));

        return $orden->fresh();
    }

    private function intervencion(array $cambios = []): array
    {
        return $cambios + [
            'tipo' => 'correctiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-01T10:00', 'fin_real' => '2027-03-01T11:30',
            'falla_detectada' => 'Relé de transferencia quemado.', 'diagnostico' => 'El relé no cierra el circuito de baterías.',
            'trabajo_realizado' => 'Sustitución del relé y prueba de conmutación.', 'observaciones' => '', 'recomendaciones' => '',
        ];
    }

    private function completar(Operacion $orden): void
    {
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-prueba-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 512)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, 'reparacion-ups.pdf', null, null, true);
    }

    public function test_registro_valido_crea_orden_m5_en_borrador_sin_plan_ni_autorizacion(): void
    {
        $this->actingAs($this->laura)->get(route('correctivos.create'))->assertOk()
            ->assertSee(['Registrar mantenimiento correctivo', 'UPS-01', 'Pedro Ruiz'])->assertDontSee('BOM-01');

        $respuesta = $this->registrar();
        $orden = Operacion::query()->sole();
        $respuesta->assertRedirect(route('operaciones.show', $orden))->assertSessionHasNoErrors();

        // Orden central de M5: borrador, área del proceso, subárea tomada del activo, sin plan ni ocurrencia.
        $this->assertSame([EstadoOperacion::Borrador, $this->area->id, $this->elec->id, $this->sala->id, $this->ups->id, $this->laura->id, $this->laura->id, 'alta'],
            [$orden->estado, (int) $orden->area_id, (int) $orden->proceso_id, (int) $orden->subarea_id, (int) $orden->activo_id,
                (int) $orden->supervisor_id, (int) $orden->creado_por_id, $orden->prioridad->value]);
        $this->assertSame([0, 0, 0], [OcurrenciaMantenimiento::query()->count(), PlanMantenimiento::query()->count(), SolicitudAutorizacion::query()->count()]);
        $actividad = $orden->actividades()->sole();
        $this->assertSame([$this->pedro->id, EstadoActividad::Pendiente], [(int) $actividad->responsable_id, $actividad->estado]);

        $correctivo = OrdenCorrectiva::query()->sole();
        $this->assertSame([OrigenCorrectivo::Manual, null, $this->laura->id, '2027-03-01 14:30'],
            [$correctivo->origen, $correctivo->ticket_id, (int) $correctivo->reportado_por_id, $correctivo->fecha_reporte->utc()->format('Y-m-d H:i')]);
        // El reporte es inmutable.
        $this->assertThrows(fn () => $correctivo->forceFill(['falla_reportada' => 'alterada'])->save(), LogicException::class);
        $this->assertThrows(fn () => $correctivo->delete(), LogicException::class);

        // Auditoría: alta de la orden, de la actividad y del correctivo, sin copiar el texto de la falla.
        $acciones = DB::table('eventos_auditoria')->pluck('accion')->all();
        $this->assertEqualsCanonicalizing(['operacion.creada', 'actividad.creada', 'operacion.correctivo_registrado'], $acciones);
        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.correctivo_registrado')->sole();
        $this->assertSame((int) $this->laura->id, (int) $evento->actor_id);
        $this->assertStringNotContainsString('baterías', $evento->valores);
        $this->assertSame('manual', json_decode($evento->valores, true)['origen_correctivo']);

        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Mantenimiento correctivo · Reporte manual', 'La UPS no conmuta a baterías durante los cortes de energía.', 'Correctivo · reporte manual',
                'Mantenimiento correctivo registrado', 'Sin ticket vinculado']);
        // Consulta de órdenes correctivas en el listado existente (filtro de origen).
        $this->actingAs($this->laura)->get(route('operaciones.index', ['origen' => 'correctivo']))->assertOk()->assertSee($orden->codigo);
        $this->actingAs($this->laura)->get(route('operaciones.index', ['origen' => 'preventivo']))->assertOk()->assertDontSee($orden->codigo);
        $this->actingAs($this->laura)->get(route('operaciones.index', ['origen' => 'general']))->assertOk()->assertDontSee($orden->codigo);
        $this->actingAs($this->laura)->get(route('operaciones.index', ['origen' => 'otro']))->assertSessionHasErrors('origen');
    }

    public function test_datos_de_control_y_formato_no_se_aceptan_del_formulario(): void
    {
        $this->registrar(null, ['reportado_por_id' => $this->diego->id, 'ticket_id' => 5, 'origen' => 'ticket', 'area_id' => $this->area->id, 'estado' => 'planificada'])
            ->assertSessionHasErrors(['reportado_por_id', 'ticket_id', 'origen', 'area_id', 'estado']);
        $this->registrar(null, ['falla_reportada' => 'corta', 'fecha_reporte' => '01/03/2027', 'fecha_limite' => '2027-02-28', 'prioridad' => 'urgentisima'])
            ->assertSessionHasErrors(['falla_reportada', 'fecha_reporte', 'fecha_limite', 'prioridad']);
        // Reporte futuro u orden que empieza antes del reporte.
        $this->registrar(null, ['fecha_reporte' => '2027-03-01T12:00'])->assertSessionHasErrors('fecha_reporte');
        $this->registrar(null, ['fecha_reporte' => '2027-03-01T08:30', 'fecha_inicio' => '2027-02-28'])->assertSessionHasErrors('fecha_inicio');
        $this->assertSame([0, 0], [Operacion::query()->count(), OrdenCorrectiva::query()->count()]);
    }

    public function test_rechaza_proceso_subarea_o_activo_incompatibles(): void
    {
        $sinArea = $this->proceso(['codigo' => 'SINAREA', 'area_id' => null]);
        $sinArea->usuarios()->attach($this->laura, ['activo' => true]);
        $inhabilitado = $this->activo($this->elec, $this->tipo, ['codigo' => 'GEN-09', 'subarea_id' => $this->patio->id, 'activo' => false]);
        $subareaAjena = $this->subarea($this->hidro, ['codigo' => 'POZO']);

        foreach ([
            [['activo_id' => $this->bomba->id], 'activo_id'],                                   // activo de otro proceso
            [['activo_id' => $this->ups->id, 'subarea_id' => $this->patio->id], 'activo_id'],   // activo de otra subárea
            [['activo_id' => '', 'subarea_id' => $subareaAjena->id], 'subarea_id'],            // subárea de otro proceso
            [['activo_id' => $inhabilitado->id], 'activo_id'],                                   // activo inhabilitado
            [['proceso_id' => $this->hidro->id, 'activo_id' => $this->bomba->id], 'proceso_id'], // proceso sin acceso asignado
            [['proceso_id' => $sinArea->id, 'activo_id' => ''], 'proceso_id'],                  // proceso sin área responsable
            [['proceso_id' => 999999, 'activo_id' => ''], 'proceso_id'],                         // proceso inexistente
        ] as [$cambios, $campo]) {
            $this->registrar(null, $cambios)->assertSessionHasErrors($campo);
        }
        $this->assertSame([0, 0, 0], [Operacion::query()->count(), Actividad::query()->count(), OrdenCorrectiva::query()->count()]);
    }

    public function test_usuarios_sin_permiso_no_registran_correctivos(): void
    {
        foreach ([$this->pedro, $this->ana] as $usuario) {
            $this->actingAs($usuario)->get(route('correctivos.create'))->assertForbidden();
            $this->registrar($usuario)->assertForbidden();
        }
        // Supervisor de otra área, aunque tenga acceso al proceso: no gestiona su área.
        $ajeno = User::factory()->rol('supervisor')->create();
        Area::factory()->create()->supervisores()->attach($ajeno);
        $this->elec->usuarios()->attach($ajeno, ['activo' => true]);
        $this->registrar($ajeno)->assertSessionHasErrors('area_id');
        // Supervisor desactivado: la sesión se invalida.
        $this->laura->forceFill(['activo' => false])->save();
        $this->registrar($this->laura)->assertRedirect();
        $this->assertSame(0, Operacion::query()->count());

        // El menú y el despacho aplican la misma autorización.
        $this->actingAs($this->pedro)->get(route('operaciones.index'))->assertDontSee('Registrar correctivo')->assertDontSee('Registrar falla (correctivo)');
        // El menú principal ya no incluye «Registrar correctivo»; el acceso se conserva en la bandeja de operaciones.
        $this->actingAs($this->diego)->get(route('operaciones.index'))->assertSee('Registrar falla (correctivo)');
        // B-30: el Administrador ya no registra correctivos (crea una orden M5); el supervisor válido del área sí.
        $this->actingAs($this->administrador)->get(route('correctivos.create'))->assertForbidden();
        $this->registrar($this->administrador, ['supervisor_id' => $this->diego->id])->assertForbidden();
        $this->assertSame(0, Operacion::query()->count());
        $this->registrar($this->diego, ['supervisor_id' => $this->diego->id])->assertSessionHasNoErrors();
        $this->assertSame($this->diego->id, (int) OrdenCorrectiva::query()->sole()->reportado_por_id);
    }

    public function test_supervisor_y_operador_sin_asignacion_valida_revierten_todo(): void
    {
        $supervisorSinProceso = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($supervisorSinProceso);
        $supervisorOtraArea = User::factory()->rol('supervisor')->create();
        Area::factory()->create()->supervisores()->attach($supervisorOtraArea);
        $this->elec->usuarios()->attach($supervisorOtraArea, ['activo' => true]);
        $operadorSinProceso = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $operadorOtraArea = User::factory()->rol('operador')->create();
        $this->elec->usuarios()->attach($operadorOtraArea, ['activo' => true]);
        $operadorInactivo = User::factory()->rol('operador')->create(['area_id' => $this->area->id, 'activo' => false]);
        $this->elec->usuarios()->attach($operadorInactivo, ['activo' => true]);

        foreach ([
            [['supervisor_id' => $supervisorSinProceso->id], 'supervisor_id'],
            [['supervisor_id' => $supervisorOtraArea->id], 'supervisor_id'],
            [['supervisor_id' => $this->pedro->id], 'supervisor_id'],
            [['ejecutor_id' => $operadorSinProceso->id], 'ejecutor_id'],
            [['ejecutor_id' => $operadorOtraArea->id], 'ejecutor_id'],
            [['ejecutor_id' => $operadorInactivo->id], 'ejecutor_id'],
            [['ejecutor_id' => $this->diego->id], 'ejecutor_id'],
        ] as [$cambios, $campo]) {
            $this->registrar(null, $cambios)->assertSessionHasErrors($campo);
        }
        // Ni orden huérfana ni actividad ni reporte: la transacción se revierte entera.
        $this->assertSame([0, 0, 0, 0], [Operacion::query()->count(), Actividad::query()->count(), OrdenCorrectiva::query()->count(),
            DB::table('eventos_auditoria')->count()]);
    }

    public function test_doble_envio_no_duplica_y_un_token_ajeno_se_rechaza(): void
    {
        $datos = $this->datos();
        $this->actingAs($this->laura)->post(route('correctivos.store'), $datos)->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('correctivos.store'), $datos)->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($mensaje) => str_contains($mensaje, 'no se creó un duplicado'));
        $this->actingAs($this->diego)->post(route('correctivos.store'), $datos)->assertSessionHasErrors('acceso');
        $this->assertSame([1, 1, 1], [Operacion::query()->count(), Actividad::query()->count(), OrdenCorrectiva::query()->count()]);
    }

    public function test_sigue_planificacion_y_autorizacion_de_m53_sin_atajos(): void
    {
        $this->registrar()->assertSessionHasNoErrors();
        $orden = Operacion::query()->sole();

        // Sin autorización no se inicia ni se registra la intervención.
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'planificada'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasErrors();
        $this->assertSame(EstadoOperacion::Planificada, $orden->fresh()->estado);
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasErrors('intervencion');

        // Solicitud y decisión por el aprobador designado (Laura, supervisora a cargo, no puede aprobar).
        $this->actingAs($this->laura)->post(route('operaciones.autorizaciones.store', $orden), ['tipo' => 'tecnica'])->assertSessionHasNoErrors();
        $solicitud = SolicitudAutorizacion::query()->sole();
        $this->actingAs($this->laura)->patch(route('operaciones.autorizaciones.decidir', [$orden, $solicitud]), ['decision' => 'aprobada'])->assertForbidden();
        $this->actingAs($this->administrador)->patch(route('operaciones.autorizaciones.decidir', [$orden, $solicitud]), ['decision' => 'aprobada'])->assertForbidden();
        $this->actingAs($this->diego)->patch(route('operaciones.autorizaciones.decidir', [$orden, $solicitud]), ['decision' => 'aprobada'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);

        // Cambiar el alcance tras autorizar deja la autorización desactualizada y bloquea el registro técnico.
        $orden->forceFill(['fecha_limite' => '2027-03-10'])->save();
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasErrors('intervencion');
        $this->assertSame(0, IntervencionMantenimiento::query()->count());
    }

    public function test_intervencion_correctiva_evidencia_correccion_y_recepcion_devuelta_luego_conforme(): void
    {
        $orden = $this->correctivoEnEjecucion();
        $actividad = $orden->actividades()->sole();
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.create', $orden))->assertOk()
            ->assertSee(['Correctivo · falla reportada el 01/03/2027 08:30', 'La UPS no conmuta a baterías', 'Falla detectada'])->assertDontSee('Inspección');

        // Tipo distinto de correctiva o sin falla detectada: rechazados.
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion(['tipo' => 'inspeccion']))->assertSessionHasErrors('tipo');
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion(['tipo' => 'preventiva']))->assertSessionHasErrors('tipo');
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion(['falla_detectada' => '']))->assertSessionHasErrors('falla_detectada');
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion(['activo_id' => $this->tablero->id]))->assertSessionHasErrors('activo_id');
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasNoErrors();
        $i = IntervencionMantenimiento::query()->sole();
        $this->assertSame(['correctiva', $this->ups->id, null, null, 'Relé de transferencia quemado.', null],
            [$i->tipo->value, (int) $i->activo_id, $i->plan_mantenimiento_id, $i->ocurrencia_mantenimiento_id, $i->falla_detectada, $i->indisponibilidad_minutos]);
        // Doble envío del registro: una intervención por orden.
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasErrors('intervencion');

        // Evidencia privada de la reparación (disco temporal aislado), con descarga autorizada.
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $actividad), ['archivo' => $this->pdf()])->assertSessionHasNoErrors();
        $evidencia = $actividad->evidencias()->sole();
        $this->assertFileExists(config('filesystems.disks.privado.root').'/'.$evidencia->ruta);
        $this->assertFileDoesNotExist(storage_path('app/private/'.$evidencia->ruta));
        $this->actingAs($this->pedro)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertOk();
        $this->actingAs($this->laura)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertOk();
        $this->actingAs($this->marta)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertForbidden();

        // Con la intervención registrada la orden no queda reparada: la actividad sigue pendiente y la recepción no se pide sola.
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        $this->completar($orden);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->sole();
        $this->assertSame([EstadoOperacion::EnRevision, EstadoRecepcion::Pendiente], [$orden->fresh()->estado, $recepcion->estado]);
        $this->actingAs($this->pedro)->put(route('operaciones.intervencion.update', $orden), $this->intervencion(['revision' => 1, 'motivo' => 'Corrección durante la revisión.']))
            ->assertSessionHasErrors('intervencion');

        // Devuelta: el diagnóstico evoluciona con una corrección trazable (motivo y revisión inmutable).
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'devuelta', 'motivo' => 'Falta confirmar la causa raíz.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);
        $this->actingAs($this->pedro)->put(route('operaciones.intervencion.update', $orden), $this->intervencion([
            'revision' => 1, 'motivo' => 'La termografía mostró la causa raíz del fallo.', 'falla_detectada' => 'Relé quemado por sobretensión en la acometida.']))
            ->assertSessionHasNoErrors();
        $revisiones = $i->revisiones()->orderBy('numero')->get();
        $this->assertSame(['Relé de transferencia quemado.', 'Relé quemado por sobretensión en la acometida.'], $revisiones->pluck('falla_detectada')->all());
        $this->assertSame(['falla_detectada'], $revisiones[1]->campos);
        $corregida = DB::table('eventos_auditoria')->where('accion', 'operacion.intervencion_corregida')->sole();
        $this->assertContains('falla_detectada', json_decode($corregida->campos, true));
        $this->assertStringNotContainsString('sobretensión', (string) $corregida->valores);

        // Segunda recepción conforme por el aprobador independiente.
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $segunda = RecepcionOrden::query()->where('numero', 2)->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $segunda]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecepcion::Conforme, $segunda->fresh()->estado);
        $this->assertTrue(app(RequisitosOrden::class)->conformidadVigente($orden->fresh()));
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))
            ->assertSee(['Falla detectada', 'Relé quemado por sobretensión en la acometida.', 'Campos corregidos: falla detectada']);

        // El cierre definitivo sigue bloqueado por M7/M10.
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors();
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
    }

    public function test_recepcion_exige_intervencion_correctiva_completa_y_coherente(): void
    {
        $orden = $this->correctivoEnEjecucion();
        $this->completar($orden);
        $recepcion = fn () => $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), []);
        $recepcion()->assertSessionHasErrors(['recepcion' => 'No se puede solicitar la recepción técnica. Requiere registrar la intervención técnica (falla detectada, diagnóstico, trabajo realizado, resultado y fechas reales): las órdenes de mantenimiento correctivo la exigen antes de la recepción.']);
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertSee('Es obligatoria en esta orden correctiva');

        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasNoErrors();
        $id = IntervencionMantenimiento::query()->value('id');
        foreach ([
            [['falla_detectada' => null], 'faltan: falla detectada.'],
            [['tipo' => 'inspeccion'], 'debe ser correctiva y no corresponder a un plan preventivo.'],
            [['tipo' => 'preventiva'], 'debe ser correctiva y no corresponder a un plan preventivo.'],
            [['activo_id' => $this->tablero->id], 'está asociada a otro activo'],
        ] as [$alteracion, $fragmento]) {
            DB::table('intervenciones_mantenimiento')->where('id', $id)->update($alteracion);
            $recepcion()->assertSessionHasErrors('recepcion');
            $this->assertStringContainsString($fragmento, session('errors')->first('recepcion'));
            DB::table('intervenciones_mantenimiento')->where('id', $id)->update(['falla_detectada' => 'Relé de transferencia quemado.', 'tipo' => 'correctiva', 'activo_id' => $this->ups->id]);
        }
        $this->assertSame(0, RecepcionOrden::query()->count());
        $recepcion()->assertSessionHasNoErrors();
    }

    public function test_correctiva_no_usa_intervencion_de_otra_orden_ni_elude_recepcion_por_cambio_directo_de_estado(): void
    {
        $primera = $this->correctivoEnEjecucion();
        $this->completar($primera);

        $segunda = $this->correctivoEnEjecucion(['titulo' => 'Segunda falla de la UPS']);
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $segunda), $this->intervencion())
            ->assertSessionHasNoErrors();
        $this->assertSame(1, IntervencionMantenimiento::query()->count());

        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $primera), [])
            ->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('Requiere registrar la intervención técnica', session('errors')->first('recepcion'));
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $primera), ['estado' => 'en_revision'])
            ->assertSessionHasErrors('estado');
        $this->assertStringContainsString('Requiere registrar la intervención técnica', session('errors')->first('estado'));
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $primera), ['estado' => 'finalizada'])
            ->assertSessionHasErrors('estado');
        $this->assertSame([EstadoOperacion::EnEjecucion, 0], [$primera->fresh()->estado, $primera->recepciones()->count()]);

        // Incluso si una integración futura dejara la orden en revisión sin recepción, el cierre revalida el
        // requisito en el servidor. La intervención de la segunda orden no satisface a la primera.
        $primera->forceFill(['estado' => EstadoOperacion::EnRevision])->save();
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $primera), ['estado' => 'finalizada'])
            ->assertSessionHasErrors('estado');
        $this->assertStringContainsString('intervención técnica', session('errors')->first('estado'));
        $this->assertSame(EstadoOperacion::EnRevision, $primera->fresh()->estado);
    }

    public function test_separacion_de_funciones_y_permisos_de_los_cuatro_roles(): void
    {
        $orden = $this->correctivoEnEjecucion();
        // Solo el Operador responsable registra la intervención.
        foreach ([$this->administrador, $this->ana, $this->laura, $this->diego, $this->marta] as $usuario) {
            $this->actingAs($usuario)->get(route('operaciones.intervencion.create', $orden))->assertForbidden();
            $this->actingAs($usuario)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertForbidden();
        }
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasNoErrors();
        $this->completar($orden);
        // El operador no solicita la recepción; la supervisora a cargo sí.
        $this->actingAs($this->pedro)->post(route('operaciones.recepciones.store', $orden), [])->assertForbidden();
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->sole();

        // Ni quien solicitó, ni quien ejecutó, ni el Administrador, ni el Auditor deciden la conformidad.
        foreach ([$this->laura, $this->pedro, $this->administrador, $this->ana] as $usuario) {
            $this->actingAs($usuario)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertForbidden();
        }
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();

        // Consulta: quien ve la orden ve el correctivo; un operador ajeno no.
        foreach ([$this->administrador, $this->ana, $this->laura, $this->diego, $this->pedro] as $usuario) {
            $this->actingAs($usuario)->get(route('operaciones.show', $orden))->assertOk()->assertSee('La UPS no conmuta a baterías');
        }
        $this->actingAs($this->marta)->get(route('operaciones.show', $orden))->assertForbidden();
        $this->actingAs($this->marta)->get(route('operaciones.index', ['origen' => 'correctivo']))->assertOk()->assertDontSee($orden->codigo);
    }

    public function test_historial_del_activo_distingue_preventivo_y_correctivo(): void
    {
        // Preventivo programado del mismo activo (M6.1/M6.2).
        $plantilla = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses']);
        $this->regla($plantilla, NivelAplicacion::Proceso, $this->elec);
        $this->actingAs($this->laura)->post(route('planes.store'), [
            'codigo' => 'PM-UPS-01', 'nombre' => 'Inspección de la UPS', 'activo' => '1', 'proceso_id' => $this->elec->id,
            'activo_id' => $this->ups->id, 'catalogo_actividad_id' => $plantilla->id, 'responsable_id' => $this->laura->id,
            'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'fecha_inicio' => '2027-03-04',
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'media', 'plazo_dias' => '2',
        ])->assertSessionHasNoErrors();
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $preventiva = Operacion::query()->sole();

        $correctiva = $this->correctivoEnEjecucion();
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $correctiva), $this->intervencion())->assertSessionHasNoErrors();
        // B-26: los minutos manuales ya no se aceptan; se simulan 90 minutos legados de un registro anterior.
        DB::table('intervenciones_mantenimiento')->where('operacion_id', $correctiva->id)->update(['indisponibilidad_minutos' => 90]);
        $this->completar($correctiva);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $correctiva), [])->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->get(route('activos.show', $this->ups))->assertOk()
            ->assertSee([$preventiva->codigo, 'Preventivo programado', 'PM-UPS-01', $correctiva->codigo, 'Correctivo · reporte manual',
                'Falla reportada:', 'La UPS no conmuta a baterías', 'Falla detectada:', 'Relé de transferencia quemado.', 'Correctiva · Resuelta',
                'Recepción n.º 1: Pendiente', 'Laura Gómez', 'Pedro Ruiz', 'Indisponibilidad registrada: 90 min (dato legado, no se suma a los períodos)']);
        // El tablero no hereda el correctivo de la UPS.
        $this->actingAs($this->laura)->get(route('activos.show', $this->tablero))->assertOk()->assertDontSee($correctiva->codigo);
        // Un operador ajeno no ve las órdenes en el historial aunque consulte el activo.
        $this->actingAs($this->marta)->get(route('activos.show', $this->ups))->assertOk()->assertDontSee($correctiva->codigo);
    }

    public function test_correctivo_sin_activo_individual_conserva_el_alcance_sin_inventar_activos(): void
    {
        $orden = $this->correctivoEnEjecucion(['activo_id' => '', 'subarea_id' => $this->sala->id, 'titulo' => 'Iluminación de la sala']);
        $this->assertSame([null, $this->sala->id], [$orden->activo_id, (int) $orden->subarea_id]);
        $ajeno = $this->activo($this->elec, $this->tipo, ['codigo' => 'GEN-01', 'subarea_id' => $this->patio->id]);

        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion(['activo_id' => $ajeno->id]))->assertSessionHasErrors('activo_id');
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $this->intervencion())->assertSessionHasNoErrors();
        $this->assertNull(IntervencionMantenimiento::query()->sole()->activo_id);
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertSee('Sin activo individual');

        $this->completar($orden);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        foreach ([$this->tablero, $this->ups, $ajeno] as $equipo) {
            $this->actingAs($this->laura)->get(route('activos.show', $equipo))->assertOk()->assertDontSee($orden->codigo);
        }
    }

    public function test_despacho_precarga_el_contexto_y_ordenes_generales_conservan_su_flujo(): void
    {
        // Despacho F1.4: la acción solo se ofrece a quien puede crear órdenes; el contexto se revalida.
        $this->actingAs($this->laura);
        $this->post(route('despacho.seleccionar'), ['paso' => 'proceso', 'proceso_id' => $this->elec->id]);
        $this->post(route('despacho.seleccionar'), ['paso' => 'subarea', 'subarea_id' => $this->sala->id]);
        $this->post(route('despacho.seleccionar'), ['paso' => 'activo', 'activo_id' => $this->ups->id]);
        $this->post(route('despacho.seleccionar'), ['paso' => 'actividad', 'seleccion' => 'descripcion', 'descripcion' => 'La UPS emite alarma continua']);
        $this->get(route('despacho', ['paso' => 'accion']))->assertOk()
            ->assertSee(['Registrar mantenimiento correctivo', route('correctivos.create', ['desde' => 'despacho'])], false);
        $formulario = $this->get(route('correctivos.create', ['desde' => 'despacho']))->assertOk()->assertSee('Contexto precargado');
        $this->assertMatchesRegularExpression('#<option value="'.$this->ups->id.'"[^>]*selected#', $formulario->getContent());
        $this->assertStringContainsString('La UPS emite alarma continua', $formulario->getContent());
        $this->assertSame(0, Operacion::query()->count());

        // Orden general de M5 (sin plan ni reporte): sin intervención obligatoria; admite inspección sin falla detectada.
        $general = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id, 'subarea_id' => $this->sala->id]);
        Actividad::factory()->en($general, $this->pedro)->create();
        $this->autorizarAlcanceVigente($general);
        $general->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->travelTo(CarbonImmutable::create(2027, 3, 2, 12, 0, 0, Operacion::ZONA));
        $this->assertSame(['actividades', 'tareas', 'evidencias', 'autorizacion'],
            collect(app(RequisitosOrden::class)->ejecucion($general->fresh()))->pluck('clave')->all());
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $general), $this->intervencion(['tipo' => 'inspeccion', 'falla_detectada' => '']))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('operaciones.show', $general))->assertDontSee('Mantenimiento correctivo ·');
    }
}
