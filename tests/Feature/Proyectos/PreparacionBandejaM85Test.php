<?php

namespace Tests\Feature\Proyectos;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoRequisito;
use App\Models\Area;
use App\Models\Contrato;
use App\Models\EntregableProyecto;
use App\Models\HitoProyecto;
use App\Models\Operacion;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Queries\Proyectos\PreparacionModalidadProyecto;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\TestCase;

/**
 * M8.5: estado de preparación en la bandeja de proyectos. Reutiliza PreparacionModalidadProyecto (mismos requisitos que
 * la ficha) y resume cumplido / bloqueado / no verificable por modalidad. Fecha fija 2027-04-12.
 */
class PreparacionBandejaM85Test extends TestCase
{
    use ContextoCatalogo, RefreshDatabase;

    private User $admin;

    private User $laura;

    private User $pedro;

    private Proceso $elec;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2027, 4, 12, 9, 0, 0, Operacion::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $area->id]);
        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $area->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $area->id]);
        foreach ([$this->laura, $this->pedro] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $area->supervisores()->attach($this->laura->id);
    }

    private function proyecto(string $modalidad, string $nombre): Proyecto
    {
        $this->travel(4)->seconds();
        $this->actingAs($this->laura)->post(route('proyectos.store'), [
            'nombre' => $nombre, 'objetivo' => 'Sustituir protecciones obsoletas del tablero principal.',
            'alcance' => 'Ingeniería, sustitución de interruptores y pruebas.', 'modalidad' => $modalidad,
            'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => '2027-04-10', 'fecha_limite' => '2027-05-30',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return Proyecto::query()->latest('id')->firstOrFail();
    }

    private function hito(Proyecto $proyecto): HitoProyecto
    {
        $this->travel(4)->seconds();
        $this->actingAs($this->laura)->post(route('proyectos.hitos.store', $proyecto), [
            'nombre' => 'Ingeniería de detalle', 'resultado_esperado' => 'Planos y memoria de cálculo aprobables.', 'descripcion' => '',
            'fecha_inicio' => '2027-04-10', 'fecha_fin' => '2027-05-20', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return HitoProyecto::query()->latest('id')->firstOrFail();
    }

    private function entregable(Proyecto $proyecto, HitoProyecto $hito, string $tipo, string $nombre): EntregableProyecto
    {
        $this->travel(4)->seconds();
        $this->actingAs($this->laura)->post(route('proyectos.entregables.store', [$proyecto, $hito]), [
            'nombre' => $nombre, 'descripcion' => 'Resultado verificable del entregable.',
            'criterio_aceptacion' => 'Revisado contra la norma sin observaciones abiertas.',
            'fecha_comprometida' => '2027-05-15', 'tipo_ejecucion' => $tipo, 'actividad_id' => '', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        return EntregableProyecto::query()->latest('id')->firstOrFail();
    }

    private function asignarInterno(Proyecto $proyecto, EntregableProyecto $entregable): void
    {
        $this->travel(4)->seconds();
        $this->actingAs($this->laura)->post(route('proyectos.asignaciones.store', [$proyecto, $entregable]), [
            'tipo' => 'interna', 'usuario_id' => $this->pedro->id, 'responsabilidad' => 'Elaborar y entregar el resultado comprometido.',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** @return array{0: Contrato, 1: Proveedor} contrato formalizado y documentado (acreditado) */
    private function contrato(Proyecto $proyecto): array
    {
        $this->travel(4)->seconds();
        $this->actingAs($this->admin)->post(route('proveedores.store'), [
            'razon_social' => 'Proveedor '.Str::random(6), 'contacto_comercial' => 'Oficina comercial', 'correo' => 'contacto@ejemplo.test',
            'telefono' => '2222-2222', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $proveedor = Proveedor::query()->latest('id')->firstOrFail();
        $this->travel(4)->seconds();
        $this->post(route('contratos.store', $proyecto), [
            'referencia' => 'REF-'.Str::random(6), 'objeto' => 'Montaje eléctrico', 'alcance' => 'Montaje y pruebas del tablero.',
            'valor' => '1000.00', 'moneda' => 'HNL', 'fecha_inicio' => '2027-04-01', 'fecha_vencimiento' => '2027-12-31',
            'proveedor_ids' => [$proveedor->id], 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $contrato = Contrato::query()->latest('id')->firstOrFail();
        $this->travel(4)->seconds();
        $this->post(route('contratos.documentos.store', $contrato), ['version' => $contrato->version, 'token_envio' => (string) Str::uuid(),
            'tipo' => 'contrato', 'archivo' => UploadedFile::fake()->create('contrato.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors()->assertRedirect();
        $this->patch(route('contratos.estado', $contrato), ['version' => $contrato->version, 'estado' => 'formalizado',
            'fecha_formalizacion' => '2027-04-02', 'motivo' => 'Firmado por las partes'])->assertSessionHasNoErrors()->assertRedirect();

        return [$contrato->fresh(), $proveedor];
    }

    private function asignarExterno(Proyecto $proyecto, EntregableProyecto $entregable, Contrato $contrato, Proveedor $proveedor): void
    {
        $this->travel(4)->seconds();
        $this->actingAs($this->laura)->post(route('proyectos.asignaciones.store', [$proyecto, $entregable]), [
            'tipo' => 'externa', 'contrato_proveedor' => $contrato->id.':'.$proveedor->id, 'responsabilidad' => 'Montaje y pruebas del tablero.',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    /** Nueve proyectos: interna, externa y mixta en estado cumplido, bloqueado y no verificable. @return array<string, Proyecto> */
    private function escenarios(): array
    {
        $p = [];
        // Interna
        $p['interna_no_verificable'] = $this->proyecto('interna', 'Interna sin hitos');
        $p['interna_bloqueado'] = $this->proyecto('interna', 'Interna sin ejecutor');
        $this->entregable($p['interna_bloqueado'], $this->hito($p['interna_bloqueado']), 'interna', 'Planos');
        $p['interna_cumplido'] = $this->proyecto('interna', 'Interna preparada');
        $this->asignarInterno($p['interna_cumplido'], $this->entregable($p['interna_cumplido'], $this->hito($p['interna_cumplido']), 'interna', 'Planos'));
        // Externa: un contrato acreditado sin trabajo planificado no acredita la preparación.
        $p['externa_no_verificable'] = $this->proyecto('externa', 'Externa solo con contrato');
        $this->contrato($p['externa_no_verificable']);
        $p['externa_bloqueado'] = $this->proyecto('externa', 'Externa sin contrato');
        $this->entregable($p['externa_bloqueado'], $this->hito($p['externa_bloqueado']), 'externa', 'Montaje');
        $p['externa_cumplido'] = $this->proyecto('externa', 'Externa preparada');
        [$contrato, $proveedor] = $this->contrato($p['externa_cumplido']);
        $this->asignarExterno($p['externa_cumplido'], $this->entregable($p['externa_cumplido'], $this->hito($p['externa_cumplido']), 'externa', 'Montaje'), $contrato, $proveedor);
        // Mixta: sin entregables externos la parte externa no es verificable (colección vacía).
        $p['mixta_no_verificable'] = $this->proyecto('mixta', 'Mixta sin parte externa');
        $this->contrato($p['mixta_no_verificable']);
        $this->asignarInterno($p['mixta_no_verificable'], $this->entregable($p['mixta_no_verificable'], $this->hito($p['mixta_no_verificable']), 'interna', 'Planos'));
        $p['mixta_bloqueado'] = $this->proyecto('mixta', 'Mixta con interno sin ejecutor');
        [$contrato, $proveedor] = $this->contrato($p['mixta_bloqueado']);
        $hito = $this->hito($p['mixta_bloqueado']);
        $this->entregable($p['mixta_bloqueado'], $hito, 'interna', 'Planos');
        $this->asignarExterno($p['mixta_bloqueado'], $this->entregable($p['mixta_bloqueado'], $hito, 'externa', 'Montaje'), $contrato, $proveedor);
        $p['mixta_cumplido'] = $this->proyecto('mixta', 'Mixta preparada');
        [$contrato, $proveedor] = $this->contrato($p['mixta_cumplido']);
        $hito = $this->hito($p['mixta_cumplido']);
        $this->asignarInterno($p['mixta_cumplido'], $this->entregable($p['mixta_cumplido'], $hito, 'interna', 'Planos'));
        $this->asignarExterno($p['mixta_cumplido'], $this->entregable($p['mixta_cumplido'], $hito, 'externa', 'Montaje'), $contrato, $proveedor);

        return $p;
    }

    public function test_bandeja_muestra_la_preparacion_real_por_modalidad_coherente_con_la_ficha(): void
    {
        $proyectos = $this->escenarios();
        $esperado = ['cumplido' => EstadoRequisito::Cumplido, 'bloqueado' => EstadoRequisito::Pendiente, 'no_verificable' => EstadoRequisito::NoVerificable];
        $bandeja = $this->actingAs($this->laura)->get(route('proyectos.index'))->assertOk()
            ->assertSee('Preparación (M8)')->assertSee('no equivale a la autorización técnica M5', false);
        $html = $bandeja->getContent();

        foreach ($proyectos as $clave => $proyecto) {
            $estado = $esperado[Str::after($clave, '_')];
            $this->assertSame($estado, PreparacionModalidadProyecto::resumen(app(PreparacionModalidadProyecto::class)->requisitos($proyecto->fresh()))['estado'], $clave);
            // Bandeja: la fila del proyecto muestra ese estado.
            $fila = Str::betweenFirst(Str::after($html, route('proyectos.show', $proyecto).'"'), '</td>', '</tr>');
            $this->assertStringContainsString('data-preparacion-proyecto="'.$estado->value.'"', $fila, $clave);
            // Ficha: mismo estado global.
            $this->get(route('proyectos.show', $proyecto))->assertOk()->assertSee('data-estado-preparacion="'.$estado->value.'"', false);
            // Calcular la preparación no cambia el estado administrativo de la orden central ni la autoriza.
            $this->assertSame(EstadoOperacion::Borrador, $proyecto->operacion->fresh()->estado, $clave);
            $this->assertSame(0, $proyecto->operacion->solicitudesAutorizacion()->count(), $clave);
        }
        // Explicación breve con los requisitos faltantes; sin porcentajes de preparación.
        $fila = Str::betweenFirst(Str::after($html, route('proyectos.show', $proyectos['externa_bloqueado']).'"'), '</td>', '</tr>');
        $this->assertStringContainsString('Contratistas y contratos vigentes (M8.2): bloqueado', $fila);
        $this->assertStringNotContainsString('%', Str::betweenFirst($fila, 'data-preparacion-proyecto', '</td>'));
    }

    public function test_lote_reutiliza_el_mismo_algoritmo_con_consultas_constantes_y_respeta_filtros_y_alcance(): void
    {
        $proyectos = $this->escenarios();
        $coleccion = Proyecto::query()->whereIn('id', collect($proyectos)->pluck('id'))->with('operacion')->get();
        $servicio = app(PreparacionModalidadProyecto::class);
        $principal = fn (string $q) => preg_match('/^select .*? from "(\w+)"/', $q, $m) ? $m[1] : null;
        $medir = function (iterable $proyectos) use ($servicio, $principal) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $resultado = $servicio->paraProyectos(collect($proyectos));
            $porTabla = collect(DB::getQueryLog())->pluck('query')->map($principal)->countBy();
            DB::disableQueryLog();

            return [$resultado, $porTabla];
        };
        [$lote, $nueve] = $medir($coleccion);
        [, $tres] = $medir($coleccion->whereIn('id', [$proyectos['interna_cumplido']->id, $proyectos['externa_cumplido']->id, $proyectos['mixta_cumplido']->id]));
        // Las colecciones del cronograma y los contratos se cargan en bloque: el número de consultas no crece por proyecto.
        foreach (['entregables_proyecto', 'hitos_proyecto', 'contratos', 'asignaciones_ejecutor'] as $tabla) {
            $this->assertLessThanOrEqual(2, $nueve[$tabla] ?? 0, $tabla);
            $this->assertSame($tres[$tabla] ?? 0, $nueve[$tabla] ?? 0, $tabla);
        }
        foreach ($coleccion as $proyecto) {
            $individual = array_map(fn ($r) => [$r->clave, $r->estado, $r->detalle], $servicio->requisitos($proyecto));
            $this->assertSame($individual, array_map(fn ($r) => [$r->clave, $r->estado, $r->detalle], $lote[$proyecto->id]), $proyecto->codigo);
        }
        $this->assertSame([], $servicio->paraProyectos(collect()));

        // Filtro antes de calcular: solo filas externas.
        $externas = $this->actingAs($this->laura)->get(route('proyectos.index', ['modalidad' => 'externa']))->assertOk();
        $this->assertSame(3, substr_count($externas->getContent(), 'data-preparacion-proyecto='));
        // Alcance: el Operador solo ve los proyectos donde participa (no los demás ni su preparación).
        $operador = $this->actingAs($this->pedro)->get(route('proyectos.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('proyectos.show', $proyectos['externa_bloqueado']).'"', $operador);
        $this->assertSame(substr_count($operador, 'data-preparacion-proyecto='), substr_count($operador, '<tr class="border-b align-top">'));
    }
}
