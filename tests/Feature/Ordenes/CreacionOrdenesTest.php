<?php

namespace Tests\Feature\Ordenes;

use App\Enums\EstadoOperacion;
use App\Enums\NivelAplicacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\CatalogoActividad;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Recurso;
use App\Models\Reserva;
use App\Models\Subarea;
use App\Models\User;
use App\Queries\Despacho\ContextoDespacho;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Actividades\ContextoActividades;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M5.2: creación de órdenes desde el despacho F1.4 y desde el formulario de operaciones, actividades del
 * catálogo con versión histórica, ficha con contexto y alcance por proceso.
 */
class CreacionOrdenesTest extends TestCase
{
    use ContextoActividades, ContextoCatalogo, RefreshDatabase;

    private Proceso $proceso;

    private Subarea $subarea;

    private Activo $equipo;

    private CatalogoActividad $inspeccion;

    private Proceso $ajeno;

    private Activo $equipoAjeno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararContexto(EstadoOperacion::Borrador);
        // El proceso pertenece al área de Mantenimiento (relación válida para precargar el área).
        $this->proceso = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->subarea = $this->subarea($this->proceso, ['codigo' => 'TAB', 'nombre' => 'Tableros']);
        $tipo = $this->tipo([$this->proceso], ['codigo' => 'GEN']);
        $this->equipo = $this->activo($this->proceso, $tipo, ['codigo' => 'GEN-001', 'nombre' => 'Generador principal', 'subarea_id' => $this->subarea->id]);
        $this->inspeccion = $this->plantilla('INSP-VIS', ['nombre' => 'Inspección visual del generador', 'objetivo' => 'Detectar fugas y daños visibles en el equipo.',
            'descripcion' => 'Recorrido visual completo del generador y su tablero.']);
        $this->regla($this->inspeccion, NivelAplicacion::Subarea, $this->proceso, $this->subarea->id);
        $this->ajeno = $this->proceso(['codigo' => 'SECRETO', 'nombre' => 'Proceso secreto']);
        $this->equipoAjeno = $this->activo($this->ajeno, $this->tipo([$this->ajeno]), ['codigo' => 'ACT-SECRETO', 'nombre' => 'Equipo secreto']);
        foreach ([$this->laura, $this->pedro] as $usuario) {
            $this->proceso->usuarios()->attach($usuario, ['activo' => true]);
        }
    }

    private function elegir(array $datos): TestResponse
    {
        return $this->post(route('despacho.seleccionar'), $datos)->assertSessionHasNoErrors();
    }

    /** Recorre el despacho: proceso → subárea → activo → plantilla o descripción. */
    private function recorrer(User $actor, ?Subarea $subarea, ?Activo $activo, array $actividad): void
    {
        $this->actingAs($actor);
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $this->proceso->id]);
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $subarea?->id ?? 0]);
        $this->elegir(['paso' => 'activo', 'activo_id' => $activo?->id ?? 0]);
        $this->elegir(['paso' => 'actividad'] + $actividad);
    }

    /** Valor seleccionado en un <select> del formulario ('' si ninguno). */
    private function seleccionado(TestResponse $respuesta, string $campo): string
    {
        preg_match('/<select id="'.$campo.'".*?<\/select>/s', $respuesta->getContent(), $select);
        $this->assertNotEmpty($select, "No se encontró el selector $campo");
        preg_match('/<option value="(\d+)"[^>]*\bselected\b/', $select[0], $m);

        return $m[1] ?? '';
    }

    private function token(TestResponse $formulario): string
    {
        preg_match('/name="token_envio" value="([0-9a-f-]{36})"/', $formulario->getContent(), $m);
        $this->assertNotEmpty($m, 'El formulario debe incluir el identificador de envío');

        return $m[1];
    }

    private function datosOrden(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Correctivo del generador principal', 'objetivo' => 'Restablecer el suministro eléctrico de respaldo.',
            'area_id' => $this->area->id, 'supervisor_id' => $this->laura->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-20', 'accion' => 'borrador',
        ];
    }

    private function ultima(): Operacion
    {
        return Operacion::query()->latest('id')->firstOrFail();
    }

    private function ordenCon(array $contexto, EstadoOperacion $estado = EstadoOperacion::Borrador): Operacion
    {
        $orden = Operacion::factory()->en($this->area, $this->laura)->estado($estado)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $orden->forceFill($contexto)->save();

        return $orden;
    }

    public function test_desde_el_despacho_con_contexto_completo_y_plantilla_hasta_la_actividad(): void
    {
        $this->recorrer($this->laura, $this->subarea, $this->equipo, ['seleccion' => 'plantilla-'.$this->inspeccion->id]);
        $antes = [Operacion::query()->count(), Actividad::query()->count()];

        // La acción aparece habilitada y solo enlaza al formulario: elegirla no crea nada.
        $this->get(route('despacho'))->assertOk()->assertSee(['Registrar', 'Crear orden de trabajo'])
            ->assertSee(route('operaciones.create', ['desde' => 'despacho']), false);
        $formulario = $this->get(route('operaciones.create', ['desde' => 'despacho']))->assertOk()
            ->assertSee(['Datos precargados desde', 'INSP-VIS', 'Inspección visual del generador', 'Detectar fugas y daños visibles en el equipo.', 'name="_token"'], false);
        $this->assertSame([(string) $this->proceso->id, (string) $this->subarea->id, (string) $this->equipo->id, (string) $this->area->id],
            [$this->seleccionado($formulario, 'proceso_id'), $this->seleccionado($formulario, 'subarea_id'), $this->seleccionado($formulario, 'activo_id'), $this->seleccionado($formulario, 'area_id')]);
        $formulario->assertSee('name="plantilla_sugerida" value="'.$this->inspeccion->id.'"', false);
        $this->assertSame($antes, [Operacion::query()->count(), Actividad::query()->count()]);

        // Confirmar crea la orden con el contexto revalidado y continúa en el registro de la actividad.
        $respuesta = $this->post(route('operaciones.store'), $this->datosOrden(['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id,
            'activo_id' => $this->equipo->id, 'plantilla_sugerida' => $this->inspeccion->id, 'token_envio' => $this->token($formulario)]));
        $orden = $this->ultima();
        $respuesta->assertSessionHasNoErrors()->assertRedirect(route('actividades.create', ['operacion' => $orden->id, 'plantilla' => $this->inspeccion->id]));
        $this->assertSame([$this->proceso->id, $this->subarea->id, $this->equipo->id], [(int) $orden->proceso_id, (int) $orden->subarea_id, (int) $orden->activo_id]);
        $this->assertNull($orden->getAttributes()['catalogo_actividad_id'] ?? null, 'La orden no guarda la plantilla');

        // Formulario de actividad existente: plantilla aplicable preseleccionada y criterios solo como referencia.
        $actividadForm = $this->get(route('actividades.create', ['operacion' => $orden->id, 'plantilla' => $this->inspeccion->id]))->assertOk()
            ->assertSee(['Criterios de INSP-VIS', 'no se convierten en tareas', 'Criterio de INSP-VIS', 'Recorrido visual completo del generador y su tablero.']);
        $this->assertSame((string) $this->inspeccion->id, $this->seleccionado($actividadForm, 'catalogo_actividad_id'));
        $this->assertStringNotContainsString('Criterio de INSP-VIS', $this->textareaTareas($actividadForm));

        // Se publica la versión 2 antes de guardar: el servidor fija la vigente al registrar (no la del cliente).
        $this->actingAs($this->admin)->put(route('catalogo.update', $this->inspeccion), $this->datosEdicion($this->inspeccion, ['nombre' => 'Inspección ampliada']))->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad(['operacion_id' => $orden->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'token_envio' => $this->token($actividadForm)]))->assertSessionHasNoErrors();
        $actividad = Actividad::query()->latest('id')->firstOrFail();
        $this->assertSame([$this->inspeccion->id, 2], [(int) $actividad->catalogo_actividad_id, $actividad->versionCatalogo->numero]);
        $this->assertSame(0, $actividad->tareas()->count(), 'Los criterios no se convierten en tareas');

        // Ficha de la orden y de la actividad: contexto, plantilla y versión histórica.
        $this->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['Contexto de trabajo', 'ELEC · Servicios eléctricos', 'TAB · Tableros', 'GEN-001 · Generador principal', 'INSP-VIS', 'versión 2']);
        $this->get(route('actividades.show', $actividad))->assertOk()->assertSee(['Actividad del catálogo', 'INSP-VIS', 'versión 2', 'Inspección ampliada']);
    }

    private function textareaTareas(TestResponse $respuesta): string
    {
        preg_match('/<textarea id="tareas".*?<\/textarea>/s', $respuesta->getContent(), $m);

        return $m[0] ?? '';
    }

    public function test_desde_el_despacho_sin_subarea_ni_activo_y_con_descripcion_libre(): void
    {
        $this->recorrer($this->laura, null, null, ['seleccion' => 'descripcion', 'descripcion' => 'Revisar fuga en la sala de bombas']);
        $formulario = $this->get(route('operaciones.create', ['desde' => 'despacho']))->assertOk()
            ->assertSee(['Revisar fuga en la sala de bombas', 'sin asociar ninguna plantilla del catálogo'])->assertDontSee('name="plantilla_sugerida"', false);
        $this->assertSame([(string) $this->proceso->id, '', ''], [$this->seleccionado($formulario, 'proceso_id'),
            $this->seleccionado($formulario, 'subarea_id'), $this->seleccionado($formulario, 'activo_id')]);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="nombre"[^>]*value="[^"]+"/', $formulario->getContent(), 'No se inventa un nombre');

        $this->post(route('operaciones.store'), $this->datosOrden(['proceso_id' => $this->proceso->id, 'subarea_id' => '', 'activo_id' => '',
            'descripcion' => 'Revisar fuga en la sala de bombas']))->assertSessionHasNoErrors();
        $orden = $this->ultima();
        $this->assertSame([$this->proceso->id, null, null], [(int) $orden->proceso_id, $orden->subarea_id, $orden->activo_id]);
        $this->assertSame('Revisar fuga en la sala de bombas', $orden->descripcion);
        $this->assertSame(0, $orden->actividades()->count());
    }

    public function test_formulario_de_operaciones_ofrece_solo_procesos_asignados_y_contexto_opcional(): void
    {
        $formulario = $this->actingAs($this->laura)->get(route('operaciones.create'))->assertOk()
            ->assertSee(['Contexto de trabajo (opcional)', 'Sin proceso (orden sin contexto)', 'ELEC · Servicios eléctricos', 'TAB · Tableros', 'GEN-001'])
            ->assertDontSee(['SECRETO', 'ACT-SECRETO', 'Datos precargados']);
        // Sin despacho no se precarga contexto ni se asignan área o supervisor arbitrarios.
        $this->assertSame(['', '', ''], [$this->seleccionado($formulario, 'proceso_id'), $this->seleccionado($formulario, 'area_id'), $this->seleccionado($formulario, 'activo_id')]);
        $formulario->assertSee('data-proceso="'.$this->proceso->id.'" data-subarea="'.$this->subarea->id.'"', false);

        // Proceso sin área: la precarga desde el despacho no inventa un área.
        $this->proceso->forceFill(['area_id' => null])->save();
        $this->recorrer($this->laura, null, null, ['seleccion' => 'descripcion', 'descripcion' => 'Trabajo sin área asociada']);
        $this->assertSame('', $this->seleccionado($this->get(route('operaciones.create', ['desde' => 'despacho'])), 'area_id'));

        // Sin contexto, la orden sigue siendo válida (compatibilidad con las anteriores).
        $this->post(route('operaciones.store'), $this->datosOrden())->assertSessionHasNoErrors();
        $this->assertNull($this->ultima()->proceso_id);
    }

    public function test_contexto_cruzado_o_manipulado_se_rechaza_sin_revelar_nombres(): void
    {
        // Sesión manipulada con un proceso ajeno: no se precarga nada ni se muestra su nombre.
        $this->actingAs($this->laura)->withSession([ContextoDespacho::SESION => ['proceso_id' => $this->ajeno->id, 'subarea_id' => 0, 'activo_id' => $this->equipoAjeno->id, 'descripcion' => 'xxxxx']]);
        $formulario = $this->get(route('operaciones.create', ['desde' => 'despacho', 'proceso_id' => $this->ajeno->id]))->assertOk()
            ->assertSee('La selección del despacho ya no está disponible')->assertDontSee(['SECRETO', 'ACT-SECRETO']);
        $this->assertSame('', $this->seleccionado($formulario, 'proceso_id'));

        $antes = Operacion::query()->count();
        $casos = [
            [['proceso_id' => $this->ajeno->id], 'proceso_id'],
            [['proceso_id' => $this->proceso->id, 'activo_id' => $this->equipoAjeno->id], 'activo_id'],
            [['proceso_id' => $this->proceso->id, 'subarea_id' => 99999], 'subarea_id'],
            [['activo_id' => $this->equipo->id], 'proceso_id'],
            [['plantilla_sugerida' => 'INSP'], 'plantilla_sugerida'],
            [['token_envio' => 'no-es-un-uuid'], 'token_envio'],
        ];
        foreach ($casos as [$datos, $campo]) {
            $this->post(route('operaciones.store'), $this->datosOrden($datos))->assertSessionHasErrors($campo);
            $this->assertStringNotContainsString('secret', mb_strtolower(implode(' ', session('errors')->all())));
        }
        $this->assertSame($antes, Operacion::query()->count());

        // Plantilla sugerida no aplicable: se crea la orden, pero el formulario de actividad no la preselecciona y el servidor la rechaza.
        $otra = $this->plantilla('LIMP');
        $this->regla($otra, NivelAplicacion::Proceso, $this->ajeno);
        $this->post(route('operaciones.store'), $this->datosOrden(['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'plantilla_sugerida' => $otra->id]));
        $orden = $this->ultima();
        $form = $this->get(route('actividades.create', ['operacion' => $orden->id, 'plantilla' => $otra->id]))->assertOk()->assertDontSee('LIMP');
        $this->assertSame('', $this->seleccionado($form, 'catalogo_actividad_id'));
        $this->post(route('actividades.store'), $this->datosActividad(['operacion_id' => $orden->id, 'catalogo_actividad_id' => $otra->id]))
            ->assertSessionHasErrors('catalogo_actividad_id');
        // La versión nunca se acepta del cliente.
        $this->post(route('actividades.store'), $this->datosActividad(['operacion_id' => $orden->id, 'catalogo_actividad_id' => $this->inspeccion->id,
            'version_catalogo_actividad_id' => $this->inspeccion->versionActual->id]))->assertSessionHasErrors('version_catalogo_actividad_id');
        $this->assertSame(0, $orden->actividades()->count());
    }

    public function test_usuario_sin_acceso_al_proceso_no_consulta_ni_gestiona_la_orden(): void
    {
        $orden = $this->ordenCon(['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id], EstadoOperacion::Planificada);
        $sinContexto = $this->operacion;
        // Laura pierde la asignación: conserva su área, pero no la orden con proceso.
        $this->proceso->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->actingAs($this->laura);
        $this->get(route('operaciones.show', $orden))->assertForbidden();
        $this->get(route('operaciones.edit', $orden))->assertForbidden();
        $this->put(route('operaciones.update', $orden), array_diff_key($this->datosOrden(), ['accion' => true]))->assertForbidden();
        $this->patch(route('operaciones.estado', $orden), ['estado' => 'en_ejecucion'])->assertForbidden();
        $this->get(route('operaciones.index'))->assertOk()->assertDontSee($orden->codigo)->assertSee($sinContexto->codigo);
        $this->get(route('actividades.create'))->assertOk()->assertDontSee($orden->codigo);
        $this->post(route('actividades.store'), $this->datosActividad(['operacion_id' => $orden->id]))->assertForbidden();
        $this->post(route('operaciones.store'), $this->datosOrden(['proceso_id' => $this->proceso->id]))->assertSessionHasErrors('proceso_id');
        // Las órdenes sin proceso conservan su alcance histórico por área.
        $this->get(route('operaciones.show', $sinContexto))->assertOk()->assertSee('Orden sin contexto');

        // Restituida la asignación, recupera el acceso (el proceso restringe, nunca amplía: Diego sigue sin acceso).
        $this->proceso->usuarios()->updateExistingPivot($this->laura->id, ['activo' => true]);
        $this->get(route('operaciones.show', $orden))->assertOk();
        $this->proceso->usuarios()->attach($this->otroSupervisor, ['activo' => true]);
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.show', $orden))->assertForbidden();

        // Auditor (B-01, D-02): sin asignación no consulta la orden ni la ve en el listado; asignado, ve su contexto.
        $this->actingAs($this->auditor)->get(route('operaciones.show', $orden))->assertForbidden();
        $this->get(route('operaciones.index'))->assertOk()->assertDontSee($orden->codigo);
        $this->proceso->usuarios()->attach($this->auditor, ['activo' => true]);
        $this->get(route('operaciones.show', $orden))->assertOk()->assertSee('ELEC · Servicios eléctricos');
    }

    public function test_supervisor_y_responsable_deben_tener_asignado_el_proceso(): void
    {
        $sinProceso = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($sinProceso->id);
        $this->actingAs($this->laura)->post(route('operaciones.store'), $this->datosOrden(['proceso_id' => $this->proceso->id, 'supervisor_id' => $sinProceso->id]))
            ->assertSessionHasErrors(['supervisor_id' => 'El supervisor a cargo debe tener acceso asignado al proceso de la orden.']);
        // Asignar un proceso a una orden existente también exige que su supervisor lo tenga.
        $legada = Operacion::factory()->en($this->area, $sinProceso)->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->put(route('operaciones.update', $legada), array_diff_key($this->datosOrden(['supervisor_id' => $sinProceso->id, 'proceso_id' => $this->proceso->id]), ['accion' => true]))
            ->assertSessionHasErrors('supervisor_id');
        $this->assertNull($legada->fresh()->proceso_id);

        $orden = $this->ordenCon(['proceso_id' => $this->proceso->id]);
        $operador = User::factory()->create(['area_id' => $this->area->id, 'name' => 'Operador sin proceso']);
        $this->actingAs($this->laura)->post(route('actividades.store'), $this->datosActividad(['operacion_id' => $orden->id, 'responsable_id' => $operador->id]))
            ->assertSessionHasErrors(['responsable_id' => 'El responsable debe tener acceso asignado al proceso de la orden.']);
        // El formulario indica al filtro qué procesos tiene cada operador.
        $this->get(route('actividades.create', ['operacion' => $orden->id]))->assertOk()
            ->assertSee('data-proceso="'.$this->proceso->id.'"', false)->assertSee('data-procesos="'.$this->proceso->id.'"', false);
        $this->post(route('actividades.store'), $this->datosActividad(['operacion_id' => $orden->id]))->assertSessionHasNoErrors();
    }

    public function test_usuarios_sin_permiso_de_creacion_no_crean_por_peticion_directa(): void
    {
        $sinAreas = $this->lectorCon('supervisor', $this->proceso);
        $operador = $this->pedro;
        foreach ([$operador, $this->auditor, $sinAreas] as $usuario) {
            $this->actingAs($usuario)->get(route('operaciones.create'))->assertForbidden();
            $this->get(route('operaciones.create', ['desde' => 'despacho']))->assertForbidden();
            $this->post(route('operaciones.store'), $this->datosOrden(['proceso_id' => $this->proceso->id]))->assertForbidden();
        }
        // En el despacho la acción no se ofrece a quien no puede crear.
        $this->recorrer($operador, null, null, ['seleccion' => 'descripcion', 'descripcion' => 'Trabajo del operador']);
        $this->get(route('despacho'))->assertOk()->assertDontSee('Crear orden de trabajo');
        $this->assertSame(1, Operacion::query()->count());
    }

    public function test_reenvio_del_mismo_formulario_no_duplica_ordenes_ni_actividades(): void
    {
        $token = (string) Str::uuid();
        $datos = $this->datosOrden(['proceso_id' => $this->proceso->id, 'token_envio' => $token]);
        $this->actingAs($this->laura)->post(route('operaciones.store'), $datos)->assertSessionHasNoErrors();
        $orden = $this->ultima();
        $this->post(route('operaciones.store'), $datos)->assertRedirect(route('operaciones.show', $orden))
            ->assertSessionHas('status', "La operación {$orden->codigo} ya se había registrado con este formulario; no se creó un duplicado.");
        $this->assertSame(1, Operacion::query()->where('token_envio', $token)->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'operacion.creada')->where('entidad_id', $orden->id)->count());
        // El identificador de otra cuenta no reutiliza ni revela la orden.
        // B-30: la otra cuenta es otra supervisora del área (el Administrador ya no crea órdenes y recibiría 403).
        $marta = User::factory()->rol('supervisor')->create();
        $this->area->supervisores()->attach($marta->id);
        $this->proceso->usuarios()->attach($marta->id, ['activo' => true]);
        $this->actingAs($marta)->post(route('operaciones.store'), $datos)->assertSessionHasErrors('acceso');

        $tokenActividad = (string) Str::uuid();
        $datosActividad = $this->datosActividad(['operacion_id' => $orden->id, 'token_envio' => $tokenActividad]);
        $this->actingAs($this->laura)->post(route('actividades.store'), $datosActividad)->assertSessionHasNoErrors();
        $this->post(route('actividades.store'), $datosActividad)->assertSessionHas('status', fn ($m) => str_contains($m, 'no se creó un duplicado'));
        $this->assertSame(1, $orden->actividades()->count());
        // Formularios distintos (otro identificador) sí registran otra actividad.
        $this->post(route('actividades.store'), ['token_envio' => (string) Str::uuid()] + $datosActividad)->assertSessionHasNoErrors();
        $this->assertSame(2, $orden->actividades()->count());
    }

    public function test_edicion_y_consulta_de_ordenes_existentes_y_contexto_historico(): void
    {
        // Orden anterior sin contexto: editable con selector de proceso y consulta sin contexto.
        $legada = $this->operacion;
        $this->actingAs($this->laura)->get(route('operaciones.edit', $legada))->assertOk()->assertSee('Sin proceso (orden sin contexto)');
        $this->put(route('operaciones.update', $legada), array_diff_key($this->datosOrden(['nombre' => 'Orden anterior editada']), ['accion' => true]))->assertSessionHasNoErrors();
        $this->assertNull($legada->fresh()->proceso_id);

        // Orden con contexto fuera de borrador: el formulario lo muestra fijo y no lo envía.
        $orden = $this->ordenCon(['proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'activo_id' => $this->equipo->id], EstadoOperacion::Planificada);
        // Actividad ya vinculada al catálogo (insertada directamente: el vínculo es inmutable por Eloquent).
        $actividad = Actividad::factory()->en($orden, $this->pedro)->create();
        DB::table('actividades')->where('id', $actividad->id)->update(['catalogo_actividad_id' => $this->inspeccion->id, 'version_catalogo_actividad_id' => $this->inspeccion->versionActual->id]);
        $edicion = $this->get(route('operaciones.edit', $orden))->assertOk()->assertSee('El contexto ya no puede cambiarse');
        $this->assertStringNotContainsString('name="proceso_id"', $edicion->getContent());

        // Proceso, subárea, activo y plantilla desactivados: la ficha conserva el contexto histórico.
        $this->proceso->forceFill(['activo' => false])->save();
        $this->subarea->forceFill(['activo' => false])->save();
        $this->equipo->forceFill(['activo' => false])->save();
        $this->inspeccion->forceFill(['activo' => false])->save();
        $this->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee(['ELEC · Servicios eléctricos', 'Inactivo', 'TAB · Tableros', 'Inactiva', 'GEN-001 · Generador principal', 'Inhabilitado', 'INSP-VIS', 'versión 1']);
        $this->get(route('actividades.show', $actividad))->assertOk()->assertSee(['INSP-VIS', 'versión 1', 'Plantilla inactiva', 'Criterio de INSP-VIS']);
        $this->get(route('actividades.edit', $actividad))->assertOk()->assertSee('La plantilla y su versión se fijan al crear la actividad');
        // Editar la orden conserva su contexto histórico aunque ya no sea seleccionable.
        $this->put(route('operaciones.update', $orden), array_diff_key($this->datosOrden(['nombre' => 'Orden con contexto histórico', 'fecha_limite' => '2026-12-31']), ['accion' => true, 'area_id' => true]))
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->proceso->id, $this->subarea->id, $this->equipo->id], [(int) $orden->fresh()->proceso_id, (int) $orden->fresh()->subarea_id, (int) $orden->fresh()->activo_id]);
    }

    public function test_reservas_solo_para_ordenes_con_proceso_al_alcance(): void
    {
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'EQ-00001', 'nombre' => 'Taladro percutor']);
        $orden = $this->ordenCon(['proceso_id' => $this->proceso->id], EstadoOperacion::EnEjecucion);
        $this->proceso->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->actingAs($this->laura)->get(route('recursos.show', $recurso))->assertOk()->assertDontSee($orden->codigo);
        $this->post(route('recursos.reservas.store', $recurso), ['operacion_id' => $orden->id, 'cantidad' => 1, 'inicio' => '2026-12-02T08:00', 'fin' => '2026-12-02T12:00', 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrorsIn('reserva', ['operacion_id' => 'Selecciona una operación del área custodio del recurso.']);
        $this->assertSame(0, $orden->reservas()->count());
    }

    public function test_custodio_sin_acceso_al_proceso_ve_solo_el_codigo_de_la_orden_reservada(): void
    {
        $recurso = Recurso::factory()->en($this->area)->create(['codigo' => 'EQ-00001', 'nombre' => 'Taladro percutor']);
        $orden = $this->ordenCon(['proceso_id' => $this->proceso->id, 'nombre' => 'Orden reservada confidencial'], EstadoOperacion::EnEjecucion);
        $actividad = Actividad::factory()->en($orden, $this->pedro)->create(['nombre' => 'Actividad reservada confidencial']);
        Reserva::factory()->para($recurso, $orden)->create(['actividad_id' => $actividad->id, 'creado_por_id' => $this->laura->id]);
        $custodio = User::factory()->rol('supervisor')->create(['name' => 'Custodio sin proceso']);
        $this->area->supervisores()->attach($custodio->id);

        $this->actingAs($custodio)->get(route('recursos.show', $recurso))->assertOk()
            ->assertSee($orden->codigo)->assertSee('Orden fuera de tu alcance')
            ->assertDontSee('Orden reservada confidencial')->assertDontSee('Actividad reservada confidencial')
            ->assertDontSee(route('operaciones.show', $orden), false)->assertDontSee(route('actividades.show', $actividad), false);
        $this->get(route('operaciones.show', $orden))->assertForbidden();
        // Con acceso al proceso, la reserva muestra el detalle completo.
        $this->actingAs($this->laura)->get(route('recursos.show', $recurso))->assertOk()
            ->assertSee('Orden reservada confidencial')->assertSee(route('operaciones.show', $orden), false);
    }

    public function test_historial_muestra_el_contexto_solo_dentro_del_alcance_del_lector(): void
    {
        $this->actingAs($this->laura)->post(route('operaciones.store'), $this->datosOrden([
            'proceso_id' => $this->proceso->id, 'subarea_id' => $this->subarea->id, 'activo_id' => $this->equipo->id]))->assertSessionHasNoErrors();
        $orden = $this->ultima();

        $this->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee('Proceso: ELEC · Servicios eléctricos')->assertSee('Subárea: TAB · Tableros')->assertSee('Activo: GEN-001 · Generador principal');
        // Auditor (B-01, D-02): sin el proceso no alcanza la orden ni su historial; asignado, ve el contexto completo.
        $this->actingAs($this->auditor)->get(route('operaciones.show', $orden))->assertForbidden();
        $this->proceso->usuarios()->attach($this->auditor, ['activo' => true]);
        $this->actingAs($this->auditor)->get(route('operaciones.show', $orden))->assertOk()
            ->assertSee('Proceso: ELEC · Servicios eléctricos')->assertSee('Activo: GEN-001 · Generador principal');
    }

    public function test_formulario_filtra_supervisores_por_proceso_asignado(): void
    {
        $sinProceso = User::factory()->rol('supervisor')->create(['name' => 'Supervisor sin proceso']);
        $this->area->supervisores()->attach($sinProceso->id);
        $html = $this->actingAs($this->laura)->get(route('operaciones.create'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<option value="'.$this->laura->id.'"[^>]*data-procesos="'.$this->proceso->id.'"/', $html);
        $this->assertMatchesRegularExpression('/<option value="'.$sinProceso->id.'"[^>]*data-procesos=""/', $html);
        $this->assertStringContainsString('data-supervisor-orden', $html);
    }
}
