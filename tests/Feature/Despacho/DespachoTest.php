<?php

namespace Tests\Feature\Despacho;

use App\Enums\NivelAplicacion;
use App\Models\CatalogoActividad;
use App\Models\Proceso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

class DespachoTest extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private const TABLAS_DE_TRABAJO = ['operaciones', 'actividades', 'tareas', 'actividad_notas', 'evidencias', 'reservas_recursos',
        'catalogo_actividades', 'versiones_catalogo_actividad', 'aplicaciones_catalogo', 'eventos_auditoria'];

    private function elegir(array $datos): TestResponse
    {
        return $this->post(route('despacho.seleccionar'), $datos);
    }

    private function estado(): array
    {
        return session('despacho.contexto', []);
    }

    /** Escenario: proceso ELEC con subárea TAB, tipo GEN, activos (uno en TAB y otro sin subárea) y una plantilla por nivel. */
    private function escenario(): array
    {
        $p = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos']);
        $sub = $this->subarea($p, ['codigo' => 'TAB', 'nombre' => 'Tableros']);
        $gen = $this->tipo([$p], ['codigo' => 'GEN', 'nombre' => 'Generadores']);
        $enSub = $this->activo($p, $gen, ['codigo' => 'GEN-001', 'nombre' => 'Generador principal', 'subarea_id' => $sub->id, 'estado_tecnico' => 'averiado']);
        $sinSub = $this->activo($p, $gen, ['codigo' => 'GEN-002', 'nombre' => 'Generador auxiliar']);
        $plantillas = [];
        foreach (['GENERAL' => [NivelAplicacion::Proceso, null], 'DE-SUB' => [NivelAplicacion::Subarea, $sub->id],
            'DE-TIPO' => [NivelAplicacion::TipoActivo, $gen->id], 'DE-ACTIVO' => [NivelAplicacion::Activo, $enSub->id]] as $codigo => [$nivel, $destino]) {
            $plantillas[$codigo] = $this->plantilla($codigo, ['nombre' => 'Actividad '.$codigo]);
            $this->regla($plantillas[$codigo], $nivel, $p, $destino);
        }

        return compact('p', 'sub', 'gen', 'enSub', 'sinSub', 'plantillas');
    }

    private function codigosOfrecidos(TestResponse $respuesta): array
    {
        preg_match_all('/value="plantilla-(\d+)"/', $respuesta->getContent(), $m);

        return CatalogoActividad::query()->whereIn('id', $m[1])->orderBy('codigo')->pluck('codigo')->all();
    }

    public static function variantes(): array
    {
        return [
            'A: proceso → actividad' => [false, null, ['GENERAL']],
            'B: proceso → subárea → actividad' => [true, null, ['DE-SUB', 'GENERAL']],
            'C: proceso → activo → actividad (subárea tomada del activo)' => [false, 'enSub', ['DE-ACTIVO', 'DE-SUB', 'DE-TIPO', 'GENERAL']],
            'C: proceso → activo sin subárea → actividad' => [false, 'sinSub', ['DE-TIPO', 'GENERAL']],
            'D: proceso → subárea → activo → actividad' => [true, 'enSub', ['DE-ACTIVO', 'DE-SUB', 'DE-TIPO', 'GENERAL']],
        ];
    }

    #[DataProvider('variantes')]
    public function test_cuatro_variantes_del_recorrido_sin_crear_datos(bool $conSubarea, ?string $activo, array $esperadas): void
    {
        $e = $this->escenario();
        $operador = $this->lectorCon('operador', $e['p']);
        $antes = array_map(fn ($t) => DB::table($t)->count(), array_combine(self::TABLAS_DE_TRABAJO, self::TABLAS_DE_TRABAJO));

        $this->actingAs($operador)->get(route('despacho'))->assertOk()->assertSee(['¿Qué va a trabajar hoy?', 'ELEC', 'Paso 1 de 5']);
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id])->assertRedirect(route('despacho', ['paso' => 'subarea']));
        $this->get(route('despacho'))->assertSee(['Directamente sobre el proceso', 'TAB', 'Tableros', 'Paso 2 de 5']);
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $conSubarea ? $e['sub']->id : 0])->assertRedirect(route('despacho', ['paso' => 'activo']));
        $pasoActivo = $this->get(route('despacho'))->assertSee(['Continuar sin activo', 'GEN-001']);
        $conSubarea ? $pasoActivo->assertDontSee('GEN-002') : $pasoActivo->assertSee('GEN-002');
        $this->elegir(['paso' => 'activo', 'activo_id' => $activo ? $e[$activo]->id : 0])->assertRedirect(route('despacho', ['paso' => 'actividad']));

        $pasoActividad = $this->get(route('despacho'))->assertOk()->assertSee('Trabajo sin plantilla');
        $this->assertSame($esperadas, $this->codigosOfrecidos($pasoActividad));
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$e['plantillas']['GENERAL']->id])->assertRedirect(route('despacho', ['paso' => 'accion']));

        $accion = $this->get(route('despacho'))->assertOk()->assertSee(['Consultar proceso', 'Consultar actividad de catálogo', 'GENERAL · Actividad GENERAL', 'Próximamente',
            'Reportar ticket'])
            ->assertSee(route('procesos.show', $e['p']), false)->assertSee(route('catalogo.show', $e['plantillas']['GENERAL']), false);
        $accion->assertSee(route('tickets.create', ['desde' => 'despacho']), false);
        $this->get(route('tickets.create', ['desde' => 'despacho']))->assertOk()->assertSee('Contexto precargado');
        // M5.2: el operador no puede crear órdenes, así que la acción no se le ofrece (ni como futura).
        $accion->assertDontSee('Crear orden de trabajo');
        // M6.4: el correctivo ya está disponible, pero con la misma autorización que crear órdenes (el operador no la tiene).
        $accion->assertDontSee('Registrar mantenimiento correctivo');
        // M8.1: crear proyecto deja de ser futura; solo se ofrece a quien puede registrar proyectos (el operador no).
        $accion->assertDontSee('Crear proyecto');
        $subareaVisible = $conSubarea || $activo === 'enSub';
        $subareaVisible ? $accion->assertSee('Consultar subárea') : $accion->assertDontSee('Consultar subárea');
        $activo ? $accion->assertSee(['Consultar ficha del activo', route('activos.show', $e[$activo])], false) : $accion->assertDontSee('Consultar ficha del activo');
        if ($activo === 'enSub' && ! $conSubarea) {
            $accion->assertSee('Tomada del activo seleccionado');
        }
        // Ninguna acción escribe ni enlaza a formularios de alta o edición.
        foreach (['/crear', '/editar', 'despachar'] as $fragmento) {
            $this->assertStringNotContainsString($fragmento, $this->seccionAcciones($accion));
        }
        $this->assertSame($antes, array_map(fn ($t) => DB::table($t)->count(), array_combine(self::TABLAS_DE_TRABAJO, self::TABLAS_DE_TRABAJO)));
    }

    private function seccionAcciones(TestResponse $r): string
    {
        $html = $r->getContent();

        return substr($html, strpos($html, 'id="paso-titulo"'), strpos($html, 'id="resumen-titulo"') - strpos($html, 'id="paso-titulo"'));
    }

    public function test_proceso_sin_subareas_omite_el_paso_y_permite_trabajo_sin_activo_ni_plantilla(): void
    {
        $p = $this->proceso(['codigo' => 'LIMP']);
        $this->subarea($p, ['activo' => false, 'codigo' => 'SUB-INACTIVA']);
        $this->actingAs($this->admin());
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $p->id])->assertRedirect(route('despacho', ['paso' => 'activo']));
        $this->assertSame(['proceso_id' => $p->id, 'subarea_id' => 0], $this->estado());
        $this->get(route('despacho'))->assertSee(['sin subáreas', 'proceso sin subáreas', 'No hay activos habilitados en este contexto'])->assertDontSee('SUB-INACTIVA');
        // Pedir el paso de subárea muestra el de activo.
        $this->get(route('despacho', ['paso' => 'subarea']))->assertSee('¿Sobre qué activo?');
        $this->elegir(['paso' => 'activo', 'activo_id' => 0]);
        $this->get(route('despacho'))->assertSee('No hay actividades de catálogo aplicables a este contexto.');
        // Trabajo sin plantilla: la descripción es obligatoria y se muestra escapada.
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'descripcion', 'descripcion' => 'abc'])->assertSessionHasErrors('descripcion');
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'descripcion', 'descripcion' => '  Cambiar luminarias <script>x</script>  '])
            ->assertRedirect(route('despacho', ['paso' => 'accion']));
        $this->get(route('despacho'))->assertSee(['Trabajo sin plantilla', 'Cambiar luminarias &lt;script&gt;'], false)->assertDontSee('<script>x</script>', false)
            ->assertDontSee('Consultar actividad de catálogo');
        $this->assertDatabaseCount('actividades', 0);
    }

    public function test_plantilla_con_varias_reglas_aparece_una_sola_vez(): void
    {
        $e = $this->escenario();
        $repetida = $this->plantilla('REPETIDA');
        foreach ([[NivelAplicacion::Proceso, null], [NivelAplicacion::Subarea, $e['sub']->id], [NivelAplicacion::TipoActivo, $e['gen']->id],
            [NivelAplicacion::Activo, $e['enSub']->id]] as [$nivel, $destino]) {
            $this->regla($repetida, $nivel, $e['p'], $destino);
        }
        $this->actingAs($this->admin());
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id]);
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $e['sub']->id]);
        $this->elegir(['paso' => 'activo', 'activo_id' => $e['enSub']->id]);
        $respuesta = $this->get(route('despacho'));
        $this->assertSame(1, substr_count($respuesta->getContent(), 'value="plantilla-'.$repetida->id.'"'));
        $respuesta->assertSee('Aplica por proceso, subárea, tipo de activo, activo');
    }

    public function test_elementos_inactivos_y_reglas_retiradas_no_se_ofrecen_y_averiado_si(): void
    {
        $e = $this->escenario();
        $inactivo = $this->proceso(['codigo' => 'PR-INACTIVO', 'activo' => false]);
        $subInactiva = $this->subarea($e['p'], ['codigo' => 'SUB-OFF', 'activo' => false]);
        $activoInactivo = $this->activo($e['p'], $e['gen'], ['codigo' => 'GEN-BAJA', 'activo' => false]);
        $retirada = $this->plantilla('RETIRADA');
        $this->regla($retirada, NivelAplicacion::Proceso, $e['p'], null, false);
        $this->regla($this->plantilla('APAGADA', [], false), NivelAplicacion::Proceso, $e['p']);
        $this->actingAs($this->admin());

        $this->get(route('despacho'))->assertSee('ELEC')->assertDontSee('PR-INACTIVO');
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $inactivo->id])->assertSessionHasErrors(['proceso_id' => 'Selecciona uno de los procesos disponibles.']);
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id]);
        $this->get(route('despacho'))->assertDontSee('SUB-OFF');
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $subInactiva->id])->assertSessionHasErrors('subarea_id');
        $this->elegir(['paso' => 'subarea', 'subarea_id' => 0]);
        $this->get(route('despacho'))->assertSee(['GEN-001', 'Averiado'])->assertDontSee('GEN-BAJA');
        $this->elegir(['paso' => 'activo', 'activo_id' => $activoInactivo->id])->assertSessionHasErrors('activo_id');
        $this->elegir(['paso' => 'activo', 'activo_id' => $e['enSub']->id])->assertSessionHasNoErrors();
        $ofrecidas = $this->codigosOfrecidos($this->get(route('despacho')));
        $this->assertNotContains('RETIRADA', $ofrecidas);
        $this->assertNotContains('APAGADA', $ofrecidas);
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$retirada->id])->assertSessionHasErrors('plantilla_id');

        // Retirar el tipo del proceso deja de ofrecer sus reglas de tipo.
        DB::table('proceso_tipo_activo')->update(['activo' => false]);
        $this->assertNotContains('DE-TIPO', $this->codigosOfrecidos($this->get(route('despacho'))));
    }

    public function test_cambiar_una_seleccion_reinicia_las_posteriores_y_repetirla_las_conserva(): void
    {
        $e = $this->escenario();
        $otra = $this->subarea($e['p'], ['codigo' => 'OTRA']);
        $otro = $this->proceso(['codigo' => 'AGUA']);
        $this->actingAs($this->admin());
        $completo = function () use ($e) {
            $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id]);
            $this->elegir(['paso' => 'subarea', 'subarea_id' => $e['sub']->id]);
            $this->elegir(['paso' => 'activo', 'activo_id' => $e['enSub']->id]);
            $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$e['plantillas']['DE-ACTIVO']->id]);
        };
        $completo();
        $this->assertSame(['proceso_id', 'subarea_id', 'activo_id', 'plantilla_id'], array_keys($this->estado()));

        // Repetir el mismo valor conserva lo posterior.
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $e['sub']->id])->assertRedirect(route('despacho', ['paso' => 'accion']));
        $this->assertCount(4, $this->estado());
        // Cambiar la actividad no toca el contexto; cambiar el activo reinicia la actividad.
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'descripcion', 'descripcion' => 'Revisión general']);
        $this->assertSame(['proceso_id' => $e['p']->id, 'subarea_id' => $e['sub']->id, 'activo_id' => $e['enSub']->id, 'descripcion' => 'Revisión general'], $this->estado());
        $this->elegir(['paso' => 'activo', 'activo_id' => 0])->assertRedirect(route('despacho', ['paso' => 'actividad']));
        $this->assertSame(['proceso_id' => $e['p']->id, 'subarea_id' => $e['sub']->id, 'activo_id' => 0], $this->estado());
        // Cambiar la subárea reinicia activo y actividad.
        $completo();
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $otra->id])->assertRedirect(route('despacho', ['paso' => 'activo']));
        $this->assertSame(['proceso_id' => $e['p']->id, 'subarea_id' => $otra->id], $this->estado());
        // Cambiar el proceso reinicia todo lo demás (el nuevo proceso no tiene subáreas: se omite).
        $completo();
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $otro->id])->assertRedirect(route('despacho', ['paso' => 'activo']));
        $this->assertSame(['proceso_id' => $otro->id, 'subarea_id' => 0], $this->estado());
        // Reiniciar borra la selección.
        $this->post(route('despacho.reiniciar'))->assertRedirect(route('despacho'));
        $this->assertSame([], $this->estado());
    }

    public function test_el_contexto_se_revalida_en_cada_consulta(): void
    {
        $e = $this->escenario();
        $operador = $this->lectorCon('operador', $e['p']);
        $this->actingAs($operador);
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id]);
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $e['sub']->id]);
        $this->elegir(['paso' => 'activo', 'activo_id' => $e['enSub']->id]);
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$e['plantillas']['DE-ACTIVO']->id]);

        // Retirar la regla: se descarta solo la actividad.
        DB::table('aplicaciones_catalogo')->where('catalogo_actividad_id', $e['plantillas']['DE-ACTIVO']->id)->update(['activo' => false]);
        $this->get(route('despacho', ['paso' => 'accion']))->assertSee(['ya no está disponible', '¿Qué actividad realizará?']);
        $this->assertArrayNotHasKey('plantilla_id', $this->estado());
        // Inactivar el activo: vuelve al paso de activo.
        $e['enSub']->forceFill(['activo' => false])->save();
        $this->get(route('despacho'))->assertSee('¿Sobre qué activo?');
        $this->assertSame(['proceso_id' => $e['p']->id, 'subarea_id' => $e['sub']->id], $this->estado());
        // Revocar el acceso: se pierde todo y no se revela el proceso.
        $e['p']->usuarios()->updateExistingPivot($operador->id, ['activo' => false]);
        $this->get(route('despacho'))->assertSee(['ya no está disponible', 'No tienes procesos disponibles'])->assertDontSee('Servicios eléctricos');
        $this->assertSame([], $this->estado());
    }

    public function test_aislamiento_entre_procesos_y_peticiones_manipuladas(): void
    {
        $e = $this->escenario();
        $ajeno = $this->proceso(['codigo' => 'SECRETO', 'nombre' => 'Proceso secreto']);
        $subAjena = $this->subarea($ajeno, ['codigo' => 'SUB-SECRETA', 'nombre' => 'Subárea secreta']);
        $tipoAjeno = $this->tipo([$ajeno], ['codigo' => 'TIPO-SECRETO']);
        $activoAjeno = $this->activo($ajeno, $tipoAjeno, ['codigo' => 'ACT-SECRETO', 'nombre' => 'Equipo secreto']);
        $plantillaAjena = $this->plantilla('PLANT-SECRETA', ['nombre' => 'Actividad secreta']);
        $this->regla($plantillaAjena, NivelAplicacion::Proceso, $ajeno);
        $supervisor = $this->lectorCon('supervisor', $e['p']);
        $ajeno->forceFill(['responsable_id' => $supervisor->id])->save();
        $this->actingAs($supervisor);

        $secretos = ['SECRETO', 'Proceso secreto', 'SUB-SECRETA', 'ACT-SECRETO', 'Equipo secreto', 'PLANT-SECRETA', 'Actividad secreta'];
        $this->get(route('despacho'))->assertSee('ELEC')->assertDontSee($secretos);
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $ajeno->id])->assertSessionHasErrors('proceso_id');
        $this->assertSame([], $this->estado());
        // Saltar pasos o enviar campos ajenos al paso.
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$e['plantillas']['GENERAL']->id])->assertSessionHasErrors(['paso' => 'Completa primero los pasos anteriores.']);
        $this->get(route('despacho', ['paso' => 'actividad']))->assertSee(['Completa primero los pasos anteriores.', 'Selecciona el proceso']);
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id, 'activo_id' => $e['enSub']->id])->assertSessionHasErrors('activo_id');
        $this->elegir(['paso' => 'paso-inventado'])->assertSessionHasErrors('paso');
        $this->elegir(['paso' => 'proceso', 'proceso_id' => 'uno'])->assertSessionHasErrors('proceso_id');
        $this->assertSame([], $this->estado());

        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id]);
        // Un error vuelve al paso enviado (no a la última página vista) y muestra el mensaje concreto.
        $this->get(route('despacho', ['paso' => 'proceso']));
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $subAjena->id])->assertRedirect(route('despacho', ['paso' => 'subarea']));
        $this->get(route('despacho', ['paso' => 'subarea']))->assertSee('Selecciona una de las subáreas disponibles para el proceso elegido.')->assertDontSee($secretos);
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $subAjena->id])->assertSessionHasErrors('subarea_id');
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $e['sub']->id]);
        $this->elegir(['paso' => 'activo', 'activo_id' => $activoAjeno->id])->assertSessionHasErrors('activo_id');
        $this->elegir(['paso' => 'activo', 'activo_id' => $e['sinSub']->id])->assertSessionHasErrors('activo_id'); // activo de otra subárea
        $this->elegir(['paso' => 'activo', 'activo_id' => $e['enSub']->id]);
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$plantillaAjena->id])->assertSessionHasErrors('plantilla_id');
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-abc'])->assertSessionHasErrors('modo');
        $this->elegir(['paso' => 'actividad', 'modo' => 'plantilla', 'plantilla_id' => $e['plantillas']['GENERAL']->id, 'descripcion' => 'Mezcla'])
            ->assertSessionHasErrors('descripcion');
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'descripcion', 'descripcion' => str_repeat('x', 501)])->assertSessionHasErrors('descripcion');
        $this->assertSame(['proceso_id' => $e['p']->id, 'subarea_id' => $e['sub']->id, 'activo_id' => $e['enSub']->id], $this->estado());

        // Estado de sesión manipulado (IDs ajenos): se descarta sin revelar nombres.
        session(['despacho.contexto' => ['proceso_id' => $e['p']->id, 'subarea_id' => $subAjena->id, 'activo_id' => $activoAjeno->id]]);
        $this->get(route('despacho', ['paso' => 'accion']))->assertSee(['ya no está disponible', '¿En qué subárea?'])->assertDontSee($secretos);
        session(['despacho.contexto' => ['proceso_id' => $ajeno->id]]);
        $this->get(route('despacho'))->assertDontSee($secretos);
        // Un paso pedido por URL que aún no se alcanzó muestra el primero pendiente.
        $this->get(route('despacho', ['paso' => 'accion']))->assertSee('Selecciona el proceso');
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public static function roles(): array
    {
        return [
            'administrador' => ['administrador', true, true],
            'supervisor' => ['supervisor', false, false],
            'operador' => ['operador', false, false],
            'auditor' => ['auditor', true, false],
        ];
    }

    #[DataProvider('roles')]
    public function test_cuatro_roles_recorren_su_alcance_y_solo_ven_acciones_autorizadas(string $rol, bool $historial, bool $veTodo): void
    {
        $e = $this->escenario();
        $otro = $this->proceso(['codigo' => 'OTRO-PR']);
        $usuario = $rol === 'administrador' ? User::factory()->administrador()->create() : $this->lectorCon($rol, $e['p']);
        $this->actingAs($usuario)->get(route('despacho'))->assertOk()->assertSee('ELEC');
        $veTodo ? $this->get(route('despacho'))->assertSee('OTRO-PR') : $this->get(route('despacho'))->assertDontSee('OTRO-PR');

        $this->elegir(['paso' => 'proceso', 'proceso_id' => $e['p']->id]);
        $this->elegir(['paso' => 'subarea', 'subarea_id' => $e['sub']->id]);
        $this->elegir(['paso' => 'activo', 'activo_id' => $e['enSub']->id]);
        $this->elegir(['paso' => 'actividad', 'seleccion' => 'plantilla-'.$e['plantillas']['DE-ACTIVO']->id]);
        $accion = $this->get(route('despacho'))->assertSee(['Consultar proceso', 'Consultar subárea', 'Consultar ficha del activo', 'Consultar actividad de catálogo']);
        $historial ? $accion->assertSee(['Consultar historial de cambios del activo', 'Consultar historial de cambios del proceso'])
            : $accion->assertDontSee('Consultar historial de cambios');
        // Los enlaces ofrecidos son accesibles para el rol (misma política que las rutas).
        preg_match_all('/<a href="([^"#]+)[^"]*" class="block h-full/', $accion->getContent(), $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $url) {
            $this->get($url)->assertOk();
        }
        $this->assertDatabaseCount('eventos_auditoria', 0);
    }

    public function test_usuario_sin_asignaciones_ve_estado_vacio_y_anonimos_o_inactivos_no_acceden(): void
    {
        $this->proceso(['codigo' => 'ELEC']);
        $this->actingAs($this->lectorCon('operador'))->get(route('despacho'))->assertOk()
            ->assertSee('No tienes procesos disponibles')->assertDontSee('ELEC ·');
        auth()->logout();
        $this->get(route('despacho'))->assertRedirect(route('login'));
        $this->post(route('despacho.seleccionar'), ['paso' => 'proceso', 'proceso_id' => 1])->assertRedirect(route('login'));
        $inactivo = User::factory()->administrador()->inactivo()->create();
        $this->actingAs($inactivo)->get(route('despacho'))->assertRedirect(route('login'));
    }

    public function test_menu_inicio_y_acceso_tras_iniciar_sesion(): void
    {
        foreach (['administrador', 'supervisor', 'operador', 'auditor'] as $rol) {
            $respuesta = $this->actingAs(User::factory()->rol($rol)->create())->get(route('perfil.edit'))->assertOk();
            $html = $respuesta->getContent();
            $this->assertLessThan(strpos($html, 'Mi perfil</a>'), strpos($html, '¿Qué va a trabajar hoy?</a>'));
        }
        $this->get('/')->assertRedirect(route('dashboard'));
    }

    public function test_busqueda_y_paginacion_de_activos(): void
    {
        $p = $this->proceso();
        $tipo = $this->tipo([$p]);
        for ($i = 1; $i <= 14; $i++) {
            $this->activo($p, $tipo, ['codigo' => sprintf('EQ-%03d', $i), 'nombre' => $i === 7 ? 'Bomba especial' : 'Equipo']);
        }
        $this->actingAs($this->admin());
        $this->elegir(['paso' => 'proceso', 'proceso_id' => $p->id]);
        $this->get(route('despacho'))->assertSee(['EQ-001', 'EQ-012', 'Mostrando 1–12 de 14 activos'])->assertDontSee('EQ-013');
        $this->get(route('despacho', ['paso' => 'activo', 'activos' => 2]))->assertSee('EQ-014');
        $this->get(route('despacho', ['paso' => 'activo', 'buscar' => 'especial']))->assertSee('EQ-007')->assertDontSee('EQ-001');
        $this->get(route('despacho', ['paso' => 'activo', 'buscar' => 'no-existe']))->assertSee('Ningún activo coincide con la búsqueda.');
    }

    public function test_un_proceso_nuevo_aparece_sin_cambios_de_codigo(): void
    {
        $operador = $this->lectorCon('operador');
        $this->actingAs($operador)->get(route('despacho'))->assertSee('No tienes procesos disponibles');
        $nuevo = new Proceso;
        $nuevo->forceFill(['codigo' => 'NUEVO-2027', 'nombre' => 'Proceso creado hoy', 'activo' => true])->save();
        $nuevo->usuarios()->attach($operador, ['activo' => true]);
        $this->get(route('despacho'))->assertSee(['NUEVO-2027', 'Proceso creado hoy']);
    }
}
