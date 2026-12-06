<?php

namespace Tests\Feature\Proyectos;

use App\Contracts\Proyectos\ControlPreparacionProyecto;
use App\Enums\EstadoActividad;
use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Models\Actividad;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionProyecto;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * Fase 2: proyectos internos, externos y mixtos. Justificación de la ejecución mixta (borrador, planificación, inicio y
 * proyectos históricos), distribución de responsabilidades y permisos por rol y área. SQLite :memory:.
 */
class ProyectosHibridosFase2Test extends TestCase
{
    use ContextoCatalogo, ContratacionD06ParaPruebas, RefreshDatabase;

    private const JUSTIFICACION = 'El personal institucional planifica, configura y supervisa; una empresa externa instala estructuras y cableado.';

    private User $admin;

    private User $laura;

    private User $responsableContractual;

    private User $pedro;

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
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->laura, $this->responsableContractual, $this->pedro, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $otraArea->id]);
        $otraArea->supervisores()->attach($this->ajeno->id);
        $hidro->usuarios()->attach($this->ajeno, ['activo' => true]);
    }

    private function datos(string $modalidad, array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Red de datos '.Str::random(4), 'objetivo' => 'Ampliar la red de datos del edificio administrativo.',
            'alcance' => 'Diseño, cableado estructurado, configuración y pruebas.', 'modalidad' => $modalidad,
            'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30',
            'token_envio' => (string) Str::uuid(),
        ];
    }

    private function proyecto(string $modalidad, array $cambios = []): Proyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.store'), $this->datos($modalidad, $cambios))->assertSessionHasNoErrors();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function hito(Proyecto $proyecto): HitoProyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), [
            'nombre' => 'Instalación '.Str::random(3), 'resultado_esperado' => 'Red instalada y probada.', 'descripcion' => '',
            'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-05-20', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return HitoProyecto::query()->latest('id')->firstOrFail();
    }

    private function entregable(Proyecto $proyecto, HitoProyecto $hito, string $tipo, string $nombre): EntregableProyecto
    {
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hito]), [
            'nombre' => $nombre, 'descripcion' => 'Descripción de '.$nombre.' para la distribución.',
            'criterio_aceptacion' => 'Aceptado por la coordinación sin observaciones.', 'fecha_comprometida' => '2027-05-10',
            'tipo_ejecucion' => $tipo, 'actividad_id' => '', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return EntregableProyecto::query()->latest('id')->firstOrFail();
    }

    private function asignar(Proyecto $proyecto, EntregableProyecto $entregable, array $datos): void
    {
        $this->actingAs($this->laura)->post(route('proyectos.asignaciones.store', [$proyecto, $entregable]), $datos + [
            'token_envio' => (string) Str::uuid(), 'responsabilidad' => 'Ejecutar el entregable comprometido.',
        ])->assertSessionHasNoErrors();
    }

    private function contrato(Proyecto $proyecto, Proveedor $proveedor): Contrato
    {
        $this->actingAs($this->laura)->post(route('contratos.store', $proyecto), [
            'referencia' => 'REF-'.Str::random(6), 'objeto' => 'Cableado estructurado', 'alcance' => 'Tendido y certificación del cableado.',
            'valor' => '1000.00', 'moneda' => 'HNL', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31',
            'proveedor_ids' => [$proveedor->id], 'token_envio' => (string) Str::uuid(), 'requiere_garantia' => false,
        ])->assertSessionHasNoErrors();
        $contrato = Contrato::query()->latest('id')->firstOrFail();
        $this->formalizarContratoParaPrueba($this->laura, $this->responsableContractual, $contrato, '2027-04-02');

        return $contrato->fresh();
    }

    private function planificar(Proyecto $proyecto)
    {
        Actividad::factory()->create(['operacion_id' => $proyecto->operacion_id, 'responsable_id' => $this->pedro->id,
            'estado' => EstadoActividad::Pendiente, 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30']);

        return $this->actingAs($this->laura)->patch(route('operaciones.estado', $proyecto->operacion_id), ['estado' => 'planificada', 'motivo' => '']);
    }

    private function requisitos(Proyecto $proyecto)
    {
        return collect(app(ControlPreparacionProyecto::class)->requisitos($proyecto->fresh()))->keyBy('clave');
    }

    // ---------------------------------------------------------------- Modalidades y justificación

    public function test_crea_proyectos_interno_externo_y_mixto_sin_exigir_contrato_al_interno(): void
    {
        $interno = $this->proyecto('interna', ['justificacion_mixta' => 'Texto que no aplica a un proyecto interno y se ignora.']);
        $externo = $this->proyecto('externa');
        $mixto = $this->proyecto('mixta', ['justificacion_mixta' => '   '.self::JUSTIFICACION.'  ']);

        $this->assertNull($interno->justificacion_mixta);
        $this->assertNull($externo->justificacion_mixta);
        $this->assertSame(self::JUSTIFICACION, $mixto->justificacion_mixta);
        $this->assertSame(self::JUSTIFICACION, VersionProyecto::query()->where('proyecto_id', $mixto->id)->sole()->justificacion_mixta);
        // Interna: sin requisitos contractuales ni de justificación.
        $this->assertSame(['cronograma', 'personal_interno'], $this->requisitos($interno)->keys()->all());
        $this->assertSame(['cronograma', 'contratos', 'ejecutores_externos'], $this->requisitos($externo)->keys()->all());
        $this->assertSame(['justificacion_mixta', 'cronograma', 'personal_interno', 'contratos', 'ejecutores_externos'], $this->requisitos($mixto)->keys()->all());
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitos($mixto)['justificacion_mixta']->estado);
        // El formulario muestra la sección solo para la modalidad mixta (estado inicial del servidor).
        $this->actingAs($this->laura)->get(route('proyectos.edit', $mixto))->assertOk()
            ->assertSee('Justificación de la ejecución mixta')->assertDontSee('data-solo-modalidad="mixta" hidden', false);
        $this->actingAs($this->laura)->get(route('proyectos.edit', $interno))->assertOk()->assertSee('data-solo-modalidad="mixta" hidden', false);
    }

    public function test_borrador_mixto_se_guarda_sin_justificacion_pero_no_con_una_vacia_o_breve(): void
    {
        $mixto = $this->proyecto('mixta', ['justificacion_mixta' => '      ']);
        $this->assertNull($mixto->justificacion_mixta);
        $this->assertSame(EstadoRequisito::Pendiente, $this->requisitos($mixto)['justificacion_mixta']->estado);

        $this->actingAs($this->laura)->post(route('proyectos.store'), $this->datos('mixta', ['justificacion_mixta' => 'Muy breve']))
            ->assertSessionHasErrors(['justificacion_mixta' => 'Explica la ejecución mixta con al menos 30 caracteres: qué hará el personal de la organización y qué el proveedor externo.']);
        $this->assertSame(1, Proyecto::query()->count());

        $this->actingAs($this->laura)->get(route('proyectos.show', $mixto))->assertOk()
            ->assertSee('data-justificacion-mixta="pendiente"', false)
            ->assertSee('Este proyecto mixto todavía no explica por qué participan personal de la organización y proveedores externos.')
            ->assertSee('No puedes planificar este proyecto porque todavía falta la justificación de la ejecución mixta');
    }

    public function test_no_se_planifica_un_mixto_sin_justificacion_y_si_despues_de_registrarla(): void
    {
        $mixto = $this->proyecto('mixta');
        $this->planificar($mixto)->assertSessionHasErrors(['estado' => "No puedes planificar el proyecto {$mixto->codigo} porque todavía falta la justificación de la ejecución mixta: indica en la ficha del proyecto qué hará el personal de la organización y qué el proveedor externo."]);
        $this->assertSame(EstadoOperacion::Borrador, $mixto->operacion->fresh()->estado);

        // Una justificación de solo espacios o breve se rechaza sin publicar versión.
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $mixto), ['justificacion_mixta' => '   ', 'version' => 1])
            ->assertSessionHasErrorsIn('justificacion', ['justificacion_mixta']);
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $mixto), ['justificacion_mixta' => 'Corta', 'version' => 1])
            ->assertSessionHasErrorsIn('justificacion', ['justificacion_mixta']);
        $this->assertSame(1, $mixto->fresh()->version);

        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $mixto), ['justificacion_mixta' => self::JUSTIFICACION, 'version' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('proyectos.show', $mixto));
        $this->planificar($mixto)->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Planificada, $mixto->operacion->fresh()->estado);
        // Interna y externa se planifican sin justificación.
        $interno = $this->proyecto('interna');
        $this->planificar($interno)->assertSessionHasNoErrors();
        $this->assertSame(EstadoOperacion::Planificada, $interno->operacion->fresh()->estado);
    }

    public function test_mixto_historico_planificado_sin_justificacion_se_completa_con_version_y_auditoria(): void
    {
        $mixto = $this->proyecto('mixta');
        // Simula un proyecto anterior a la Fase 2: ya planificado, sin justificación.
        DB::table('operaciones')->where('id', $mixto->operacion_id)->update(['estado' => EstadoOperacion::Planificada->value]);
        $this->assertFalse($this->laura->can('update', $mixto->fresh()));

        $this->actingAs($this->laura)->get(route('proyectos.show', $mixto))->assertOk()
            ->assertSee('data-justificacion-mixta="pendiente"', false)->assertSee('Registrar justificación')
            ->assertSee('data-requisito="justificacion_mixta"', false);
        $this->assertNotNull(app(ControlPreparacionProyecto::class)->impedimentoParaIniciar($mixto->operacion->fresh()));
        $this->assertStringContainsString('Justificación de la ejecución mixta — bloqueado',
            app(ControlPreparacionProyecto::class)->impedimentoParaIniciar($mixto->operacion->fresh()));

        // Formulario obsoleto: se rechaza sin cambios.
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $mixto), ['justificacion_mixta' => self::JUSTIFICACION, 'version' => 7])
            ->assertSessionHasErrorsIn('justificacion', ['justificacion_mixta']);
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $mixto), ['justificacion_mixta' => self::JUSTIFICACION, 'version' => 1])
            ->assertSessionHasNoErrors();

        $mixto = $mixto->fresh();
        $this->assertSame([2, self::JUSTIFICACION], [$mixto->version, $mixto->justificacion_mixta]);
        $version = VersionProyecto::query()->where('proyecto_id', $mixto->id)->where('version', 2)->sole();
        $this->assertSame([$this->laura->id, self::JUSTIFICACION, 'Registro de la justificación de la ejecución mixta.'],
            [$version->registrada_por_id, $version->justificacion_mixta, $version->motivo]);
        $evento = DB::table('eventos_auditoria')->where('accion', 'proyecto.justificacion_mixta')->sole();
        $this->assertSame([$this->laura->id, $mixto->id], [(int) $evento->actor_id, (int) $evento->entidad_id]);
        $this->assertContains('justificacion_mixta', json_decode($evento->campos, true));
        $this->assertSame(EstadoRequisito::Cumplido, $this->requisitos($mixto)['justificacion_mixta']->estado);
        // El estado de la orden no cambia al justificar.
        $this->assertSame(EstadoOperacion::Planificada, $mixto->operacion->fresh()->estado);
    }

    public function test_solo_el_supervisor_del_area_justifica_y_solo_antes_de_ejecutar(): void
    {
        $mixto = $this->proyecto('mixta');
        $enviar = fn (User $actor) => $this->actingAs($actor)->patch(route('proyectos.justificacion', $mixto), ['justificacion_mixta' => self::JUSTIFICACION, 'version' => 1]);
        foreach ([$this->admin, $this->pedro, $this->ana, $this->ajeno] as $actor) {
            $enviar($actor)->assertForbidden();
        }
        $this->assertNull($mixto->fresh()->justificacion_mixta);
        // El botón no se ofrece a quien no puede justificar (el servidor lo deniega igualmente).
        $this->actingAs($this->ana)->get(route('proyectos.show', $mixto))->assertOk()->assertDontSee('modal-justificacion');

        // En ejecución la justificación queda protegida.
        DB::table('operaciones')->where('id', $mixto->operacion_id)->update(['estado' => EstadoOperacion::EnEjecucion->value]);
        $enviar($this->laura)->assertForbidden();
        // Un proyecto interno no admite justificación mixta.
        $interno = $this->proyecto('interna');
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', $interno), ['justificacion_mixta' => self::JUSTIFICACION, 'version' => 1])->assertForbidden();
        // ID inexistente.
        $this->actingAs($this->laura)->patch(route('proyectos.justificacion', 999999), ['justificacion_mixta' => self::JUSTIFICACION, 'version' => 1])->assertNotFound();
    }

    public function test_editar_conserva_la_justificacion_y_cambiar_a_interna_la_retira_con_historial(): void
    {
        $mixto = $this->proyecto('mixta', ['justificacion_mixta' => self::JUSTIFICACION]);
        $base = ['nombre' => $mixto->operacion->nombre, 'objetivo' => $mixto->operacion->objetivo, 'alcance' => $mixto->alcance,
            'coordinador_id' => '', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30'];
        $this->actingAs($this->laura)->put(route('proyectos.update', $mixto), $base + ['modalidad' => 'interna', 'motivo' => 'Se ejecutará solo con personal propio.', 'version' => 1])
            ->assertSessionHasNoErrors();
        $this->assertNull($mixto->fresh()->justificacion_mixta);
        // La versión 1 conserva la justificación original.
        $this->assertSame(self::JUSTIFICACION, VersionProyecto::query()->where('proyecto_id', $mixto->id)->where('version', 1)->sole()->justificacion_mixta);
        $this->assertTrue(DB::table('eventos_auditoria')->where('accion', 'proyecto.actualizado')->get()
            ->contains(fn ($e) => in_array('justificacion_mixta', json_decode($e->campos, true), true)));
    }

    // ---------------------------------------------------------------- Distribución de responsabilidades

    public function test_distribucion_muestra_trabajo_interno_y_externo_con_proveedor_y_contrato(): void
    {
        $mixto = $this->proyecto('mixta', ['justificacion_mixta' => self::JUSTIFICACION]);
        $proveedor = $this->proveedorContratacionParaPrueba($this->admin, $this->laura, $this->responsableContractual, $this->area, $this->elec, 'Redes del Norte');
        $contrato = $this->contrato($mixto, $proveedor);
        $hito = $this->hito($mixto);
        $planos = $this->entregable($mixto, $hito, 'interna', 'Configuración de equipos');
        $cableado = $this->entregable($mixto, $hito, 'externa', 'Cableado certificado');
        $this->asignar($mixto, $planos, ['tipo' => 'interna', 'usuario_id' => $this->pedro->id]);
        $this->asignar($mixto, $cableado, ['tipo' => 'externa', 'contrato_proveedor' => $contrato->id.':'.$proveedor->id]);

        $html = $this->actingAs($this->laura)->get(route('proyectos.show', $mixto))->assertOk()
            ->assertSee('Distribución de responsabilidades')->assertSee('Trabajo del personal interno')->assertSee('Trabajo del proveedor externo')
            ->getContent();
        $interno = Str::between($html, 'data-grupo-ejecucion="interna"', 'data-grupo-ejecucion="externa"');
        $externo = Str::after($html, 'data-grupo-ejecucion="externa"');
        $this->assertStringContainsString('Configuración de equipos', $interno);
        $this->assertStringContainsString('Pedro Ruiz', $interno);
        $this->assertStringNotContainsString('Cableado certificado', $interno);
        $this->assertStringContainsString('Cableado certificado', $externo);
        $this->assertStringContainsString('Redes del Norte', $externo);
        $this->assertStringContainsString($contrato->codigo, $externo);
        $this->assertStringContainsString('Laura Gómez', Str::before($externo, '</table>'));
        // Ningún usuario interno representa al proveedor.
        $this->assertSame(0, User::query()->where('name', 'like', '%Redes del Norte%')->count());
        // Preparación completa: justificación, ambas partes y contrato.
        $this->assertTrue(collect($this->requisitos($mixto))->every(fn ($r) => $r->cumplido()));

        // Un proyecto interno solo muestra el grupo interno.
        $interna = $this->proyecto('interna');
        $this->actingAs($this->laura)->get(route('proyectos.show', $interna))->assertOk()
            ->assertSee('data-grupo-ejecucion="interna"', false)->assertDontSee('data-grupo-ejecucion="externa"', false)
            ->assertDontSee('Justificación de la ejecución mixta');
    }

    public function test_distribucion_con_entregable_interno_sin_asignaciones_muestra_al_responsable_de_la_actividad(): void
    {
        // Sin asignaciones internas, la colección vacía seguía siendo de Eloquent y unique() fallaba al recibir el nombre.
        $interna = $this->proyecto('interna');
        $actividad = Actividad::factory()->create(['operacion_id' => $interna->operacion_id, 'responsable_id' => $this->pedro->id,
            'estado' => EstadoActividad::Pendiente, 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30']);
        $hito = $this->hito($interna);
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$interna, $hito]), [
            'nombre' => 'Acta de pruebas', 'descripcion' => 'Registro de pruebas del alumbrado instalado.',
            'criterio_aceptacion' => 'Aceptado por la coordinación sin observaciones.', 'fecha_comprometida' => '2027-05-10',
            'tipo_ejecucion' => 'interna', 'actividad_id' => $actividad->id, 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        $html = $this->actingAs($this->laura)->get(route('proyectos.show', $interna))->assertOk()->getContent();
        $this->assertStringContainsString('Pedro Ruiz (actividad '.$actividad->codigo.')', Str::after($html, 'data-grupo-ejecucion="interna"'));
        // El mismo caso en el diagrama de Gantt del proyecto.
        $this->actingAs($this->laura)->get(route('gantt.proyecto', $interna))->assertOk()->assertSee('Acta de pruebas')->assertSee('Pedro Ruiz');
    }

    public function test_proyecto_de_otra_area_no_es_visible_ni_gestionable(): void
    {
        $mixto = $this->proyecto('mixta');
        $this->actingAs($this->ajeno)->get(route('proyectos.show', $mixto))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('proyectos.show', $mixto))->assertForbidden();
        // Auditor del proceso: consulta, incluido el detalle económico de la orden (sin costos registrados), sin gestionar.
        $this->actingAs($this->ana)->get(route('proyectos.show', $mixto))->assertOk()->assertSee('Distribución de responsabilidades')
            ->assertSee('No hay costos registrados para este concepto')->assertDontSee('Registrar hito');
        // Administrador: consulta el proyecto sin detalle económico (B-23).
        $this->actingAs($this->admin)->get(route('proyectos.show', $mixto))->assertOk()
            ->assertSee('data-costos-sin-permiso', false)->assertDontSee('No hay costos registrados para este concepto');
    }
}
