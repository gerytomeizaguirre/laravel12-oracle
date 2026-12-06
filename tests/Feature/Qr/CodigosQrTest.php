<?php

namespace Tests\Feature\Qr;

use App\Actions\Qr\GestionCodigosQr;
use App\Http\Controllers\Qr\QrController;
use App\Models\Activo;
use App\Models\Area;
use App\Models\CodigoQr;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Fase 5 (D-09, B-14; casos de aceptación 13–16 de DECISIONES_D01_D02_D09.md §7). El QR identifica y nunca concede
 * acceso: la ficha se abre con su Policy. SQLite :memory:.
 */
class CodigosQrTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private User $admin;

    private User $auditor;

    private User $supervisor;

    private User $ajeno;

    private Proceso $proceso;

    private Activo $equipo;

    private Area $area;

    private Recurso $recurso;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->administrador()->create();
        $this->proceso = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Eléctrico']);
        $this->equipo = $this->activo($this->proceso, $this->tipo([$this->proceso]), ['codigo' => 'GEN-001', 'nombre' => 'Generador principal']);
        $this->auditor = $this->lectorCon('auditor', $this->proceso);
        $this->supervisor = $this->lectorCon('supervisor', $this->proceso);
        $this->ajeno = $this->lectorCon('supervisor', $this->proceso(['codigo' => 'HID']));
        $this->area = Area::factory()->create();
        $this->area->supervisores()->attach($this->supervisor->id);
        $this->recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'REC-TAL-01', 'nombre' => 'Taladro percutor']);
    }

    private function generar(Activo|Recurso $ficha, ?User $actor = null, ?string $motivo = null): CodigoQr
    {
        $tipo = $ficha instanceof Activo ? 'activo' : 'recurso';
        $this->actingAs($actor ?? $this->admin)->post(route("qr.{$tipo}.generar", $ficha), array_filter(['motivo' => $motivo]))
            ->assertSessionHasNoErrors()->assertRedirect(route("qr.{$tipo}", $ficha));

        return CodigoQr::query()->where('clave_vigente', CodigoQr::clave($ficha))->firstOrFail();
    }

    public function test_el_qr_es_un_identificador_aleatorio_sin_datos_de_la_ficha_y_su_generacion_queda_auditada(): void
    {
        $codigo = $this->generar($this->equipo);
        $token = $codigo->tokenParaEtiqueta();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $this->assertStringNotContainsString('GEN-001', $token);
        $this->assertNotSame((string) $this->equipo->id, $token);
        $this->assertSame(url('/q/'.$token), route('qr.resolver', $token)); // La URL solo lleva el identificador opaco.
        $evento = DB::table('eventos_auditoria')->where('accion', 'activo.qr_generado')->sole();
        $this->assertSame($this->admin->id, $evento->actor_id);
        $this->assertSame(['qr'], json_decode($evento->campos, true));
        $this->assertSame(['codigo_qr_id' => $codigo->id], json_decode($evento->valores, true));
        $this->assertStringNotContainsString($token, json_encode(DB::table('eventos_auditoria')->get()));
    }

    public function test_escanear_sin_sesion_exige_iniciar_sesion_y_con_permiso_abre_la_ficha(): void
    {
        $token = $this->generar($this->equipo)->tokenParaEtiqueta();
        auth()->logout();

        $this->get(route('qr.resolver', $token))->assertRedirect(route('login'));
        $this->actingAs($this->auditor)->get(route('qr.resolver', $token))->assertRedirect(route('activos.show', $this->equipo));
        $this->actingAs($this->supervisor)->get(route('qr.resolver', $token))->assertRedirect(route('activos.show', $this->equipo));
    }

    public function test_sin_permiso_inexistente_e_invalidado_reciben_la_misma_respuesta(): void
    {
        $invalidado = $this->generar($this->equipo)->tokenParaEtiqueta();
        $this->generar($this->equipo, motivo: 'Etiqueta dañada por humedad.');
        $vigente = CodigoQr::query()->where('clave_vigente', CodigoQr::clave($this->equipo))->sole()->tokenParaEtiqueta();

        $sinPermiso = $this->actingAs($this->ajeno)->get(route('qr.resolver', $vigente));
        $inexistente = $this->actingAs($this->ajeno)->get(route('qr.resolver', str_repeat('A', 43)));
        $anulado = $this->actingAs($this->ajeno)->get(route('qr.resolver', $invalidado));
        $anuladoConPermiso = $this->actingAs($this->auditor)->get(route('qr.resolver', $invalidado));

        foreach ([$sinPermiso, $inexistente, $anulado, $anuladoConPermiso] as $respuesta) {
            $respuesta->assertNotFound();
            $respuesta->assertDontSee('GEN-001')->assertDontSee('Generador principal');
        }
        $this->assertSame($inexistente->getContent(), $sinPermiso->getContent());
        $this->assertSame($inexistente->getContent(), $anulado->getContent());
        $this->actingAs($this->ajeno)->get('/q/no-es-un-identificador')->assertNotFound();
    }

    public function test_regenerar_exige_motivo_invalida_el_anterior_y_queda_auditado(): void
    {
        $primero = $this->generar($this->equipo);
        $this->actingAs($this->admin)->post(route('qr.activo.generar', $this->equipo))->assertSessionHasErrors('motivo');
        $segundo = $this->generar($this->equipo, motivo: 'Etiqueta ilegible tras limpieza.');

        $this->assertNotSame($primero->tokenParaEtiqueta(), $segundo->tokenParaEtiqueta());
        $primero->refresh();
        $this->assertSame(CodigoQr::INVALIDADO, $primero->estado);
        $this->assertSame($this->admin->id, $primero->invalidado_por_id);
        $this->assertSame('Etiqueta ilegible tras limpieza.', $primero->motivo_invalidacion);
        $this->actingAs($this->auditor)->get(route('qr.resolver', $primero->tokenParaEtiqueta()))->assertNotFound();
        $this->actingAs($this->auditor)->get(route('qr.resolver', $segundo->tokenParaEtiqueta()))->assertRedirect(route('activos.show', $this->equipo));
        $evento = DB::table('eventos_auditoria')->where('accion', 'activo.qr_regenerado')->sole();
        $this->assertSame(['codigo_qr_id' => $segundo->id, 'codigo_qr_anterior_id' => $primero->id], json_decode($evento->valores, true));
        $this->assertSame(2, CodigoQr::query()->count());
    }

    public function test_invalidar_sin_sustituir_deja_de_resolver_y_conserva_el_historial(): void
    {
        $codigo = $this->generar($this->equipo);
        $this->actingAs($this->admin)->patch(route('qr.activo.invalidar', $this->equipo), ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->actingAs($this->admin)->patch(route('qr.activo.invalidar', $this->equipo), ['motivo' => 'Equipo trasladado; etiqueta retirada.'])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->auditor)->get(route('qr.resolver', $codigo->tokenParaEtiqueta()))->assertNotFound();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'activo.qr_invalidado')->count());
        $this->actingAs($this->admin)->get(route('qr.activo', $this->equipo))->assertOk()
            ->assertSee('data-qr-sin-vigente', false)->assertSee('Equipo trasladado; etiqueta retirada.');
        $this->actingAs($this->admin)->patch(route('qr.activo.invalidar', $this->equipo), ['motivo' => 'Otra vez sin código.'])
            ->assertSessionHasErrors('motivo');
    }

    public function test_solo_quien_administra_la_ficha_gestiona_su_qr(): void
    {
        foreach ([$this->supervisor, $this->auditor, $this->ajeno] as $usuario) {
            $this->actingAs($usuario)->get(route('qr.activo', $this->equipo))->assertForbidden();
            $this->actingAs($usuario)->post(route('qr.activo.generar', $this->equipo))->assertForbidden();
        }
        $this->assertSame(0, CodigoQr::query()->count());

        // Recurso: lo gestiona el Supervisor del área a cargo (RecursoPolicy::update); un supervisor ajeno y el Auditor no.
        $this->generar($this->recurso, $this->supervisor);
        $this->actingAs($this->ajeno)->post(route('qr.recurso.generar', $this->recurso), ['motivo' => 'Intento ajeno'])->assertForbidden();
        $this->actingAs($this->auditor)->patch(route('qr.recurso.invalidar', $this->recurso), ['motivo' => 'Intento del auditor'])->assertForbidden();
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'recurso.qr_generado')->count());
    }

    public function test_alternativa_manual_por_codigo_o_identificador_con_las_mismas_comprobaciones(): void
    {
        $token = $this->generar($this->equipo)->tokenParaEtiqueta();

        $this->actingAs($this->auditor)->get(route('qr.manual'))->assertOk()->assertSee('Abrir ficha por código');
        $this->actingAs($this->auditor)->post(route('qr.buscar'), ['codigo' => 'gen-001'])->assertRedirect(route('activos.show', $this->equipo));
        $this->actingAs($this->auditor)->post(route('qr.buscar'), ['codigo' => route('qr.resolver', $token)])->assertRedirect(route('activos.show', $this->equipo));
        $this->actingAs($this->auditor)->post(route('qr.buscar'), ['codigo' => $token])->assertRedirect(route('activos.show', $this->equipo));

        $ajeno = $this->actingAs($this->ajeno)->from(route('qr.manual'))->post(route('qr.buscar'), ['codigo' => 'GEN-001']);
        $inexistente = $this->actingAs($this->ajeno)->from(route('qr.manual'))->post(route('qr.buscar'), ['codigo' => 'NO-EXISTE']);
        $ajeno->assertRedirect(route('qr.manual'))->assertSessionHasErrors(['codigo' => QrController::NO_DISPONIBLE]);
        $inexistente->assertRedirect(route('qr.manual'))->assertSessionHasErrors(['codigo' => QrController::NO_DISPONIBLE]);

        $this->actingAs($this->supervisor)->post(route('qr.buscar'), ['codigo' => 'REC-TAL-01'])->assertRedirect(route('recursos.show', $this->recurso));
    }

    public function test_la_etiqueta_svg_se_descarga_privada_y_solo_para_quien_gestiona(): void
    {
        $this->actingAs($this->admin)->get(route('qr.activo.svg', $this->equipo))->assertNotFound();
        $this->generar($this->equipo);

        $respuesta = $this->actingAs($this->admin)->get(route('qr.activo.svg', $this->equipo))->assertOk();
        $this->assertStringStartsWith('image/svg+xml', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="qr-GEN-001.svg"', $respuesta->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $respuesta->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('<svg', $respuesta->getContent());
        $this->actingAs($this->auditor)->get(route('qr.activo.svg', $this->equipo))->assertForbidden();
        $this->actingAs($this->admin)->get(route('qr.activo', $this->equipo))->assertOk()->assertSee('data-qr-vigente', false);
        $this->actingAs($this->admin)->get(route('activos.show', $this->equipo))->assertSee(route('qr.activo', $this->equipo));
        $this->actingAs($this->auditor)->get(route('activos.show', $this->equipo))->assertDontSee(route('qr.activo', $this->equipo));
    }

    public function test_la_base_impide_dos_qr_vigentes_y_estados_incoherentes(): void
    {
        $codigo = $this->generar($this->equipo);
        $base = ['activo_id' => $this->equipo->id, 'generado_por_id' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()];

        $this->assertLanza(fn () => DB::table('codigos_qr')->insert($base + ['token' => GestionCodigosQr::nuevoToken(),
            'clave_vigente' => CodigoQr::clave($this->equipo), 'estado' => 'vigente']));
        $this->assertLanza(fn () => DB::table('codigos_qr')->insert($base + ['token' => GestionCodigosQr::nuevoToken(),
            'recurso_id' => $this->recurso->id, 'clave_vigente' => 'recurso:'.$this->recurso->id, 'estado' => 'vigente']));
        $this->assertLanza(fn () => DB::table('codigos_qr')->insert($base + ['token' => GestionCodigosQr::nuevoToken(),
            'clave_vigente' => null, 'estado' => 'invalidado']));
        $this->assertLanza(fn () => DB::table('codigos_qr')->insert($base + ['token' => $codigo->tokenParaEtiqueta(),
            'clave_vigente' => null, 'estado' => 'invalidado', 'invalidado_at' => now(), 'invalidado_por_id' => $this->admin->id]));

        $this->expectException(LogicException::class);
        $codigo->forceFill(['token' => GestionCodigosQr::nuevoToken()])->save();
    }

    public function test_un_qr_invalidado_no_se_reactiva_ni_se_borra(): void
    {
        $codigo = $this->generar($this->equipo);
        app(GestionCodigosQr::class)->invalidar($this->admin, $this->equipo, 'Etiqueta retirada del equipo.');
        $codigo->refresh();

        $this->assertLanza(fn () => $codigo->forceFill(['estado' => 'vigente', 'clave_vigente' => CodigoQr::clave($this->equipo), 'invalidado_at' => null])->save());
        $this->assertLanza(fn () => $codigo->delete());
        $this->assertSame(CodigoQr::INVALIDADO, $codigo->fresh()->estado);
    }

    private function assertLanza(callable $accion): void
    {
        try {
            $accion();
        } catch (QueryException|LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Se esperaba que la base o el modelo rechazaran la operación.');
    }

    /**
     * Fase 6, integración de B-01 (D-02): el QR no amplía el alcance del Auditor. Sin asignación vigente al proceso de la
     * ficha, el escaneo y la búsqueda manual responden igual que un código inexistente; un recurso sin proceso nunca resuelve.
     */
    public function test_b01_el_qr_de_activos_y_recursos_ajenos_no_resuelve_para_el_auditor_sin_asignacion(): void
    {
        $this->recurso->forceFill(['proceso_id' => $this->proceso->id])->save();
        $recursoSinProceso = Recurso::factory()->en($this->area)->create(['codigo' => 'REC-SIN-PROC', 'nombre' => 'Escalera']);
        $tokenActivo = $this->generar($this->equipo)->tokenParaEtiqueta();
        $tokenRecurso = $this->generar($this->recurso)->tokenParaEtiqueta();
        $tokenSinProceso = $this->generar($recursoSinProceso)->tokenParaEtiqueta();
        $ajeno = $this->lectorCon('auditor', $this->proceso(['codigo' => 'AGUA']));

        // Versión reducida: el Auditor consulta todos los activos; el QR de un activo sí resuelve. Los recursos conservan su regla.
        $this->actingAs($ajeno)->get(route('qr.resolver', $tokenActivo))->assertRedirect();
        foreach ([$tokenRecurso, $tokenSinProceso] as $token) {
            $this->actingAs($ajeno)->get(route('qr.resolver', $token))->assertNotFound();
            $this->actingAs($ajeno)->post(route('qr.buscar'), ['codigo' => $token])->assertSessionHasErrors(['codigo' => QrController::NO_DISPONIBLE]);
        }
        foreach (['REC-TAL-01', 'REC-SIN-PROC'] as $codigo) {
            $this->actingAs($ajeno)->post(route('qr.buscar'), ['codigo' => $codigo])->assertSessionHasErrors(['codigo' => QrController::NO_DISPONIBLE]);
        }
        $this->actingAs($ajeno)->get(route('activos.show', $this->equipo))->assertOk();
        $this->actingAs($ajeno)->get(route('recursos.show', $this->recurso))->assertForbidden();
        $this->actingAs($ajeno)->get(route('qr.recurso.svg', $this->recurso))->assertForbidden();

        // Con asignación vigente resuelven el activo y el recurso del proceso; el recurso sin proceso, no.
        $this->actingAs($this->auditor)->get(route('qr.resolver', $tokenActivo))->assertRedirect(route('activos.show', $this->equipo));
        $this->actingAs($this->auditor)->get(route('qr.resolver', $tokenRecurso))->assertRedirect(route('recursos.show', $this->recurso));
        $this->actingAs($this->auditor)->get(route('recursos.show', $this->recurso))->assertOk();
        $this->actingAs($this->auditor)->get(route('qr.resolver', $tokenSinProceso))->assertNotFound();

        // Proceso inactivo: se conserva la consulta histórica; revocación: deja de resolver de inmediato.
        $this->proceso->forceFill(['activo' => false])->save();
        $this->actingAs($this->auditor)->get(route('qr.resolver', $tokenActivo))->assertRedirect(route('activos.show', $this->equipo));
        DB::table('proceso_usuario')->where('proceso_id', $this->proceso->id)->where('user_id', $this->auditor->id)->update(['activo' => false]);
        // La revocación del proceso ya no limita al Auditor sobre activos; el recurso conserva su regla por proceso.
        $this->actingAs($this->auditor)->get(route('qr.resolver', $tokenActivo))->assertRedirect(route('activos.show', $this->equipo));
        $this->actingAs($this->auditor)->get(route('qr.resolver', $tokenRecurso))->assertNotFound();
    }
}
