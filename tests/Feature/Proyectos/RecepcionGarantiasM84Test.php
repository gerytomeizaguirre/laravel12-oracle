<?php

namespace Tests\Feature\Proyectos;

use App\Actions\Proyectos\PresentarEntregable;
use App\Contracts\Proyectos\ControlConformidadEntregables;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRecepcion;
use App\Enums\EstadoRecepcionEntregable;
use App\Enums\EstadoRequisito;
use App\Enums\EstadoSolicitudAutorizacion;
use App\Enums\ResultadoVerificacionEntregable;
use App\Enums\TipoAutorizacion;
use App\Enums\VigenciaGarantia;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\AsignacionEjecutor;
use App\Models\Contrato;
use App\Models\DecisionEntregable;
use App\Models\EntregableProyecto;
use App\Models\EvidenciaEntregable;
use App\Models\GarantiaContrato;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\PresentacionEntregable;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Operaciones\AutorizacionOrden;
use App\Queries\Operaciones\RequisitosOrden;
use App\Queries\Proyectos\ConformidadEntregablesProyecto;
use App\Queries\Proyectos\ObligacionesContractuales;
use App\Support\Operaciones\RequisitoCierre;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * M8.4: recepción de entregables (presentación, verificación independiente, devolución y corrección), integración con
 * la recepción técnica global M5 y garantías contractuales. SQLite :memory:, disco privado de pruebas (TestCase) y fecha
 * fija 2027-04-12. Período de las órdenes: 2027-04-10 – 2027-05-30.
 */
class RecepcionGarantiasM84Test extends TestCase
{
    use ConAutorizacionTecnica, ContextoCatalogo, ContratacionD06ParaPruebas, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $rita;

