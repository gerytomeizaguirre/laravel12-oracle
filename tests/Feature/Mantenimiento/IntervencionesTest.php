<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\NivelAplicacion;
use App\Enums\TipoIntervencion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\Evidencia;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\RevisionIntervencion;
use App\Models\Subarea;
use App\Models\TipoActivo;
use App\Models\User;
use App\Queries\Operaciones\RequisitosOrden;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * M6.3: intervenciones técnicas sobre órdenes M5 e historial técnico de cada activo.
 * Fechas fijadas con travelTo; la orden preventiva se genera con el programador de M6.2.
 */
class IntervencionesTest extends TestCase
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

    private Subarea $sala;

    private Activo $tablero;

    private Activo $ups;

    private PlanMantenimiento $plan;

    private Operacion $preventiva;

    protected function setUp(): void
    {
        parent::setUp();
        $hoy = CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA);
        $this->travelTo($hoy);

        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->sala = $this->subarea($this->elec, ['codigo' => 'SALA', 'nombre' => 'Sala eléctrica']);
        $tipo = $this->tipo([$this->elec]);
        $this->tablero = $this->activo($this->elec, $tipo, ['codigo' => 'TAB-01', 'nombre' => 'Tablero principal', 'subarea_id' => $this->sala->id]);
        $this->ups = $this->activo($this->elec, $tipo, ['codigo' => 'UPS-01', 'nombre' => 'UPS de sala', 'subarea_id' => $this->sala->id]);

        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->diego->id]);
        // Diego es el aprobador técnico designado del área (M5.3/M5.4).
        $this->area->aprobadores()->attach($this->diego->id, ['activo' => true, 'designado_por_id' => $this->administrador->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->diego, $this->pedro, $this->marta, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }

        $plantilla = $this->plantilla('INSP', ['periodicidad' => 'tiempo', 'tiempo_intervalo' => 1, 'tiempo_unidad' => 'meses']);
        $this->regla($plantilla, NivelAplicacion::Proceso, $this->elec);
        $this->actingAs($this->laura)->post(route('planes.store'), [
            'codigo' => 'PM-TAB-01', 'nombre' => 'Inspección del tablero', 'activo' => '1', 'proceso_id' => $this->elec->id,
            'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $plantilla->id, 'responsable_id' => $this->laura->id,
            'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'fecha_inicio' => $hoy->addDays(3)->toDateString(),
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '2',
        ])->assertSessionHasNoErrors();
        $this->plan = PlanMantenimiento::query()->sole();
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $this->preventiva = Operacion::query()->sole();

        // El trabajo se registra después de realizarse (no se admiten fechas futuras).
        $this->travelTo($hoy->addDays(4)->setTime(12, 0));
    }

    private function enEjecucion(Operacion $orden): Operacion
    {
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();

        return $orden->fresh();
    }

    /** Orden manual (sin plan) del alcance de la subárea, sin activo, con una actividad de Pedro. */
    private function correctiva(): Operacion
    {
        $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id, 'subarea_id' => $this->sala->id]);
        Actividad::factory()->en($orden, $this->pedro)->create();

        return $this->enEjecucion($orden);
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'tipo' => 'preventiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id,
            'inicio_real' => '2027-03-04T08:00', 'fin_real' => '2027-03-04T10:30',
            'diagnostico' => 'Conexiones flojas en la barra principal.', 'trabajo_realizado' => 'Reapriete de bornes y termografía posterior.',
            'observaciones' => '', 'recomendaciones' => 'Revisar el par de apriete en el próximo ciclo.',
        ];
    }

    private function registrar(User $actor, Operacion $orden, array $cambios = [])
    {
        return $this->actingAs($actor)->post(route('operaciones.intervencion.store', $orden), $this->datos($cambios));
    }

    private function corregir(User $actor, Operacion $orden, array $cambios)
    {
        $intervencion = $orden->intervencion()->first();

        return $this->actingAs($actor)->put(route('operaciones.intervencion.update', $orden), $this->datos($cambios + [
            'revision' => $intervencion->revision, 'motivo' => 'Corrección del registro tras revisar la termografía.']));
    }

    public function test_registro_valido_de_intervencion_preventiva_con_origen_fijado_por_el_servidor(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.create', $orden))->assertOk()
            ->assertSee(['Plan preventivo PM-TAB-01', 'TAB-01 · Tablero principal', 'Preventiva (plan)']);
        $this->registrar($this->pedro, $orden, ['plan_mantenimiento_id' => 999, 'ocurrencia_mantenimiento_id' => 999])
            ->assertRedirect(route('operaciones.show', $orden).'#intervencion')->assertSessionHasNoErrors();

        $i = IntervencionMantenimiento::query()->sole();
        $ocurrencia = $this->plan->ocurrencias()->sole();
        $this->assertSame([$orden->id, $this->tablero->id, $ocurrencia->id, $this->plan->id, $this->pedro->id, $this->pedro->id, 1, null],
            [(int) $i->operacion_id, (int) $i->activo_id, (int) $i->ocurrencia_mantenimiento_id, (int) $i->plan_mantenimiento_id,
                (int) $i->ejecutor_id, (int) $i->registrada_por_id, $i->revision, $i->indisponibilidad_minutos]);
        $this->assertSame(TipoIntervencion::Preventiva, $i->tipo);
        // Instantes en UTC (Tegucigalpa es UTC−6) y sin segundos de la hora actual.
        $this->assertSame(['2027-03-04 14:00:00', '2027-03-04 16:30:00'], [$i->getRawOriginal('inicio_real'), $i->getRawOriginal('fin_real')]);
        $this->assertSame([null, 150], [$i->observaciones, $i->duracionMinutos()]);
        $this->assertSame(1, RevisionIntervencion::query()->where('numero', 1)->whereNull('motivo')->where('autor_id', $this->pedro->id)->count());

        // No duplica actividades, tareas ni evidencias; tampoco cambia estados de la orden o del activo.
        $this->assertSame([1, 0, 0], [Actividad::query()->count(), DB::table('tareas')->count(), Evidencia::query()->count()]);
        $this->assertSame([EstadoOperacion::EnEjecucion, 'operativo'], [$orden->fresh()->estado, $this->tablero->fresh()->estado_tecnico->value]);

        // Bitácora sin textos libres.
        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.intervencion_registrada')->sole();
        $this->assertSame([$orden->id, $this->pedro->id], [(int) $evento->entidad_id, (int) $evento->actor_id]);
        $this->assertStringNotContainsString('barra principal', $evento->valores.$evento->campos);
        $this->assertSame('preventiva', json_decode($evento->valores, true)['tipo_intervencion']['despues']);

        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Intervención técnica', 'Conexiones flojas en la barra principal.', 'Resuelta', 'Sin período vinculado'])
            ->assertSee('Intervención técnica registrada')->assertDontSee('Corregir intervención');
        $this->actingAs($this->pedro)->get(route('operaciones.show', $orden))->assertSee('Corregir intervención');
    }

    public function test_intervencion_sin_plan_en_orden_de_alcance_identifica_un_activo_del_alcance(): void
    {
        $orden = $this->correctiva();
        // Sin plan no hay intervención preventiva; un activo ajeno al alcance se rechaza.
        $this->registrar($this->pedro, $orden, ['tipo' => 'preventiva'])->assertSessionHasErrors('tipo');
        $otraSubarea = $this->subarea($this->elec, ['codigo' => 'PATIO']);
        $ajeno = $this->activo($this->elec, $this->tablero->tipo, ['codigo' => 'GEN-01', 'subarea_id' => $otraSubarea->id]);
        $otroProceso = $this->proceso(['codigo' => 'HIDR']);
        $foraneo = $this->activo($otroProceso, $this->tipo([$otroProceso]), ['codigo' => 'BOM-01']);
        foreach ([$ajeno, $foraneo] as $activo) {
            $this->registrar($this->pedro, $orden, ['tipo' => 'correctiva', 'activo_id' => $activo->id])->assertSessionHasErrors('activo_id');
        }
        $this->ups->forceFill(['activo' => false])->save();
        $this->registrar($this->pedro, $orden, ['tipo' => 'correctiva', 'activo_id' => $this->ups->id])->assertSessionHasErrors('activo_id');
        $this->ups->forceFill(['activo' => true])->save();

        $this->registrar($this->pedro, $orden, ['tipo' => 'correctiva', 'activo_id' => $this->ups->id])->assertSessionHasNoErrors();
        $i = $orden->intervencion()->sole();
        $this->assertSame([$this->ups->id, null, null], [(int) $i->activo_id, $i->ocurrencia_mantenimiento_id, $i->plan_mantenimiento_id]);

        // Una orden sin activo también admite registrar la intervención sin activo individual.
        $otra = $this->correctiva();
        $this->registrar($this->pedro, $otra, ['tipo' => 'inspeccion'])->assertSessionHasNoErrors();
        $this->assertNull($otra->intervencion()->sole()->activo_id);
    }

    public function test_rechaza_asociaciones_inconsistentes_y_duplicados(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        // Orden de otro activo, tipo distinto al origen, ejecutor sin actividad, fechas incoherentes o futuras.
        $this->registrar($this->pedro, $orden, ['activo_id' => $this->ups->id])->assertSessionHasErrors('activo_id');
        $this->registrar($this->pedro, $orden, ['tipo' => 'correctiva'])->assertSessionHasErrors('tipo');
        $this->registrar($this->pedro, $orden, ['ejecutor_id' => $this->marta->id])->assertSessionHasErrors('ejecutor_id');
        $this->registrar($this->pedro, $orden, ['fin_real' => '2027-03-04T07:00'])->assertSessionHasErrors('fin_real');
        $this->registrar($this->pedro, $orden, ['fin_real' => '2027-03-05T18:00'])->assertSessionHasErrors('fin_real');
        $this->registrar($this->pedro, $orden, ['diagnostico' => 'corto', 'inicio_real' => '04/03/2027', 'indisponibilidad_minutos' => '-5', 'revision' => '1'])
            ->assertSessionHasErrors(['diagnostico', 'inicio_real', 'indisponibilidad_minutos', 'revision']);
        $this->assertSame(0, IntervencionMantenimiento::query()->count());

        // Un reenvío no crea un segundo registro técnico.
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $this->registrar($this->pedro, $orden)->assertSessionHasErrors('intervencion');
        $this->assertSame([1, 1], [IntervencionMantenimiento::query()->count(), RevisionIntervencion::query()->count()]);
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.create', $orden))->assertRedirect(route('operaciones.intervencion.edit', $orden));
    }

    public function test_correcciones_con_motivo_conservan_cada_version_y_detectan_ediciones_concurrentes(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.edit', $orden))->assertOk()
            ->assertSee(['Motivo de la corrección', 'Conexiones flojas en la barra principal.', '2027-03-04T08:00']);

        $this->corregir($this->pedro, $orden, [])->assertSessionHasErrors('intervencion');
        $this->actingAs($this->pedro)->put(route('operaciones.intervencion.update', $orden), $this->datos(['revision' => 1, 'motivo' => '', 'resultado' => 'parcial']))
            ->assertSessionHasErrors('motivo');
        $this->corregir($this->pedro, $orden, ['resultado' => 'parcial', 'diagnostico' => 'Bornes flojos y un conector con sobrecalentamiento.'])->assertSessionHasNoErrors();

        $i = $orden->intervencion()->sole();
        $this->assertSame([2, 'parcial', $this->pedro->id, $this->pedro->id], [$i->revision, $i->resultado->value, (int) $i->registrada_por_id, (int) $i->actualizada_por_id]);
        $revisiones = $i->revisiones()->orderBy('numero')->get();
        $this->assertSame(['Conexiones flojas en la barra principal.', 'Bornes flojos y un conector con sobrecalentamiento.'], $revisiones->pluck('diagnostico')->all());
        $this->assertSame(['resultado', 'diagnostico'], $revisiones[1]->campos);
        $this->assertSame('Corrección del registro tras revisar la termografía.', $revisiones[1]->motivo);

        // Quien editaba la revisión 1 no pisa la 2.
        $this->actingAs($this->pedro)->put(route('operaciones.intervencion.update', $orden), $this->datos(['revision' => 1, 'motivo' => 'Edición sobre una versión anterior.', 'resultado' => 'sin_resolver']))
            ->assertSessionHasErrors('intervencion');
        $this->assertSame(2, $i->fresh()->revision);

        // Las revisiones son inmutables; la bitácora registra la corrección sin textos.
        $this->assertThrows(fn () => $revisiones[0]->forceFill(['diagnostico' => 'alterado'])->save(), LogicException::class);
        $this->assertThrows(fn () => $revisiones[0]->delete(), LogicException::class);
        $evento = DB::table('eventos_auditoria')->where('accion', 'operacion.intervencion_corregida')->sole();
        $valores = json_decode($evento->valores, true);
        $this->assertSame([['antes' => 1, 'despues' => 2], ['antes' => 'resuelta', 'despues' => 'parcial']], [$valores['intervencion_revision'], $valores['resultado_intervencion']]);
        $this->assertStringNotContainsString('termografía', $evento->valores);
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))
            ->assertSee(['Historial de correcciones', 'Campos corregidos: resultado, diagnóstico', 'Intervención técnica corregida']);
    }

    public function test_respeta_autorizacion_recepcion_y_trabajos_terminados(): void
    {
        // Antes de ejecutar (borrador) no hay registro; sin autorización vigente tampoco.
        $this->registrar($this->pedro, $this->preventiva)->assertSessionHasErrors('intervencion');
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.create', $this->preventiva))->assertForbidden();
        // Autorizada y luego con el alcance modificado: la autorización queda desactualizada.
        $orden = $this->enEjecucion($this->preventiva);
        $orden->forceFill(['fecha_limite' => '2027-03-20'])->save();
        $this->registrar($this->pedro, $orden)->assertSessionHasErrors('intervencion');
        $this->assertSame(0, IntervencionMantenimiento::query()->count());

        $this->autorizarAlcanceVigente($orden);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $requisitos = app(RequisitosOrden::class);
        $huella = $requisitos->huellaEjecucion($orden);
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);

        // Recepción: en revisión la intervención queda bloqueada.
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
        $this->corregir($this->pedro, $orden, ['resultado' => 'parcial'])->assertSessionHasErrors('intervencion');
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.edit', $orden))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('operaciones.show', $orden))->assertDontSee('Corregir intervención');

        // Devuelta: vuelve a ejecución y se corrige; la huella cambia y exige una nueva recepción.
        $recepcion = RecepcionOrden::query()->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'devuelta', 'motivo' => 'Falta el detalle del conector.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);
        $antes = $requisitos->huellaEjecucion($orden->fresh());
        $this->corregir($this->pedro, $orden, ['diagnostico' => 'Bornes flojos; conector C3 con sobrecalentamiento.'])->assertSessionHasNoErrors();
        $this->assertNotSame($antes, $requisitos->huellaEjecucion($orden->fresh()));
        $this->assertNotSame($huella, $antes);

        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $segunda = RecepcionOrden::query()->where('numero', 2)->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $segunda]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecepcion::Conforme, $segunda->fresh()->estado);
        $this->assertTrue($requisitos->conformidadVigente($orden->fresh()));

        // Trabajo terminado: ni finalizada ni cancelada admiten cambios.
        foreach ([EstadoOperacion::Finalizada, EstadoOperacion::Cancelada] as $estado) {
            $orden->forceFill(['estado' => $estado])->save();
            $this->corregir($this->pedro, $orden, ['resultado' => 'sin_resolver'])->assertSessionHasErrors('intervencion');
        }
        $this->assertSame(2, $orden->intervencion()->sole()->revision);
    }

    public function test_separacion_de_funciones_quien_registra_no_certifica(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        // La actividad pasa a Marta y Pedro es promovido a supervisor y aprobador del área.
        $orden->actividades()->update(['responsable_id' => $this->marta->id, 'estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->pedro->forceFill(['rol' => 'supervisor'])->save();
        $this->area->supervisores()->attach($this->pedro->id);
        $this->area->aprobadores()->attach($this->pedro->id, ['activo' => true, 'designado_por_id' => $this->administrador->id]);
        $this->autorizarAlcanceVigente($orden);

        // La intervención deja de ser válida: su responsable ya no lo es de una actividad vigente.
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])
            ->assertSessionHasErrors(['recepcion' => 'No se puede solicitar la recepción técnica. Requiere corregir la intervención técnica: su responsable de ejecución ya no es responsable de una actividad vigente.']);
        $this->corregir($this->marta, $orden, ['ejecutor_id' => $this->marta->id])->assertSessionHasNoErrors();
        $this->autorizarAlcanceVigente($orden);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();

        // Pedro registró la intervención: aunque ya no sea responsable de actividad y sea aprobador, no la certifica.
        $this->assertFalse($this->pedro->fresh()->can('revisarRecepcion', $orden->fresh()));
        $recepcion = RecepcionOrden::query()->sole();
        $this->actingAs($this->pedro->fresh())->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertForbidden();
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->fresh()->estado);
    }

    public static function identidadesIncompatiblesDeIntervencion(): array
    {
        return [
            'ejecutor actual' => ['intervenciones_mantenimiento', 'ejecutor_id'],
            'registrador' => ['intervenciones_mantenimiento', 'registrada_por_id'],
            'actualizador' => ['intervenciones_mantenimiento', 'actualizada_por_id'],
            'autor de revisión histórica' => ['revisiones_intervencion', 'autor_id'],
            'ejecutor de revisión histórica' => ['revisiones_intervencion', 'ejecutor_id'],
        ];
    }

    #[DataProvider('identidadesIncompatiblesDeIntervencion')]
    public function test_participante_de_intervencion_no_declara_conforme_aunque_sea_revisor_designado(string $tabla, string $campo): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->sole();
        $this->assertTrue($this->diego->can('revisarRecepcion', $orden->fresh()));

        $intervencion = $orden->intervencion()->sole();
        $id = $tabla === 'revisiones_intervencion' ? $intervencion->revisiones()->sole()->id : $intervencion->id;
        $anterior = DB::table($tabla)->where('id', $id)->value($campo);
        // Fixture aislado: representa a una persona que participó antes de obtener su designación de revisor.
        DB::table($tabla)->where('id', $id)->update([$campo => $this->diego->id]);

        $this->assertFalse($this->diego->can('revisarRecepcion', $orden->fresh()));
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), [
            'decision' => 'conforme', 'declara_sin_incidencias' => '1',
        ])->assertForbidden();
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);

        DB::table($tabla)->where('id', $id)->update([$campo => $anterior]);
        $this->assertTrue($this->diego->can('revisarRecepcion', $orden->fresh()));
    }

    public function test_orden_preventiva_sin_intervencion_no_solicita_recepcion(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $mensaje = 'No se puede solicitar la recepción técnica. Requiere registrar la intervención técnica (diagnóstico, trabajo realizado, resultado y fechas reales): las órdenes generadas por un plan preventivo la exigen antes de la recepción.';

        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertSee(['Intervención técnica registrada', 'Es obligatoria en esta orden preventiva']);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors(['recepcion' => $mensaje]);
        // También por la transición de estado (CambiarEstadoOperacion delega en SolicitarRecepcion).
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_revision'])->assertSessionHasErrors();
        $this->assertSame([EstadoOperacion::EnEjecucion, 0], [$orden->fresh()->estado, RecepcionOrden::query()->count()]);

        // Con la intervención válida y los demás requisitos cumplidos, la recepción procede.
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $requisito = collect(app(RequisitosOrden::class)->ejecucion($orden->fresh()))->firstWhere('clave', 'intervencion');
        $this->assertTrue($requisito->cumplido());
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
    }

    public function test_intervencion_alterada_a_otro_activo_o_incompleta_bloquea_la_recepcion(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $intervencion = IntervencionMantenimiento::query()->sole();
        $recepcion = fn () => $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), []);

        // Un cambio fuera de la aplicación (otro activo, datos vacíos, tipo u ocurrencia ajenos) no elude el control.
        foreach ([
            [['activo_id' => $this->ups->id], 'está asociada a otro activo y debe ser la del activo de la orden.'],
            [['diagnostico' => '  '], 'faltan: diagnóstico.'],
            [['tipo' => 'correctiva'], 'no corresponde a la ocurrencia preventiva de esta orden.'],
            [['ocurrencia_mantenimiento_id' => null], 'no corresponde a la ocurrencia preventiva de esta orden.'],
        ] as [$alteracion, $fragmento]) {
            DB::table('intervenciones_mantenimiento')->where('id', $intervencion->id)->update($alteracion);
            $recepcion()->assertSessionHasErrors('recepcion');
            $this->assertStringContainsString($fragmento, session('errors')->first('recepcion'));
            DB::table('intervenciones_mantenimiento')->where('id', $intervencion->id)->update([
                'activo_id' => $this->tablero->id, 'diagnostico' => 'Conexiones flojas en la barra principal.', 'tipo' => 'preventiva',
                'ocurrencia_mantenimiento_id' => $this->plan->ocurrencias()->sole()->id]);
        }
        $this->assertSame([EstadoOperacion::EnEjecucion, 0], [$orden->fresh()->estado, RecepcionOrden::query()->count()]);
        $recepcion()->assertSessionHasNoErrors();
    }

    public function test_orden_preventiva_sin_activo_registra_intervencion_del_alcance_y_alcanza_conforme(): void
    {
        // Plan de subárea, sin activo individual (M6.2): la orden generada no tiene activo.
        $this->actingAs($this->laura)->post(route('planes.store'), [
            'codigo' => 'PM-SALA-01', 'nombre' => 'Revisión de la sala eléctrica', 'activo' => '1', 'proceso_id' => $this->elec->id,
            'subarea_id' => $this->sala->id, 'catalogo_actividad_id' => $this->plan->catalogo_actividad_id, 'responsable_id' => $this->laura->id,
            'periodicidad' => 'tiempo', 'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'fecha_inicio' => '2027-03-06',
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'media', 'plazo_dias' => '2',
        ])->assertSessionHasNoErrors();
        $plan = PlanMantenimiento::query()->where('codigo', 'PM-SALA-01')->sole();
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $orden = Operacion::query()->whereKey($plan->ocurrencias()->sole()->operacion_id)->sole();
        $this->assertSame([null, $this->elec->id, $this->sala->id], [$orden->activo_id, (int) $orden->proceso_id, (int) $orden->subarea_id]);

        $orden = $this->enEjecucion($orden);
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        // La obligación se mantiene también sin activo.
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        // Un activo de otra subárea no se acepta; ninguno sí: la intervención queda ligada a la orden y su alcance.
        $otra = $this->subarea($this->elec, ['codigo' => 'PATIO', 'nombre' => 'Patio']);
        $ajeno = $this->activo($this->elec, TipoActivo::query()->findOrFail($this->tablero->tipo_activo_id), ['codigo' => 'GEN-09', 'nombre' => 'Generador de patio', 'subarea_id' => $otra->id]);
        $this->registrar($this->pedro, $orden, ['activo_id' => $ajeno->id])->assertSessionHasErrors('activo_id');
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $intervencion = $orden->intervencion()->sole();
        $this->assertSame([null, 'preventiva', (int) $plan->id], [$intervencion->activo_id, $intervencion->tipo->value, (int) $intervencion->plan_mantenimiento_id]);
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertSee('Sin activo individual');

        // Manipulada en la base hacia un activo fuera del alcance: la recepción se bloquea.
        DB::table('intervenciones_mantenimiento')->where('id', $intervencion->id)->update(['activo_id' => $ajeno->id]);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString('no pertenece al proceso y la subárea de la orden', session('errors')->first('recepcion'));
        DB::table('intervenciones_mantenimiento')->where('id', $intervencion->id)->update(['activo_id' => null]);

        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->fresh()->estado);

        // No aparece en el historial de ningún activo, ni siquiera de los de su subárea.
        foreach ([$this->tablero, $this->ups] as $equipo) {
            $this->actingAs($this->laura)->get(route('activos.show', $equipo))->assertOk()->assertDontSee($orden->codigo);
        }
        // Sigue siendo una intervención por orden.
        $this->registrar($this->pedro, $orden)->assertSessionHasErrors();
        $this->assertSame(1, IntervencionMantenimiento::query()->where('operacion_id', $orden->id)->count());
    }

    public function test_orden_general_m5_sin_intervencion_conserva_su_flujo(): void
    {
        $orden = $this->correctiva();
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $claves = collect(app(RequisitosOrden::class)->ejecucion($orden->fresh()))->pluck('clave')->all();
        $this->assertSame(['actividades', 'tareas', 'evidencias', 'autorizacion'], $claves);
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertDontSee('Es obligatoria en esta orden preventiva');
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
        $this->assertSame(0, IntervencionMantenimiento::query()->count());
    }

    public function test_permisos_de_los_cuatro_roles(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        // Administrador, Auditor, supervisor a cargo (Laura), aprobador (Diego) y operador sin actividad no registran: solo el Operador responsable.
        foreach ([$this->administrador, $this->ana, $this->laura, $this->diego, $this->marta] as $usuario) {
            $this->actingAs($usuario)->get(route('operaciones.intervencion.create', $orden))->assertForbidden();
            $this->registrar($usuario, $orden)->assertForbidden();
        }
        // Un operador responsable desactivado o sin acceso al proceso tampoco.
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => false]);
        $this->registrar($this->pedro, $orden)->assertForbidden();
        $this->elec->usuarios()->updateExistingPivot($this->pedro->id, ['activo' => true]);
        $this->assertSame(0, IntervencionMantenimiento::query()->count());

        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        // Consulta: quien ve la orden ve la intervención; un operador ajeno no.
        foreach ([$this->administrador, $this->ana, $this->laura, $this->pedro] as $usuario) {
            $this->actingAs($usuario)->get(route('operaciones.show', $orden))->assertOk()->assertSee('Conexiones flojas en la barra principal.');
        }
        $this->actingAs($this->marta)->get(route('operaciones.show', $orden))->assertForbidden();
        $this->actingAs($this->administrador)->get(route('operaciones.show', $orden))->assertDontSee('Corregir intervención');
        $this->actingAs($this->ana)->get(route('operaciones.show', $orden))->assertDontSee('Corregir intervención');
    }

    public function test_historial_individual_por_activo_con_alcance_y_evidencias_privadas(): void
    {
        Storage::fake(Evidencia::DISCO);
        $orden = $this->enEjecucion($this->preventiva);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $actividad = $orden->actividades()->sole();
        Storage::disk(Evidencia::DISCO)->put('evidencias/termo.jpg', 'contenido');
        $evidencia = $actividad->evidencias()->forceCreate(['user_id' => $this->pedro->id, 'nombre_original' => 'termografia.jpg',
            'ruta' => 'evidencias/termo.jpg', 'mime' => 'image/jpeg', 'tamano' => 9, 'created_at' => now()]);
        $correctiva = $this->correctiva();
        $this->registrar($this->pedro, $correctiva, ['tipo' => 'correctiva', 'activo_id' => $this->ups->id, 'diagnostico' => 'Batería con baja autonomía.'])
            ->assertSessionHasNoErrors();
        $anterior = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Finalizada)
            ->create(['proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id, 'codigo' => 'OP-ANT-1']);

        // Tablero: su orden preventiva (pendiente, con intervención y evidencia) y la finalizada; no la de la UPS.
        $this->actingAs($this->laura)->get(route('activos.show', $this->tablero))->assertOk()
            ->assertSee(['Historial de mantenimiento', 'PM-TAB-01', $orden->codigo, 'OP-ANT-1', 'Preventiva (plan) · Resuelta', 'Conexiones flojas',
                'termografia.jpg', route('actividades.evidencias.show', [$actividad, $evidencia]), 'Recepción sin solicitar', 'Sin intervención técnica registrada.'])
            ->assertDontSee(['Batería con baja autonomía.', $correctiva->codigo]);
        // UPS: la orden de alcance aparece porque su intervención identifica el activo.
        $this->actingAs($this->laura)->get(route('activos.show', $this->ups))->assertOk()
            ->assertSee([$correctiva->codigo, 'Correctiva · Resuelta', 'Batería con baja autonomía.', 'Orden del alcance; la intervención identifica este activo'])
            ->assertDontSee($orden->codigo);

        // Marta ve el activo (proceso asignado), pero no órdenes ni evidencias ajenas.
        $this->actingAs($this->marta)->get(route('activos.show', $this->tablero))->assertOk()
            ->assertSee('No hay órdenes en curso de este activo en tu alcance.')->assertDontSee([$orden->codigo, 'termografia.jpg', 'Conexiones flojas']);
        $this->actingAs($this->marta)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertOk();
        // Auditor asignado consulta; un auditor sin el proceso no ve el activo.
        $this->actingAs($this->ana)->get(route('activos.show', $this->tablero))->assertOk()->assertSee(['Conexiones flojas', 'termografia.jpg']);
        // Versión reducida: el Auditor consulta todas las infraestructuras y sus activos (docs/SIGO_VERSION_REDUCIDA.md §3).
        $this->actingAs(User::factory()->rol('auditor')->create())->get(route('activos.show', $this->tablero))->assertOk();
    }

    public function test_evidencia_real_sin_storage_fake_queda_en_disco_temporal_aislado(): void
    {
        // Sin Storage::fake: el TestCase base redirige el disco privado fuera del proyecto.
        $raiz = config('filesystems.disks.privado.root');
        $this->assertStringContainsString('sigo-pruebas-discos-', $raiz);
        $this->assertStringStartsNotWith(str_replace('\\', '/', base_path()), str_replace('\\', '/', $raiz));
        $persistente = storage_path('app/private');
        $antes = is_dir($persistente) ? count(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($persistente, \FilesystemIterator::SKIP_DOTS)))) : 0;

        $orden = $this->enEjecucion($this->preventiva);
        $actividad = $orden->actividades()->sole();
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-prueba-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('0', 512)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $actividad),
            ['archivo' => new UploadedFile($ruta, 'termografia.pdf', null, null, true)])->assertSessionHasNoErrors();

        $evidencia = $actividad->evidencias()->sole();
        $this->assertFileExists($raiz.'/'.$evidencia->ruta);
        $this->assertFileDoesNotExist($persistente.'/'.$evidencia->ruta);
        $this->actingAs($this->pedro)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->marta)->get(route('actividades.evidencias.show', [$actividad, $evidencia]))->assertForbidden();
        $despues = is_dir($persistente) ? count(iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($persistente, \FilesystemIterator::SKIP_DOTS)))) : 0;
        $this->assertSame($antes, $despues);
    }

    public function test_conserva_el_registro_tecnico_al_desactivar_activo_y_plan(): void
    {
        $orden = $this->enEjecucion($this->preventiva);
        $this->registrar($this->pedro, $orden)->assertSessionHasNoErrors();
        $this->tablero->forceFill(['activo' => false])->save();
        $this->plan->forceFill(['activo' => false])->save();

        $i = IntervencionMantenimiento::query()->sole();
        $this->assertSame([$this->tablero->id, $this->plan->id], [(int) $i->activo_id, (int) $i->plan_mantenimiento_id]);
        $this->actingAs($this->laura)->get(route('activos.show', $this->tablero))->assertOk()->assertSee(['Conexiones flojas', 'Inactivo']);
        $this->actingAs($this->laura)->get(route('operaciones.show', $orden))->assertOk()->assertSee(['TAB-01 · Tablero principal', '(inhabilitado)']);
        // Con el activo de la orden inactivo, la corrección sigue siendo posible (es el activo de la orden).
        $this->corregir($this->pedro, $orden, ['recomendaciones' => 'Sustituir el tablero en la próxima parada.'])->assertSessionHasNoErrors();
        // La base impide borrar orden, activo o plan con registro técnico.
        foreach (['operaciones' => $orden->id, 'activos' => $this->tablero->id, 'planes_mantenimiento' => $this->plan->id] as $tabla => $id) {
            $this->assertThrows(fn () => DB::table($tabla)->where('id', $id)->delete());
        }
    }
}
