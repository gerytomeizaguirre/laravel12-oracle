<?php

namespace Tests\Feature\Integracion;

use App\Contracts\Operaciones\ControlIncidenciasOrden;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoTicket;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Evidencia;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\Subarea;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Activos\ContextoActivos;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * Integración conjunta de B-11, B-12, B-13 y B-15: la inactivación (B-12) conserva asociaciones e incidencias
 * históricas (B-13) sin admitir asociaciones nuevas; las versiones de evidencias (B-15) cuentan como trabajo
 * registrado para la independencia del revisor (B-11), y la descarga auditada respeta el alcance.
 */
class InteraccionesB11B12B13B15Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoActivos, RefreshDatabase;

    private Area $area;

    private Proceso $proceso;

    private Subarea $subarea;

    private User $admin;

    private User $laura;

    private User $elena;

    private User $diego;

    private User $marco;

    private User $sofia;

    private User $pedro;

    private User $solicitante;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Evidencia::DISCO);
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->proceso = $this->proceso(['area_id' => $this->area->id]);
        $this->subarea = $this->subarea($this->proceso);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->elena = User::factory()->rol('supervisor')->create(['name' => 'Elena Ríos', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->marco = User::factory()->rol('supervisor')->create(['name' => 'Marco Pineda', 'area_id' => $this->area->id]);
        $this->sofia = User::factory()->rol('supervisor')->create(['name' => 'Sofía Ajena', 'area_id' => $otraArea->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->elena->id, $this->diego->id, $this->marco->id]);
        $otraArea->supervisores()->attach($this->sofia->id);
        foreach ([$this->diego, $this->marco] as $aprobador) {
            $this->area->aprobadores()->attach($aprobador->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        }
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->solicitante = User::factory()->rol('operador')->create(['name' => 'Sara Solicitante', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->elena, $this->diego, $this->marco, $this->pedro, $this->solicitante, $this->ana] as $persona) {
            $this->proceso->usuarios()->attach($persona, ['activo' => true]);
        }
    }

    private function ticket(?int $subareaId = null): Ticket
    {
        $ticket = (new Ticket)->forceFill([
            'codigo' => 'TCK-'.strtoupper((string) Str::ulid()), 'token_envio' => (string) Str::uuid(),
            'tipo' => 'falla', 'titulo' => 'Fuga en el tablero', 'descripcion' => 'Se detectó una fuga durante el trabajo de la orden.',
            'proceso_id' => $this->proceso->id, 'subarea_id' => $subareaId, 'creado_por_id' => $this->solicitante->id,
            'estado' => EstadoTicket::Registrado, 'version' => 1,
        ]);
        $ticket->save();
        $this->actingAs($this->laura)->patch(route('tickets.clasificar', $ticket), ['version' => 1, 'tipo' => 'falla', 'prioridad' => 'alta'])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('tickets.asignar', $ticket), ['version' => 2, 'responsable_id' => $this->pedro->id])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('tickets.iniciar-atencion', $ticket), ['version' => 3])->assertSessionHasNoErrors();

        return $ticket->fresh();
    }

    private function orden(array $atributos = []): Operacion
    {
        return Operacion::factory()->en($this->area, $this->elena)->estado(EstadoOperacion::Planificada)
            ->create($atributos + ['proceso_id' => $this->proceso->id]);
    }

    private function vincular(Ticket $ticket, Operacion $orden, ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('tickets.orden.store', $ticket), [
            'operacion_id' => $orden->id, 'version' => $ticket->fresh()->version, 'token_envio' => (string) Str::uuid(),
        ]);
    }

    private function incidencias(Operacion $orden)
    {
        return app(ControlIncidenciasOrden::class)->requisito($orden->fresh());
    }

    private function pdf(): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-int-');
        file_put_contents($ruta, "%PDF-1.4\n".str_repeat('1', 1024)."\n%%EOF");
        $this->beforeApplicationDestroyed(fn () => @unlink($ruta));

        return new UploadedFile($ruta, 'Medicion.pdf', null, null, true);
    }

    public function test_version_de_evidencia_cuenta_como_trabajo_para_la_independencia_del_revisor(): void
    {
        $orden = $this->orden();
        $actividad = Actividad::factory()->en($orden, $this->pedro)->create(['estado' => EstadoActividad::Pendiente]);
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $actividad), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $actividad), ['archivo' => $this->pdf(),
            'clasificacion' => 'operativa'])->assertSessionHasNoErrors();
        $primera = $actividad->evidencias()->sole();
        // Diego, aprobador designado, sube la segunda versión (B-15): registra trabajo de la orden.
        $this->actingAs($this->diego)->post(route('actividades.evidencias.store', $actividad), ['archivo' => $this->pdf(),
            'clasificacion' => 'operativa', 'evidencia_anterior_id' => $primera->id, 'motivo_version' => 'Se repitió la medición con el equipo calibrado.'])
            ->assertSessionHasNoErrors();
        $segunda = $actividad->evidencias()->where('evidencia_anterior_id', $primera->id)->sole();
        $this->assertSame([2, (int) $this->diego->id], [$segunda->numero_version, (int) $segunda->user_id]);
        $this->actingAs($this->pedro)->patch(route('actividades.avance', $actividad), ['avance' => 100])->assertSessionHasNoErrors();
        $this->actingAs($this->pedro)->patch(route('actividades.estado', $actividad), ['estado' => 'completada'])->assertSessionHasNoErrors();
        $this->actingAs($this->elena)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->sole();

        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]),
            ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasErrors('decision');
        $this->assertStringContainsString('Ejecutaste o registraste trabajo', (string) session('errors')->first('decision'));
        $this->actingAs($this->marco)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]),
            ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $recepcion = $recepcion->fresh();
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->estado);
        $this->assertContains($this->diego->id, $recepcion->independencia['ejecutores']);
        $registro = $recepcion->independencia;

        // Tras la recepción no se admiten versiones nuevas y la decisión histórica no cambia.
        $this->actingAs($this->pedro)->post(route('actividades.evidencias.store', $actividad), ['archivo' => $this->pdf(),
            'clasificacion' => 'operativa', 'evidencia_anterior_id' => $segunda->id, 'motivo_version' => 'Versión tardía posterior a la recepción.'])
            ->assertForbidden();
        $this->assertSame(2, $actividad->evidencias()->count());
        $this->assertSame($registro, $recepcion->fresh()->independencia);

        // Descarga de la versión anterior: autorizada y auditada para el revisor; ajena, denegada sin evento.
        $this->actingAs($this->marco)->get(route('actividades.evidencias.show', [$actividad, $primera]))->assertOk();
        $evento = DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->sole();
        $valores = json_decode($evento->valores, true);
        $this->assertSame([(int) $this->marco->id, (int) $primera->id, 1, 'operativa'],
            [(int) $evento->actor_id, (int) $evento->entidad_id, $valores['version'], $valores['clase']]);
        $this->actingAs($this->sofia)->get(route('actividades.evidencias.show', [$actividad, $primera]))->assertForbidden();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->count());
        // La clasificación no amplía ni reduce el acceso: rige ActividadPolicy::view (consulta global previa del
        // Administrador, sin facultades operativas). Su descarga también queda auditada.
        $this->actingAs($this->admin)->get(route('actividades.evidencias.show', [$actividad, $segunda]))->assertOk();
        $this->assertSame([(int) $this->admin->id, 2], [(int) DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->latest('id')->value('actor_id'),
            json_decode(DB::table('eventos_auditoria')->where('accion', 'documento.descarga')->latest('id')->value('valores'), true)['version']]);
        $this->actingAs($this->admin)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]),
            ['decision' => 'devuelta', 'motivo' => 'Intento del Administrador de decidir.'])->assertForbidden();
    }

    public function test_reversion_se_niega_con_registros_de_independencia(): void
    {
        $migracion = require database_path('migrations/2028_05_01_000001_independencia_revisor_incidencias_ordenes_b11_b13.php');
        $orden = $this->orden();
        DB::table('recepciones_orden')->insert(['operacion_id' => $orden->id, 'numero' => 1, 'estado' => 'pendiente',
            'huella' => str_repeat('a', 64), 'resumen' => '{}', 'solicitada_por_id' => $this->elena->id,
            'observaciones_decision' => 'Observación conservada.', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertThrows(fn () => $migracion->down(), \RuntimeException::class, 'registro de independencia');
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn('recepciones_orden', 'observaciones_decision'));
    }
}