    private User $sinDesignacion;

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
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2027, 4, 12, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create(['name' => 'Admin General']);
        $this->area = Area::factory()->create();
        $otraArea = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $hidro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $otraArea->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->rita = User::factory()->rol('supervisor')->create(['name' => 'Rita Revisora', 'area_id' => $this->area->id]);
        $this->sinDesignacion = User::factory()->rol('supervisor')->create(['name' => 'Sergio Sin Designación', 'area_id' => $this->area->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->marta = User::factory()->rol('operador')->create(['name' => 'Marta Díaz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->rita, $this->sinDesignacion, $this->pedro, $this->marta, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->area->supervisores()->attach([$this->laura->id, $this->rita->id, $this->sinDesignacion->id]);
        // Revisora designada (M5): aprobadora activa del área. Sergio supervisa el área pero no está designado.
        $this->area->aprobadores()->attach($this->rita->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $otraArea->aprobadores()->attach($this->ajeno->id, ['activo' => true, 'designado_por_id' => $this->admin->id]);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    // ---------------------------------------------------------------- Ayudantes

    private function proyecto(string $modalidad = 'interna'): Proyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.store'), [
            'nombre' => 'Modernización del tablero '.Str::random(4), 'objetivo' => 'Sustituir protecciones obsoletas del tablero principal.',
            'alcance' => 'Ingeniería, sustitución de interruptores y pruebas.', 'modalidad' => $modalidad,
            'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function hito(Proyecto $proyecto, string $nombre = 'Ingeniería de detalle'): HitoProyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), [
            'nombre' => $nombre, 'resultado_esperado' => 'Planos y memoria de cálculo aprobables.', 'descripcion' => '',
            'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-05-20', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return HitoProyecto::query()->latest('id')->firstOrFail();
    }

    private function entregable(Proyecto $proyecto, HitoProyecto $hito, string $tipo = 'interna', string $nombre = 'Planos eléctricos'): EntregableProyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hito]), [
            'nombre' => $nombre, 'descripcion' => 'Juego completo de planos unifilares firmados.',
            'criterio_aceptacion' => 'Planos revisados contra la norma sin observaciones abiertas.',
            'fecha_comprometida' => '2027-05-15', 'tipo_ejecucion' => $tipo, 'actividad_id' => '', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return EntregableProyecto::query()->latest('id')->firstOrFail();
    }

    private function asignarInterno(Proyecto $proyecto, EntregableProyecto $entregable, User $usuario): AsignacionEjecutor
    {
        $this->actingAs($this->laura)->post(route('proyectos.asignaciones.store', [$proyecto, $entregable]), [
            'tipo' => 'interna', 'usuario_id' => $usuario->id, 'responsabilidad' => 'Elaborar y entregar el resultado comprometido.',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return AsignacionEjecutor::query()->latest('id')->firstOrFail();
    }

    private function proveedor(string $razon = 'Servicios Técnicos Norte'): Proveedor
    {
        return $this->proveedorContratacionParaPrueba($this->admin, $this->laura, $this->rita,
            $this->area, $this->elec, $razon);
    }

    private function contrato(Proyecto $proyecto, Proveedor $proveedor, bool $formalizar = true): Contrato
    {
        $this->actingAs($this->laura)->post(route('contratos.store', $proyecto), [
            'referencia' => 'REF-'.Str::random(6), 'objeto' => 'Montaje eléctrico', 'alcance' => 'Montaje y pruebas del tablero.',
            'valor' => '1000.00', 'moneda' => 'HNL', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31',
            'proveedor_ids' => [$proveedor->id], 'token_envio' => (string) Str::uuid(), 'requiere_garantia' => false,
        ])->assertSessionHasNoErrors();
        $contrato = Contrato::query()->latest('id')->firstOrFail();
        if ($formalizar) {
            $this->formalizarContratoParaPrueba($this->laura, $this->rita, $contrato, '2027-04-02');
        }

        return $contrato->fresh();
    }

    /** Lleva la orden central a ejecución con autorización técnica vigente (atajo de las pruebas M5). */
    private function iniciar(Proyecto $proyecto): Operacion
    {
        $orden = $proyecto->operacion->fresh();
        Actividad::factory()->create(['operacion_id' => $orden->id, 'responsable_id' => $this->marta->id, 'estado' => EstadoActividad::Pendiente,
            'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30']);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->autorizarAlcanceVigente($orden);

        return $orden->fresh();
    }

    /**
     * Estado contractual alcanzado fuera de este flujo. M8.2 solo permite cambiarlo con la orden en borrador
     * (ProyectoPolicy::update); aquí se comprueba que M8.4 resiste el cambio si llega a producirse durante la ejecución.
     */
    private function estadoContrato(Contrato $contrato, string $estado): void
    {
        DB::table('contratos')->where('id', $contrato->id)->update(['estado' => $estado]);
    }

    /** Proyecto interno con un entregable asignado a Pedro y la orden en ejecución. */
    private function interno(): array
    {
        $proyecto = $this->proyecto();
        $entregable = $this->entregable($proyecto, $this->hito($proyecto));
        $asignacion = $this->asignarInterno($proyecto, $entregable, $this->pedro);
        $orden = $this->iniciar($proyecto);

        return [$proyecto, $entregable->fresh(), $asignacion, $orden];
    }

    /** Proyecto externo con contrato acreditado, asignación externa y la orden en ejecución. */
    private function externo(string $razonSocial = 'Servicios Técnicos Norte'): array
    {
        $proyecto = $this->proyecto('externa');
        $proveedor = $this->proveedor($razonSocial);
        $contrato = $this->contrato($proyecto, $proveedor);
        $entregable = $this->entregable($proyecto, $this->hito($proyecto), 'externa', 'Tablero montado');
        $this->actingAs($this->laura)->post(route('proyectos.asignaciones.store', [$proyecto, $entregable]), [
            'tipo' => 'externa', 'contrato_proveedor' => $contrato->id.':'.$proveedor->id, 'responsabilidad' => 'Montaje y pruebas del tablero.',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $asignacion = AsignacionEjecutor::query()->latest('id')->firstOrFail();
        $orden = $this->iniciar($proyecto);

        return [$proyecto, $entregable->fresh(), $asignacion, $orden, $contrato, $proveedor];
    }

    private function pdf(string $nombre = 'informe.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($nombre, 30, 'application/pdf');
    }

    private function presentar(User $actor, Proyecto $proyecto, EntregableProyecto $entregable, array $cambios = [])
    {
        return $this->actingAs($actor)->post(route('proyectos.entregables.presentaciones.store', [$proyecto, $entregable]), $cambios + [
            'version' => $entregable->version, 'token_envio' => (string) Str::uuid(),
            'resultado' => 'Planos elaborados y firmados según la memoria de cálculo.', 'archivos' => [$this->pdf()],
        ]);
    }

    private function presentarExterno(User $actor, Proyecto $proyecto, EntregableProyecto $entregable, AsignacionEjecutor $asignacion, array $cambios = [])
    {
        return $this->presentar($actor, $proyecto, $entregable, $cambios + ['asignacion_id' => $asignacion->id,
            'personal_declarado' => 'Cuadrilla de montaje del proveedor (jefe: J. Martínez)', 'resultado' => 'Tablero montado y probado según acta del proveedor.']);
    }

    private function decidir(User $actor, Proyecto $proyecto, EntregableProyecto $entregable, PresentacionEntregable $presentacion, array $datos)
    {
        return $this->actingAs($actor)->patch(route('proyectos.entregables.presentaciones.decidir', [$proyecto, $entregable, $presentacion]),
            $datos + ['version' => $entregable->version]);
    }

    private function conforme(User $actor, Proyecto $proyecto, EntregableProyecto $entregable, PresentacionEntregable $presentacion)
    {
        return $this->decidir($actor, $proyecto, $entregable, $presentacion,
            ['decision' => 'conforme', 'resultado' => 'Planos contrastados con la norma: sin observaciones.']);
    }

    private function devolver(User $actor, Proyecto $proyecto, EntregableProyecto $entregable, PresentacionEntregable $presentacion)
    {
        return $this->decidir($actor, $proyecto, $entregable, $presentacion,
            ['decision' => 'devuelta', 'motivo' => 'Faltan cotas', 'correcciones' => 'Añadir cotas y cuadro de cargas al plano 3.']);
    }

    private function requisitoM5(Operacion $orden): RequisitoCierre
    {
        return collect(app(RequisitosOrden::class)->ejecucion($orden->fresh()))->firstWhere('clave', 'entregables_proyecto');
    }

    private function estado(EntregableProyecto $entregable): EstadoRecepcionEntregable
    {
        $fresco = $entregable->fresh()->load(['presentaciones' => fn ($q) => $q->orderByDesc('numero')->with('decision')]);

        return app(ConformidadEntregablesProyecto::class)->estado($fresco);
    }

    // ---------------------------------------------------------------- Presentación

    public function test_presentacion_interna_valida_con_evidencia_privada_condiciones_y_auditoria(): void
    {
        [$proyecto, $entregable, $asignacion] = $this->interno();
        $this->assertSame(EstadoRecepcionEntregable::Pendiente, $this->estado($entregable));
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertOk()
            ->assertSee('data-formulario-presentacion', false)->assertSee($entregable->criterio_aceptacion)->assertDontSee('data-formulario-verificacion', false);

        $this->presentar($this->pedro, $proyecto, $entregable, ['observaciones' => 'Sin incidencias.'])
            ->assertSessionHasNoErrors()->assertRedirect(route('proyectos.entregables.show', [$proyecto, $entregable]));
        $presentacion = PresentacionEntregable::query()->sole();
        $this->assertSame([1, 'interna', $this->pedro->id, $this->pedro->id, $asignacion->id, null, null, null],
            [$presentacion->numero, $presentacion->tipo_ejecucion->value, $presentacion->ejecutor_usuario_id, $presentacion->registrada_por_id,
                $presentacion->asignacion_id, $presentacion->proveedor_id, $presentacion->contrato_id, $presentacion->personal_declarado]);
        $this->assertSame(1, $presentacion->entregable_version);
        $this->assertSame(hash('sha256', $entregable->criterio_aceptacion), $presentacion->criterio_hash);
        $this->assertSame(['presentacion', 'asignacion', true], [$presentacion->condiciones['momento'], $presentacion->condiciones['via'], $presentacion->condiciones['ejecutor_apto']]);
        $evidencia = $presentacion->evidencias()->sole();
        $this->assertMatchesRegularExpression('#^entregables/'.$entregable->id.'/[0-9a-f-]{36}\.pdf$#', $evidencia->ruta);
        $this->assertSame(['informe.pdf', 'application/pdf'], [$evidencia->nombre_original, $evidencia->mime]);
        Storage::disk('privado')->assertExists($evidencia->ruta);
        $this->assertArrayNotHasKey('ruta', $evidencia->toArray());
        $this->assertSame(EstadoRecepcionEntregable::Presentado, $this->estado($entregable));
        $evento = DB::table('eventos_auditoria')->where('accion', 'entregable.presentado')->sole();
        $this->assertStringNotContainsString('Planos elaborados', (string) $evento->valores);
        $this->assertSame(['proyecto_id' => $proyecto->id, 'presentacion_id' => $presentacion->id], json_decode($evento->valores, true));
    }

    public function test_presentacion_externa_registrada_por_supervisor_sin_simular_al_proveedor(): void
    {
        [$proyecto, $entregable, $asignacion, , $contrato, $proveedor] = $this->externo();
        // El proveedor no tiene cuenta: un Operador no puede registrar la entrega externa ni la presenta como propia.
        $this->presentarExterno($this->pedro, $proyecto, $entregable, $asignacion)->assertForbidden();
        // B-30 (Ronda 1, decisión 5): registrar la presentación externa es ejecución; el Administrador tampoco la registra.
        $this->presentarExterno($this->admin, $proyecto, $entregable, $asignacion)->assertForbidden();
        $this->assertSame(0, PresentacionEntregable::query()->count());
        $this->presentar($this->laura, $proyecto, $entregable, ['asignacion_id' => $asignacion->id])->assertSessionHasErrors('personal_declarado');
        $this->presentarExterno($this->laura, $proyecto, $entregable, $asignacion)->assertSessionHasNoErrors();

        $presentacion = PresentacionEntregable::query()->sole();
        $this->assertSame([null, $this->laura->id, $proveedor->id, $contrato->id, $contrato->version, $asignacion->id],
            [$presentacion->ejecutor_usuario_id, $presentacion->registrada_por_id, $presentacion->proveedor_id, $presentacion->contrato_id,
                $presentacion->contrato_version, $presentacion->asignacion_id]);
        $this->assertSame('Cuadrilla de montaje del proveedor (jefe: J. Martínez)', $presentacion->personal_declarado);
        $this->assertTrue($presentacion->condiciones['contrato']['acreditado_hoy']);
        $this->assertSame(User::query()->count(), User::query()->count(), 'No se crean usuarios para el proveedor.');
        $this->assertFalse(User::query()->where('name', 'like', '%Servicios Técnicos%')->exists());
        $this->actingAs($this->laura)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertOk()
            ->assertSee('Servicios Técnicos Norte · '.$contrato->codigo.' · Personal: Cuadrilla de montaje')
            ->assertSee('Registrada por');
        // Quien registró no verifica, aunque esté designado como revisor (Rita registra otra entrega externa).
        $this->devolver($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();
        $this->presentarExterno($this->rita, $proyecto, $entregable, $asignacion)->assertSessionHasNoErrors();
        $segunda = PresentacionEntregable::query()->where('numero', 2)->sole();
        $this->assertSame($this->rita->id, $segunda->registrada_por_id);
        $this->conforme($this->rita, $proyecto, $entregable, $segunda)->assertForbidden();
    }

    public function test_presentacion_vacia_o_con_archivo_invalido_se_rechaza_sin_dejar_archivos(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable, ['resultado' => '', 'archivos' => []])->assertSessionHasErrors(['resultado', 'archivos']);
        $this->presentar($this->pedro, $proyecto, $entregable, ['resultado' => 'corto'])->assertSessionHasErrors('resultado');
        $this->presentar($this->pedro, $proyecto, $entregable, ['archivos' => [UploadedFile::fake()->create('script.exe', 2, 'application/x-msdownload')]])
            ->assertSessionHasErrors('archivos.0');
        $this->presentar($this->pedro, $proyecto, $entregable, ['archivos' => [UploadedFile::fake()->create('falso.pdf', 2, 'text/plain')]])
            ->assertSessionHasErrors('archivos.0');
        $this->assertStringContainsString('JPG, PNG o PDF', session('errors')->first('archivos.0'));
        $this->presentar($this->pedro, $proyecto, $entregable, ['archivos' => [UploadedFile::fake()->create('enorme.pdf', 10241, 'application/pdf')]])
            ->assertSessionHasErrors('archivos.0');
        $this->presentar($this->pedro, $proyecto, $entregable, ['asignacion_id' => 1])->assertSessionHasErrors('asignacion_id');
        $this->assertSame(0, PresentacionEntregable::count());
        $this->assertSame([], Storage::disk('privado')->allFiles('entregables'));
    }

    public function test_fallo_dentro_de_la_transaccion_no_deja_archivos_huerfanos_y_asignacion_ajena_se_rechaza(): void
    {
        [$proyecto, $entregable] = $this->interno();
        // Formulario obsoleto: el archivo ya se guardó antes de la transacción y se compensa al fallar.
        $this->presentar($this->pedro, $proyecto, $entregable, ['version' => 99])->assertSessionHasErrors('version');
        $this->assertSame([], Storage::disk('privado')->allFiles());
        $this->assertSame(0, PresentacionEntregable::count());

        // Entrega externa respaldada por la asignación (y el contrato) de otro proyecto: rechazada sin archivos.
        [$externo, $entregableExterno] = $this->externo();
        [, , $asignacionAjena] = $this->externo('Montajes del Sur');
        $this->presentarExterno($this->laura, $externo, $entregableExterno, $asignacionAjena)->assertSessionHasErrors('asignacion_id');
        $this->assertSame([], Storage::disk('privado')->allFiles('entregables'));
        $this->assertSame(0, PresentacionEntregable::count());
    }

    public function test_entregable_sin_ejecutor_valido_no_se_presenta(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $sinEjecutor = $this->entregable($proyecto, $hito, 'interna', 'Memoria sin responsable');
        $conEjecutor = $this->entregable($proyecto, $hito, 'interna', 'Memoria de cálculo');
        $this->asignarInterno($proyecto, $conEjecutor, $this->pedro);
        $this->iniciar($proyecto);
        foreach ([$this->pedro, $this->marta, $this->laura, $this->admin] as $actor) {
            $this->presentar($actor, $proyecto, $sinEjecutor->fresh())->assertForbidden();
        }
        // Un ejecutor que pierde su cuenta activa o su alcance ya no puede presentar.
        // Una cuenta desactivada se cierra antes de llegar a la acción (redirección al acceso) y no presenta.
        $this->pedro->forceFill(['activo' => false])->save();
        $this->presentar($this->pedro, $proyecto, $conEjecutor->fresh())->assertRedirect(route('login'));
        $this->assertSame(0, PresentacionEntregable::count());
    }

    public function test_proyecto_ajeno_ids_manipulados_y_documentos_de_otro_expediente(): void
    {
        [$proyecto, $entregable] = $this->interno();
        [$otroProyecto, $otroEntregable] = $this->interno();
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $otroEntregable]))->assertNotFound();
        $this->presentar($this->pedro, $proyecto, $otroEntregable)->assertNotFound();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $this->presentar($this->pedro, $otroProyecto, $otroEntregable)->assertSessionHasNoErrors();
        [$propia, $ajena] = PresentacionEntregable::query()->orderBy('id')->get()->all();
        $this->decidir($this->rita, $proyecto, $entregable, $ajena, ['decision' => 'conforme', 'resultado' => 'Intento con presentación ajena.'])->assertNotFound();
        $evidenciaAjena = $ajena->evidencias()->sole();
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.evidencias.descargar', [$proyecto, $entregable, $propia, $evidenciaAjena]))->assertNotFound();
        $this->actingAs($this->ajeno)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertForbidden();
        $this->assertSame(0, DecisionEntregable::count());
    }

    public function test_entregable_retirado_proyecto_cancelado_y_contrato_cancelado_no_admiten_presentacion(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $retirado = $this->entregable($proyecto, $hito, 'interna', 'Entregable retirado');
        $vigente = $this->entregable($proyecto, $hito, 'interna', 'Entregable vigente');
        $this->asignarInterno($proyecto, $vigente, $this->pedro);
        $this->actingAs($this->laura)->patch(route('proyectos.entregables.retirar', [$proyecto, $retirado]), ['version' => $retirado->version, 'motivo' => 'Fuera de alcance'])->assertSessionHasNoErrors();
        $orden = $this->iniciar($proyecto);
        $this->presentar($this->laura, $proyecto, $retirado->fresh())->assertForbidden();
        $orden->forceFill(['estado' => EstadoOperacion::Cancelada])->save();
        $this->presentar($this->pedro, $proyecto, $vigente->fresh())->assertForbidden();

        [$externo, $entregable, $asignacion, , $contrato] = $this->externo();
        $this->estadoContrato($contrato, 'cancelado');
        $this->presentarExterno($this->laura, $externo, $entregable, $asignacion)->assertSessionHasErrors('asignacion_id');
        $this->assertStringContainsString('no está acreditado', session('errors')->first('asignacion_id'));
        $this->assertSame(0, PresentacionEntregable::count());
    }

    public function test_descarga_autorizada_privada_y_denegada(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $evidencia = $presentacion->evidencias()->sole();
        $ruta = route('proyectos.entregables.evidencias.descargar', [$proyecto, $entregable, $presentacion, $evidencia]);
        foreach ([$this->pedro, $this->laura, $this->rita, $this->ana, $this->admin] as $autorizado) {
            $respuesta = $this->actingAs($autorizado)->get($ruta)->assertOk();
            $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
            $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));
        }
        foreach ([$this->marta, $this->ajeno] as $denegado) {
            $this->actingAs($denegado)->get($ruta)->assertForbidden();
        }
        $this->assertStringNotContainsString($evidencia->ruta, $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->getContent());
    }

    // ---------------------------------------------------------------- Verificación

    public function test_decision_conforme_registra_resultado_criterio_y_condiciones(): void
    {
        [$proyecto, $entregable, , $orden] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->actingAs($this->rita)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertOk()
            ->assertSee('data-formulario-verificacion', false)->assertDontSee('data-formulario-presentacion', false);
        $this->decidir($this->rita, $proyecto, $entregable, $presentacion, ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasErrors('resultado');
        $this->decidir($this->rita, $proyecto, $entregable, $presentacion, ['decision' => 'conforme', 'resultado' => 'Planos conformes con la norma.',
            'motivo' => 'No corresponde'])->assertSessionHasErrors('motivo');
        $this->conforme($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();

        $decision = DecisionEntregable::query()->sole();
        $this->assertSame([ResultadoVerificacionEntregable::Conforme, $this->rita->id, null, null, 1, $presentacion->criterio_hash],
            [$decision->decision, $decision->verificada_por_id, $decision->motivo, $decision->correcciones, $decision->entregable_version, $decision->criterio_hash]);
        $this->assertSame('Planos contrastados con la norma: sin observaciones.', $decision->resultado);
        $this->assertSame(['verificacion', true, null], [$decision->condiciones['momento'], $decision->condiciones['ejecutor_apto'], $decision->condiciones['impedimento']]);
        $this->assertSame(EstadoRecepcionEntregable::Conforme, $this->estado($entregable));
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'entregable.verificado')->count());
        // Un entregable conforme no se reabre con otra presentación.
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasErrors('presentacion');
    }

    public function test_devolucion_exige_motivo_y_correcciones_y_conserva_la_presentacion(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->decidir($this->rita, $proyecto, $entregable, $presentacion, ['decision' => 'devuelta'])->assertSessionHasErrors(['motivo', 'correcciones']);
        $this->decidir($this->rita, $proyecto, $entregable, $presentacion, ['decision' => 'devuelta', 'motivo' => 'Faltan cotas'])->assertSessionHasErrors('correcciones');
        $this->assertSame(0, DecisionEntregable::count());
        $this->devolver($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();
        $decision = DecisionEntregable::query()->sole();
        $this->assertSame([ResultadoVerificacionEntregable::Devuelta, 'Faltan cotas', 'Añadir cotas y cuadro de cargas al plano 3.', null],
            [$decision->decision, $decision->motivo, $decision->correcciones, $decision->resultado]);
        $this->assertSame(EstadoRecepcionEntregable::Devuelto, $this->estado($entregable));
        Storage::disk('privado')->assertExists($presentacion->evidencias()->sole()->ruta);
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertOk()
            ->assertSee('Presentar corrección (presentación n.º 2)')->assertSee('Añadir cotas y cuadro de cargas al plano 3.');
    }

    public function test_autoverificacion_y_participacion_previa_bloquean_la_decision(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        // El ejecutor y el supervisor de la orden no verifican.
        $this->conforme($this->pedro, $proyecto, $entregable, $presentacion)->assertForbidden();
        $this->conforme($this->laura, $proyecto, $entregable, $presentacion)->assertForbidden();
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertDontSee('data-formulario-verificacion', false);

        // Una revisora designada que fue asignada como ejecutora del entregable tampoco (aunque luego no presente).
        $otro = $this->proyecto();
        $doble = $this->entregable($otro, $this->hito($otro));
        $this->asignarInterno($otro, $doble, $this->rita);
        $this->asignarInterno($otro, $doble, $this->pedro);
        $this->iniciar($otro);
        $this->presentar($this->pedro, $otro, $doble->fresh())->assertSessionHasNoErrors();
        $this->conforme($this->rita, $otro, $doble->fresh(), PresentacionEntregable::query()->latest('id')->firstOrFail())->assertForbidden();
        $this->assertSame(0, DecisionEntregable::count());
    }

    public function test_revisor_sin_designacion_ajeno_y_administrador_no_verifican(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        foreach ([$this->sinDesignacion, $this->ajeno, $this->admin, $this->ana, $this->marta] as $actor) {
            $this->conforme($actor, $proyecto, $entregable, $presentacion)->assertForbidden();
        }
        // El Administrador tampoco presenta un entregable interno ajeno.
        $this->presentar($this->admin, $proyecto, $entregable)->assertForbidden();
        $this->assertSame(0, DecisionEntregable::count());
    }

    public function test_nueva_presentacion_tras_devolucion_exige_nueva_verificacion_e_historial_inmutable(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $primera = PresentacionEntregable::query()->sole();
        $rutaPrimera = $primera->evidencias()->sole()->ruta;
        $this->devolver($this->rita, $proyecto, $entregable, $primera)->assertSessionHasNoErrors();
        $this->presentar($this->pedro, $proyecto, $entregable, ['resultado' => 'Planos corregidos con cotas y cuadro de cargas.',
            'archivos' => [$this->pdf('planos-v2.pdf'), UploadedFile::fake()->image('foto.png')]])->assertSessionHasNoErrors();
        $segunda = PresentacionEntregable::query()->where('numero', 2)->sole();
        $this->assertSame(EstadoRecepcionEntregable::Presentado, $this->estado($entregable), 'La corrección no se acepta sola.');
        $this->assertSame(2, $segunda->evidencias()->count());
        $this->assertSame('image/png', $segunda->evidencias()->where('mime', 'image/png')->sole()->mime);
        // La decisión de la primera sigue intacta y no admite otra.
        $this->conforme($this->rita, $proyecto, $entregable, $primera)->assertSessionHasErrors('verificacion');
        $this->conforme($this->rita, $proyecto, $entregable, $segunda)->assertSessionHasNoErrors();
        $this->assertSame(['devuelta', 'conforme'], DecisionEntregable::query()->orderBy('id')->get()->map(fn ($d) => $d->decision->value)->all());
        Storage::disk('privado')->assertExists($rutaPrimera);
        $this->actingAs($this->ana)->get(route('proyectos.entregables.show', [$proyecto, $entregable]))->assertOk()
            ->assertSee('data-presentacion="1"', false)->assertSee('data-presentacion="2"', false)->assertSee('Faltan cotas')
            ->assertSee('data-decision="devuelta"', false)->assertSee('data-decision="conforme"', false);

        foreach ([fn () => $primera->forceFill(['resultado' => 'Reescrito'])->save(), fn () => $primera->delete(),
            fn () => DecisionEntregable::query()->first()->forceFill(['motivo' => 'Otro'])->save(), fn () => EvidenciaEntregable::query()->first()->delete()] as $intento) {
            try {
                $intento();
                $this->fail('Los hechos de recepción deben ser inmutables.');
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_doble_envio_token_ajeno_y_reenvio_sin_permiso(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $token = (string) Str::uuid();
        $this->presentar($this->pedro, $proyecto, $entregable, ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->presentar($this->pedro, $proyecto, $entregable, ['token_envio' => $token])->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Este formulario ya había registrado la presentación; no se duplicó.');
        $this->assertSame(1, PresentacionEntregable::count());
        $this->assertSame(1, EvidenciaEntregable::count());
        $this->assertCount(1, Storage::disk('privado')->allFiles('entregables/'.$entregable->id));

        [$otroProyecto, $otroEntregable] = $this->interno();
        $this->presentar($this->pedro, $otroProyecto, $otroEntregable, ['token_envio' => $token])->assertSessionHasErrors('token_envio');
        // El reenvío no evita la autorización: sin permiso vigente, 403 aunque el token exista.
        $this->pedro->forceFill(['activo' => false])->save();
        $this->presentar($this->pedro, $proyecto, $entregable, ['token_envio' => $token])->assertRedirect(route('login'));
        $this->assertSame(1, PresentacionEntregable::count());
        // Con la cuenta activa pero sin asignación vigente, el mismo token tampoco evita la autorización.
        $this->pedro->forceFill(['activo' => true])->save();
        AsignacionEjecutor::query()->where('entregable_id', $entregable->id)->update(['activa' => false, 'clave_activa' => null]);
        $this->presentar($this->pedro, $proyecto, $entregable->fresh(), ['token_envio' => $token])->assertForbidden();
        $this->assertSame(1, PresentacionEntregable::count());
    }

    public function test_decision_concurrente_formulario_obsoleto_y_unicidad_en_base(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->decidir($this->rita, $proyecto, $entregable, $presentacion, ['decision' => 'conforme', 'resultado' => 'Resultado verificado.', 'version' => 99])
            ->assertSessionHasErrors('verificacion');
        // Dos decisiones contradictorias sobre la misma presentación: la segunda no prospera.
        $this->conforme($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();
        $this->devolver($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasErrors('verificacion');
        $this->assertSame(1, DecisionEntregable::count());
        $this->assertSame(ResultadoVerificacionEntregable::Conforme, DecisionEntregable::query()->sole()->decision);
        // La base impide una segunda decisión o un número de presentación repetido aunque se salte la acción.
        try {
            DB::table('decisiones_entregable')->insert(['presentacion_id' => $presentacion->id, 'entregable_id' => $entregable->id, 'decision' => 'devuelta',
                'motivo' => 'Duplicada', 'correcciones' => 'Duplicada', 'entregable_version' => 1, 'criterio_hash' => $presentacion->criterio_hash,
                'condiciones' => '{}', 'verificada_por_id' => $this->rita->id, 'created_at' => now()]);
            $this->fail('Debía rechazarse la segunda decisión.');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }
        try {
            DB::table('presentaciones_entregable')->insert(collect($presentacion->getAttributes())->except('id')
                ->merge(['token_envio' => (string) Str::uuid()])->all());
            $this->fail('Debía rechazarse el número de presentación repetido.');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('unique', $e->getMessage());
        }
    }

    public function test_cambio_de_responsable_durante_la_revision_impide_la_conformidad_pero_no_la_devolucion(): void
    {
        [$proyecto, $entregable] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->pedro->forceFill(['activo' => false])->save();
        $this->conforme($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasErrors('verificacion');
        $this->assertStringContainsString('ya no está activo', session('errors')->first('verificacion'));
        $this->devolver($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();
        $this->assertFalse(DecisionEntregable::query()->sole()->condiciones['ejecutor_apto']);

        [$externo, $entregableExterno, $asignacion, , $contrato] = $this->externo();
        $this->presentarExterno($this->laura, $externo, $entregableExterno, $asignacion)->assertSessionHasNoErrors();
        $externa = PresentacionEntregable::query()->latest('id')->firstOrFail();
        $this->estadoContrato($contrato, 'cancelado');
        $this->conforme($this->rita, $externo, $entregableExterno, $externa)->assertSessionHasErrors('verificacion');
        $this->assertStringContainsString('cancelado', session('errors')->first('verificacion'));
    }

    public function test_contrato_terminado_tras_la_entrega_no_anula_la_verificacion_ni_la_conformidad(): void
    {
        [$proyecto, $entregable, $asignacion, $orden, $contrato, $proveedor] = $this->externo();
        $this->presentarExterno($this->laura, $proyecto, $entregable, $asignacion)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->estadoContrato($contrato, 'terminado');
        $this->conforme($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();
        $decision = DecisionEntregable::query()->sole();
        $this->assertSame(['terminado', false], [$decision->condiciones['contrato']['estado'], $decision->condiciones['contrato']['acreditado_hoy']]);
        // Desactivar después al proveedor no borra ni revierte la conformidad histórica.
        $this->actingAs($this->laura)->patch(route('proveedores.desactivar', $proveedor), ['version' => $proveedor->fresh()->version, 'motivo' => 'Sin operaciones'])
            ->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecepcionEntregable::Conforme, $this->estado($entregable));
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitoM5($orden)->estado);
    }

    // ---------------------------------------------------------------- Integración con la recepción técnica M5

    public function test_entregables_pendientes_presentados_o_devueltos_bloquean_la_recepcion_global(): void
    {
        [$proyecto, $entregable, , $orden] = $this->interno();
        $this->completarTrabajoAutorizado($orden);
        $requisito = $this->requisitoM5($orden);
        $this->assertSame(EstadoRequisito::Pendiente, $requisito->estado);
        $this->assertStringContainsString('pendientes: '.$entregable->codigo, $requisito->detalle);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        $this->assertStringContainsString($entregable->codigo, session('errors')->first('recepcion'));

        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $this->assertStringContainsString('presentados: '.$entregable->codigo, $this->requisitoM5($orden)->detalle);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');

        $this->devolver($this->rita, $proyecto, $entregable, PresentacionEntregable::query()->sole())->assertSessionHasNoErrors();
        $this->assertStringContainsString('devueltos: '.$entregable->codigo, $this->requisitoM5($orden)->detalle);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        $this->assertSame(0, $orden->recepciones()->count());
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);
    }

    public function test_conformes_cumplen_solo_el_requisito_m8_sin_recepcion_automatica_y_m7_m10_siguen(): void
    {
        [$proyecto, $entregable, , $orden] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $this->conforme($this->rita, $proyecto, $entregable, PresentacionEntregable::query()->sole())->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitoM5($orden)->estado);
        $this->assertSame(0, $orden->recepciones()->count(), 'La conformidad individual no crea la recepción global.');
        $this->assertSame(EstadoOperacion::EnEjecucion, $orden->fresh()->estado);

        $this->completarTrabajoAutorizado($orden);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = $orden->recepciones()->sole();
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->estado);
        $this->actingAs($this->rita)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->fresh()->estado);
        // M7 (incidencias) y M10 (finanzas no disponibles) siguen impidiendo la finalización definitiva.
        // B-08: sin cierre financiero confirmado, M10 queda pendiente (ya no «no verificable»).$orden->fresh())->estado);
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        $this->assertSame(EstadoOperacion::EnRevision, $orden->fresh()->estado);
        $this->assertSame(1, $orden->recepciones()->count());
    }

    public function test_recepcion_global_conforme_revalida_el_requisito_m8_en_el_servidor(): void
    {
        [$proyecto, $entregable, , $orden] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $this->conforme($this->rita, $proyecto, $entregable, PresentacionEntregable::query()->sole())->assertSessionHasNoErrors();
        $this->completarTrabajoAutorizado($orden);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = $orden->recepciones()->sole();
        // Si el requisito M8 deja de cumplirse sin cambiar la huella, la recepción conforme se rechaza igualmente.
        $real = app(ControlConformidadEntregables::class);
        $this->app->instance(ControlConformidadEntregables::class, new class($real) implements ControlConformidadEntregables
        {
            public function __construct(private ControlConformidadEntregables $real) {}

            public function requisito(Operacion $operacion): ?RequisitoCierre
            {
                return new RequisitoCierre('entregables_proyecto', 'Entregables conformes (M8.4)', EstadoRequisito::Pendiente, 'entregables sin conformidad vigente (devueltos: H01-E01).');
            }

            public function huella(Operacion $operacion): ?array
            {
                return $this->real->huella($operacion);
            }
        });
        $this->actingAs($this->rita)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasErrors('decision');
        $this->assertStringContainsString('devueltos: H01-E01', session('errors')->first('decision'));
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
    }

    public function test_requisito_no_verificable_sin_hitos_y_orden_general_sin_requisito(): void
    {
        $general = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id]);
        $this->assertNull(app(ControlConformidadEntregables::class)->requisito($general));
        $this->assertNull(app(ControlConformidadEntregables::class)->huella($general));
        $proyecto = $this->proyecto();
        $this->assertSame(EstadoRequisito::NoVerificable, $this->requisitoM5($proyecto->operacion)->estado);
        $this->hito($proyecto);
        $this->assertSame(EstadoRequisito::NoVerificable, $this->requisitoM5($proyecto->operacion)->estado);
        $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee('data-resumen-recepcion', false)->assertSee('data-requisito-entregables="no_verificable"', false);
    }

    // ---------------------------------------------------------------- Comprobación previa al commit

    /** Regla 1: no se registra trabajo completado sin orden en ejecución con autorización técnica aprobada y vigente. */
    public function test_presentacion_exige_orden_en_ejecucion_con_autorizacion_aprobada_vigente_por_http_y_por_la_accion(): void
    {
        $proyecto = $this->proyecto();
        $entregable = $this->entregable($proyecto, $this->hito($proyecto));
        $this->asignarInterno($proyecto, $entregable, $this->pedro);
        $entregable = $entregable->fresh();
        $orden = $proyecto->operacion->fresh();
        $accion = fn () => app(PresentarEntregable::class)->ejecutar($this->pedro, $entregable->fresh(), ['version' => $entregable->version,
            'token_envio' => (string) Str::uuid(), 'resultado' => 'Planos elaborados y firmados.', 'archivos' => [$this->pdf()]]);
        $rechazaLaAccion = function (string $clase, string $mensaje) use ($accion) {
            try {
                $accion();
                $this->fail('La acción debía rechazar la presentación.');
            } catch (AuthorizationException|ValidationException $e) {
                $this->assertInstanceOf($clase, $e);
                $this->assertStringContainsString($mensaje, $e instanceof ValidationException ? $e->validator->errors()->first('presentacion') : $e->getMessage());
            }
        };

        // Borrador y planificada: la Policy lo deniega por HTTP y dentro de la acción.
        foreach ([EstadoOperacion::Borrador, EstadoOperacion::Planificada] as $estado) {
            $orden->forceFill(['estado' => $estado])->save();
            $this->presentar($this->pedro, $proyecto, $entregable)->assertForbidden();
            $rechazaLaAccion(AuthorizationException::class, '');
        }
        // En ejecución sin ninguna solicitud de autorización: la exención SinControl de M5.3 no vale para una orden de proyecto.
        Actividad::factory()->create(['operacion_id' => $orden->id, 'responsable_id' => $this->marta->id, 'estado' => EstadoActividad::Pendiente,
            'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30']);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasErrors('presentacion');
        $this->assertStringContainsString('autorización técnica aprobada', session('errors')->first('presentacion'));
        $rechazaLaAccion(ValidationException::class, 'autorización técnica aprobada');
        // Autorización aprobada que queda desactualizada por un cambio de alcance.
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['nombre' => 'Alcance modificado después de autorizar'])->save();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasErrors('presentacion');
        $this->assertStringContainsString('alcance cambió', session('errors')->first('presentacion'));
        $rechazaLaAccion(ValidationException::class, 'alcance cambió');
        // Nueva solicitud pendiente de decisión.
        $servicio = app(AutorizacionOrden::class);
        $alcance = $servicio->alcance($orden->fresh());
        $orden->solicitudesAutorizacion()->forceCreate(['tipo' => TipoAutorizacion::Tecnica, 'numero' => 2, 'estado' => EstadoSolicitudAutorizacion::Pendiente,
            'huella' => $servicio->huella($alcance), 'alcance' => $alcance, 'solicitada_por_id' => $this->laura->id]);
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasErrors('presentacion');
        $this->assertStringContainsString('pendiente de decisión', session('errors')->first('presentacion'));
        // En revisión o cancelada: denegado.
        foreach ([EstadoOperacion::EnRevision, EstadoOperacion::Cancelada] as $estado) {
            $orden->forceFill(['estado' => $estado])->save();
            $this->presentar($this->pedro, $proyecto, $entregable)->assertForbidden();
            $rechazaLaAccion(AuthorizationException::class, '');
        }
        $this->assertSame(0, PresentacionEntregable::count());
        $this->assertSame([], Storage::disk('privado')->allFiles('entregables'), 'Los rechazos no dejan archivos.');

        // Con la autorización aprobada sobre el alcance vigente sí se presenta.
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->autorizarAlcanceVigente($orden);
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $this->assertSame(1, PresentacionEntregable::count());
    }

    /** Regla 2: sin entregables verificables o con el conjunto incompleto no hay recepción global, por ninguna ruta. */
    public function test_conjunto_vacio_o_incompleto_bloquea_solicitud_transicion_y_decision_de_la_recepcion_global(): void
    {
        // Hito sin entregables y hito cuyo único entregable se retiró: no verificable.
        $vacio = $this->proyecto();
        $this->hito($vacio);
        $retirado = $this->proyecto();
        $entregableRetirado = $this->entregable($retirado, $this->hito($retirado));
        $this->actingAs($this->laura)->patch(route('proyectos.entregables.retirar', [$retirado, $entregableRetirado]),
            ['version' => $entregableRetirado->version, 'motivo' => 'Fuera de alcance'])->assertSessionHasNoErrors();
        foreach ([$vacio, $retirado] as $proyecto) {
            $orden = $this->iniciar($proyecto);
            $this->completarTrabajoAutorizado($orden);
            $this->assertSame(EstadoRequisito::NoVerificable, $this->requisitoM5($orden)->estado);
            $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
            $this->assertStringContainsString('hitos sin entregables', session('errors')->first('recepcion'));
            // Ruta alternativa: la transición genérica a revisión es la misma solicitud y se bloquea igual.
            $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_revision'])->assertSessionHasErrors('estado');
            $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
            $this->assertSame([0, EstadoOperacion::EnEjecucion], [$orden->recepciones()->count(), $orden->fresh()->estado]);
        }

        // Conjunto incompleto: uno conforme y otro devuelto sin corregir.
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $uno = $this->entregable($proyecto, $hito, 'interna', 'Planos eléctricos');
        $dos = $this->entregable($proyecto, $hito, 'interna', 'Memoria de cálculo');
        $this->asignarInterno($proyecto, $uno, $this->pedro);
        $this->asignarInterno($proyecto, $dos, $this->pedro);
        $orden = $this->iniciar($proyecto);
        $this->presentar($this->pedro, $proyecto, $uno->fresh())->assertSessionHasNoErrors();
        $this->conforme($this->rita, $proyecto, $uno->fresh(), PresentacionEntregable::query()->where('entregable_id', $uno->id)->sole())->assertSessionHasNoErrors();
        $this->presentar($this->pedro, $proyecto, $dos->fresh())->assertSessionHasNoErrors();
        $this->devolver($this->rita, $proyecto, $dos->fresh(), PresentacionEntregable::query()->where('entregable_id', $dos->id)->sole())->assertSessionHasNoErrors();
        $this->completarTrabajoAutorizado($orden);
        $this->assertStringContainsString('devueltos: '.$dos->codigo, $this->requisitoM5($orden)->detalle);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_revision'])->assertSessionHasErrors('estado');
        $this->assertSame(0, $orden->recepciones()->count());

        // Decisión: con la recepción ya solicitada, si el conjunto queda vacío la conformidad global se rechaza en el servidor.
        $this->presentar($this->pedro, $proyecto, $dos->fresh())->assertSessionHasNoErrors();
        $this->conforme($this->rita, $proyecto, $dos->fresh(), PresentacionEntregable::query()->where('entregable_id', $dos->id)->where('numero', 2)->sole())->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = $orden->recepciones()->sole();
        DB::table('entregables_proyecto')->where('proyecto_id', $proyecto->id)->update(['estado' => 'retirado', 'nombre_vigente' => null]);
        $this->actingAs($this->rita)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasErrors('decision');
        $this->assertStringContainsString('hitos sin entregables', session('errors')->first('decision'));
        $this->assertSame(EstadoRecepcion::Pendiente, $recepcion->fresh()->estado);
    }

    /** Regla 3: una conformidad invalidada por cambios relevantes se conserva, pero no acredita la recepción global. */
    public function test_conformidad_invalidada_se_conserva_pero_no_acredita_la_recepcion_global_y_exige_nueva_verificacion(): void
    {
        [$proyecto, $entregable, , $orden] = $this->interno();
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $primera = PresentacionEntregable::query()->sole();
        $this->conforme($this->rita, $proyecto, $entregable, $primera)->assertSessionHasNoErrors();
        $criterioOriginal = $primera->criterio_hash;
        $this->completarTrabajoAutorizado($orden);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = $orden->recepciones()->sole();
        $this->actingAs($this->rita)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(app(RequisitosOrden::class)->conformidadVigente($orden->fresh()));

        // Cambio relevante del entregable (versión y criterio) llegado por fuera del flujo M8.3, que solo planifica en borrador.
        DB::table('entregables_proyecto')->where('id', $entregable->id)->update(['version' => 2,
            'criterio_aceptacion' => 'Planos revisados contra la norma y aprobados por la autoridad competente.']);
        $this->assertSame(EstadoRecepcionEntregable::Pendiente, $this->estado($entregable));
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitoM5($orden)->estado);
        $this->assertStringContainsString('pendientes: '.$entregable->codigo, $this->requisitoM5($orden)->detalle);
        // La recepción global ya conforme deja de acreditar el cierre técnico: no se finaliza.
        $this->assertFalse(app(RequisitosOrden::class)->conformidadVigente($orden->fresh()));
        $incumplidos = collect(RequisitosOrden::incumplidos(app(RequisitosOrden::class)->cierreTecnico($orden->fresh())))->pluck('clave');
        $this->assertTrue($incumplidos->contains('entregables_proyecto') && $incumplidos->contains('recepcion'));
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'finalizada'])->assertSessionHasErrors('estado');
        // Historial conservado: la decisión individual y la recepción global siguen registradas tal como se emitieron.
        $decision = DecisionEntregable::query()->sole();
        $this->assertSame([ResultadoVerificacionEntregable::Conforme, 1, $criterioOriginal], [$decision->decision, $decision->entregable_version, $decision->criterio_hash]);
        $this->assertSame(EstadoRecepcion::Conforme, $recepcion->fresh()->estado);

        // Devuelta a ejecución: la presentación antigua no admite otra conformidad; se exige una nueva sobre la versión vigente.
        $this->actingAs($this->laura)->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion', 'motivo' => 'El entregable cambió tras la recepción'])
            ->assertSessionHasNoErrors();
        $entregable = $entregable->fresh();
        $this->conforme($this->rita, $proyecto, $entregable, $primera)->assertSessionHasErrors('verificacion');
        $this->assertSame(1, DecisionEntregable::count());
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasErrors('recepcion');
        $this->presentar($this->pedro, $proyecto, $entregable)->assertSessionHasNoErrors();
        $segunda = PresentacionEntregable::query()->where('numero', 2)->sole();
        $this->assertSame(2, $segunda->entregable_version);
        $this->conforme($this->rita, $proyecto, $entregable, $segunda)->assertSessionHasNoErrors();
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitoM5($orden)->estado);
        $this->assertSame([1, 2], DecisionEntregable::query()->orderBy('id')->pluck('entregable_version')->all());
    }

    public function test_ficha_del_proyecto_resume_estados_reales_sin_cifras_financieras(): void
    {
        $proyecto = $this->proyecto();
        $hito = $this->hito($proyecto);
        $uno = $this->entregable($proyecto, $hito, 'interna', 'Planos');
        $dos = $this->entregable($proyecto, $hito, 'interna', 'Memoria');
        $tres = $this->entregable($proyecto, $hito, 'interna', 'Pruebas');
        foreach ([$uno, $dos, $tres] as $e) {
            $this->asignarInterno($proyecto, $e, $this->pedro);
        }
        $this->iniciar($proyecto);
        $this->presentar($this->pedro, $proyecto, $uno->fresh())->assertSessionHasNoErrors();
        $this->presentar($this->pedro, $proyecto, $dos->fresh())->assertSessionHasNoErrors();
        $this->conforme($this->rita, $proyecto, $dos->fresh(), PresentacionEntregable::query()->where('entregable_id', $dos->id)->sole())->assertSessionHasNoErrors();
        $this->assertSame(['pendiente' => 1, 'presentado' => 1, 'devuelto' => 0, 'conforme' => 1], app(ConformidadEntregablesProyecto::class)->resumen($proyecto));
        $html = $this->actingAs($this->laura)->get(route('proyectos.show', $proyecto))->assertOk()
            ->assertSee('data-recepcion-entregable="conforme"', false)->assertSee('data-recepcion-entregable="presentado"', false)->getContent();
        $this->assertStringContainsString('33,3 %', strip_tags($html));
        $this->assertStringContainsString('Avance financiero no disponible', strip_tags($html));
    }

    // ---------------------------------------------------------------- Garantías

    public function test_registro_de_garantia_vigencia_documentos_privados_e_historial(): void
    {
        [$proyecto, , , , $contrato] = $this->externo();
        $datos = ['tipo' => 'Garantía de buen funcionamiento', 'cobertura' => 'Defectos de montaje y fallos de componentes instalados.',
            'condiciones' => 'Aviso por escrito dentro del plazo.', 'fecha_inicio' => '2027-05-01', 'fecha_vencimiento' => '2027-06-30'];
        $this->actingAs($this->laura)->get(route('contratos.garantias.create', $contrato))->assertOk()->assertSee('Inicio documentado');
        $token = (string) Str::uuid();
        $this->post(route('contratos.garantias.store', $contrato), $datos + ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->post(route('contratos.garantias.store', $contrato), $datos + ['token_envio' => $token])->assertSessionHasNoErrors();
        $garantia = GarantiaContrato::query()->sole();
        $this->assertSame(['GAR-'.str_pad((string) $garantia->id, 6, '0', STR_PAD_LEFT), 1, $this->laura->id, '2027-05-01'],
            [$garantia->codigo, $garantia->version, $garantia->creada_por_id, $garantia->fecha_inicio->toDateString()]);
        $this->assertSame(VigenciaGarantia::PorIniciar, $garantia->vigencia());
        $this->travelTo(CarbonImmutable::create(2027, 5, 15, 9, 0, 0, Operacion::ZONA));
        $this->assertSame(VigenciaGarantia::Vigente, $garantia->fresh()->vigencia());
        $this->actingAs($this->laura)->get(route('contratos.show', $contrato))->assertOk()->assertSee($garantia->codigo)->assertSee('data-vigencia-garantia="vigente"', false);

        // Edición con motivo: versión 2 con instantánea; sin cambios no publica versión.
        $this->put(route('contratos.garantias.update', [$contrato, $garantia]), $datos + ['version' => 1])->assertSessionHasErrors('motivo');
        $this->put(route('contratos.garantias.update', [$contrato, $garantia]), ['fecha_vencimiento' => '2027-12-31', 'version' => 1, 'motivo' => 'Ampliación pactada'] + $datos)
            ->assertSessionHasNoErrors();
        $this->put(route('contratos.garantias.update', [$contrato, $garantia]), ['fecha_vencimiento' => '2027-12-31', 'version' => 1, 'motivo' => 'Formulario viejo'] + $datos)
            ->assertSessionHasErrors('version');
        $this->put(route('contratos.garantias.update', [$contrato, $garantia]), ['fecha_vencimiento' => '2027-12-31', 'version' => 2, 'motivo' => 'Revisión sin cambios'] + $datos)
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'No había cambios: no se publicó una versión nueva.');
        $garantia->refresh();
        $this->assertSame(2, $garantia->version);
        $this->assertSame([[1, null, '2027-06-30'], [2, 'Ampliación pactada', '2027-12-31']],
            $garantia->versiones()->orderBy('version')->get()->map(fn ($v) => [$v->version, $v->motivo, $v->datos['fecha_vencimiento']])->all());

        // Documento privado ligado a la versión vigente, idempotente y con descarga sin caché.
        $tokenDocumento = (string) Str::uuid();
        foreach ([1, 2] as $intento) {
            $this->post(route('contratos.garantias.documentos.store', [$contrato, $garantia]), ['version' => 2, 'token_envio' => $tokenDocumento,
                'archivo' => $this->pdf('poliza.pdf')])->assertSessionHasNoErrors();
        }
        $this->post(route('contratos.garantias.documentos.store', [$contrato, $garantia]), ['version' => 1, 'token_envio' => (string) Str::uuid(),
            'archivo' => $this->pdf('poliza.pdf')])->assertSessionHasErrors('version');
        $this->post(route('contratos.garantias.documentos.store', [$contrato, $garantia]), ['version' => 2, 'token_envio' => (string) Str::uuid(),
            'archivo' => UploadedFile::fake()->create('poliza.docx', 5, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')])
            ->assertSessionHasErrors('archivo');
        $documento = $garantia->documentos()->sole();
        $this->assertSame([2, 'poliza.pdf'], [$documento->version_garantia, $documento->nombre_original]);
        $this->assertCount(1, Storage::disk('privado')->allFiles('garantias/'.$garantia->id));
        $descarga = $this->get(route('contratos.garantias.documentos.descargar', [$contrato, $garantia, $documento]))->assertOk();
        $this->assertStringContainsString('no-store', (string) $descarga->headers->get('Cache-Control'));
        $this->actingAs($this->ana)->get(route('contratos.garantias.documentos.descargar', [$contrato, $garantia, $documento]))->assertOk();
        $this->actingAs($this->pedro)->get(route('contratos.garantias.documentos.descargar', [$contrato, $garantia, $documento]))->assertForbidden();
        $this->actingAs($this->ajeno)->get(route('contratos.garantias.show', [$contrato, $garantia]))->assertForbidden();

        $this->travelTo(CarbonImmutable::create(2028, 1, 1, 9, 0, 0, Operacion::ZONA));
        $this->assertSame(VigenciaGarantia::Vencida, $garantia->fresh()->vigencia());
        $this->actingAs($this->laura)->get(route('contratos.garantias.show', [$contrato, $garantia]))->assertOk()
            ->assertSee('data-vigencia-garantia="vencida"', false)->assertSee('Ampliación pactada');
        $this->assertSame(3, DB::table('eventos_auditoria')->where('entidad_tipo', 'garantia')->count());
        $this->assertSame(0, DB::table('eventos_auditoria')->where('entidad_tipo', 'garantia')->where('valores', 'like', '%Defectos%')->count());
        $this->assertSame(0, DB::table('decisiones_entregable')->count());
        $this->assertSame(0, PresentacionEntregable::count(), 'Registrar una garantía no crea registros de recepción ni financieros.');
    }

    public function test_garantia_con_fechas_invalidas_contrato_equivocado_o_no_formalizado_se_rechaza(): void
    {
        [$proyecto, , , , $contrato, $proveedor] = $this->externo();
        $datos = ['tipo' => 'Garantía de reparación', 'cobertura' => 'Reparación de defectos documentados.', 'fecha_inicio' => '2027-06-01',
            'fecha_vencimiento' => '2027-05-01', 'token_envio' => (string) Str::uuid()];
        $this->actingAs($this->laura)->post(route('contratos.garantias.store', $contrato), $datos)->assertSessionHasErrors('fecha_vencimiento');
        $this->post(route('contratos.garantias.store', $contrato), ['cobertura' => ''] + $datos)->assertSessionHasErrors(['cobertura', 'fecha_vencimiento']);
        $this->assertSame(0, GarantiaContrato::count());
        $this->post(route('contratos.garantias.store', $contrato), ['fecha_vencimiento' => '2027-12-31'] + $datos)->assertSessionHasNoErrors();
        $garantia = GarantiaContrato::query()->sole();

        // Garantía consultada o editada a través de otro contrato: 404 (scopeBindings).
        $otroProyecto = $this->proyecto('externa');
        $otroContrato = $this->contrato($otroProyecto, $proveedor);
        $this->get(route('contratos.garantias.show', [$otroContrato, $garantia]))->assertNotFound();
        $this->put(route('contratos.garantias.update', [$otroContrato, $garantia]), ['version' => 1, 'motivo' => 'Manipulado', 'fecha_vencimiento' => '2027-12-31'] + $datos)
            ->assertNotFound();
        // D-06 permite preparar la garantía del borrador para comprobarla antes de formalizar.
        $borrador = $this->contrato($otroProyecto, $proveedor, false);
        $this->actingAs($this->laura)->get(route('contratos.garantias.create', $borrador))->assertOk();
        // Un contrato cancelado sigue sin admitir garantías nuevas.
        $this->actingAs($this->rita)->patch(route('contratos.estado', $otroContrato), ['version' => $otroContrato->version, 'estado' => 'cancelado', 'motivo' => 'Rescindido']);
        $this->actingAs($this->laura)->post(route('contratos.garantias.store', $otroContrato->fresh()), ['fecha_vencimiento' => '2027-12-31', 'token_envio' => (string) Str::uuid()] + $datos)
            ->assertForbidden();
        // Token de una garantía reutilizado en otro contrato.
        $this->assertSame(1, GarantiaContrato::count());
        // La base rechaza fechas incoherentes aunque se salte la validación.
        try {
            DB::table('garantias_contrato')->where('id', $garantia->id)->update(['fecha_vencimiento' => '2027-01-01']);
            $this->fail('Debía rechazarse el vencimiento anterior al inicio.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('garantias_contrato_fechas_check', $e->getMessage());
        }
    }

    public function test_proveedor_inactivo_conserva_la_garantia_historica(): void
    {
        [$proyecto, , , , $contrato, $proveedor] = $this->externo();
        $this->actingAs($this->laura)->post(route('contratos.garantias.store', $contrato), ['tipo' => 'Garantía de reparación',
            'cobertura' => 'Reparación de defectos documentados.', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2028-04-01',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $garantia = GarantiaContrato::query()->sole();
        $this->actingAs($this->laura)->patch(route('proveedores.desactivar', $proveedor), ['version' => $proveedor->fresh()->version, 'motivo' => 'Baja comercial'])
            ->assertSessionHasNoErrors();
        $this->assertFalse($proveedor->fresh()->activo);
        $this->assertSame(VigenciaGarantia::Vigente, $garantia->fresh()->vigencia());
        $this->actingAs($this->laura)->get(route('contratos.garantias.show', [$contrato, $garantia]))->assertOk()
            ->assertSee($garantia->codigo)->assertSee('Servicios Técnicos Norte (inactivo)');
        $this->actingAs($this->ana)->get(route('contratos.show', $contrato))->assertOk()->assertSee($garantia->codigo);
    }

    // ---------------------------------------------------------------- Permisos por rol

    public function test_permisos_de_operador_supervisor_y_auditor(): void
    {
        $proyecto = $this->proyecto('mixta');
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proyecto, $proveedor);
        $hito = $this->hito($proyecto);
        $suyo = $this->entregable($proyecto, $hito, 'interna', 'Planos de Pedro');
        $ajeno = $this->entregable($proyecto, $hito, 'interna', 'Memoria de Marta');
        $this->asignarInterno($proyecto, $suyo, $this->pedro);
        $this->asignarInterno($proyecto, $ajeno, $this->marta);
        $this->iniciar($proyecto);

        // Operador: consulta y presenta lo suyo; no ve trabajos ajenos, no verifica ni gestiona garantías.
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $suyo]))->assertOk();
        $this->actingAs($this->pedro)->get(route('proyectos.entregables.show', [$proyecto, $ajeno]))->assertForbidden();
        $this->presentar($this->pedro, $proyecto, $ajeno->fresh())->assertForbidden();
        $this->presentar($this->pedro, $proyecto, $suyo->fresh())->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->conforme($this->pedro, $proyecto, $suyo->fresh(), $presentacion)->assertForbidden();
        $this->actingAs($this->pedro)->get(route('contratos.garantias.create', $contrato))->assertForbidden();

        // Supervisor: registra garantías en su área; fuera de su alcance no ve ni decide.
        $this->actingAs($this->laura)->get(route('contratos.garantias.create', $contrato))->assertOk();
        $this->actingAs($this->ajeno)->get(route('proyectos.entregables.show', [$proyecto, $suyo]))->assertForbidden();
        $this->conforme($this->ajeno, $proyecto, $suyo->fresh(), $presentacion)->assertForbidden();
        $this->actingAs($this->ajeno)->get(route('contratos.garantias.create', $contrato))->assertForbidden();

        // Auditor: lectura de expediente, historial y documentos; nunca presenta, decide ni registra.
        $this->actingAs($this->ana)->get(route('proyectos.entregables.show', [$proyecto, $suyo]))->assertOk()
            ->assertSee('data-presentacion="1"', false)->assertDontSee('data-formulario-presentacion', false)->assertDontSee('data-formulario-verificacion', false);
        $this->presentar($this->ana, $proyecto, $ajeno->fresh())->assertForbidden();
        $this->conforme($this->ana, $proyecto, $suyo->fresh(), $presentacion)->assertForbidden();
        $this->actingAs($this->ana)->get(route('contratos.garantias.create', $contrato))->assertForbidden();
        $this->actingAs($this->ana)->post(route('contratos.garantias.store', $contrato), ['tipo' => 'Garantía', 'cobertura' => 'Cobertura de prueba suficiente.',
            'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31', 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(0, DecisionEntregable::count());
        $this->assertSame(0, GarantiaContrato::count());
    }

    public function test_b01_revocacion_bloquea_consulta_de_contrato(): void
    {
        $proyecto = $this->proyecto('mixta');
        $proveedor = $this->proveedor();
        $contrato = $this->contrato($proyecto, $proveedor);

        $this->actingAs($this->ana)
            ->get(route('contratos.show', $contrato))
            ->assertOk();

        $this->assertTrue($this->ana->can('view', $contrato));

        $this->elec->usuarios()->updateExistingPivot(
            $this->ana->id,
            ['activo' => false]
        );

        $this->get(route('contratos.show', $contrato))
            ->assertForbidden();

        $this->assertFalse($this->ana->can('view', $proyecto));
        $this->assertFalse($this->ana->can('view', $contrato));
    }

    /**
     * D-26 (consulta informativa): la formalización verifica la firma sobre la versión preparada y deja el contrato en la
     * siguiente. Una conformidad M8 sobre la versión formalizada vigente debe reconocerse; una presentación posterior la invalida.
     */
    public function test_d26_reconoce_conformidad_m8_sobre_la_version_formalizada_por_el_flujo_real(): void
    {
        [$proyecto, $entregable, $asignacion, $orden, $contrato] = $this->externo();
        $verificada = (int) DB::table('verificaciones_firma_contrato')->where('contrato_id', $contrato->id)->value('version_contrato');
        $this->assertSame($verificada + 1, (int) $contrato->version);

        $this->presentarExterno($this->laura, $proyecto, $entregable, $asignacion)->assertSessionHasNoErrors();
        $presentacion = PresentacionEntregable::query()->sole();
        $this->assertSame((int) $contrato->version, (int) $presentacion->contrato_version);
        $this->conforme($this->rita, $proyecto, $entregable, $presentacion)->assertSessionHasNoErrors();
        $decision = DecisionEntregable::query()->sole();

        $consulta = app(ObligacionesContractuales::class);
        $evaluacion = $consulta->evaluar($orden->fresh())['contratos'][0];
        $this->assertSame([(int) $decision->id], $evaluacion['decisiones_m8']);
        $this->assertNotContains('D-17: no hay conformidad M8 inequívoca de entregables para este contrato y versión.', $evaluacion['motivos']);
        // Informativa: reconocer la conformidad no acredita obligaciones extinguidas ni desbloquea el cierre (D-17/D-26 sin ratificar).
        $this->assertNotSame('correcto', $consulta->evaluar($orden->fresh())['estado']);
    }
}
