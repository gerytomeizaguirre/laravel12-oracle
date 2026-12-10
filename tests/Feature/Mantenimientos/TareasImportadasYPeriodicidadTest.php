<?php

namespace Tests\Feature\Mantenimientos;

use App\Actions\Activos\ImportarMatrizActivos;
use App\Models\Activo;
use App\Models\Mantenimiento;
use App\Models\Proveedor;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Tareas importadas de la matriz: se asignan a personal interno o a una empresa externa (al reasignarlas, al editarlas
 * y al crear tareas nuevas). Cambiar la periodicidad de un plan importado cambia lo que muestran la matriz, su XLSX y
 * su PDF, la ficha del mantenimiento y sus tareas.
 */
class TareasImportadasYPeriodicidadTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private const PLANILLA = __DIR__.'/../../Fixtures/matriz-activos-criticos-ejemplo.xlsx';

    private User $admin;

    private User $supervisor;

    private User $operador;

    private Proveedor $empresa;

    /** «Pruebas de esfuerzo» de la planta eléctrica: plan semanal importado (INF-01). */
    private Mantenimiento $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 12, 9, 10, 0, 0, Zona::ZONA));
        $this->admin = User::factory()->administrador()->create();
        $importar = app(ImportarMatrizActivos::class);
        $importar->importar($this->admin, $importar->leer(self::PLANILLA));
        $planta = Activo::query()->where('nombre', 'Planta eléctrica de emergencia')->sole();
        $this->plan = Mantenimiento::query()->where('activo_id', $planta->id)->where('nombre', 'Pruebas de esfuerzo')->sole();
        $this->supervisor = $this->crearSupervisor();
        $planta->infraestructura->supervisores()->attach($this->supervisor->id, ['asignado_por_id' => $this->admin->id]);
        $this->operador = $this->crearOperador($planta->infraestructura);
        $this->empresa = (new Proveedor)->forceFill(['codigo' => 'CTR-1', 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(),
            'razon_social' => 'Constructora Norte S. A.', 'razon_clave' => 'constructora norte', 'contacto_comercial' => 'Ana', 'correo' => 'ventas@example.test',
            'telefono' => '555', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $this->empresa->save();
        $this->travelTo(CarbonImmutable::create(2026, 12, 11, 10, 0, 0, Zona::ZONA)); // la fecha prevista de lo importado ya pasó
    }

    private function reasignar(TareaTrabajo $t, array $datos)
    {
        return $this->actingAs($this->supervisor)->patch(route('tareas-trabajo.responsable', $t), $datos);
    }

    private function matriz(): string
    {
        return (string) $this->actingAs($this->admin)->get(route('matriz-mantenimiento.index', ['anio' => 2026]))->assertOk()->getContent();
    }

    /** @return list<list<mixed>> filas de la matriz exportada en XLSX */
    private function matrizXlsx(): array
    {
        $archivo = tempnam(sys_get_temp_dir(), 'sigo-matriz-');
        file_put_contents($archivo, $this->actingAs($this->admin)->get(route('matriz-mantenimiento.descargar', ['anio' => 2026]))->assertOk()->getContent());
        $lector = new Reader;
        $lector->open($archivo);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            break;
        }
        $lector->close();
        unlink($archivo);

        return $filas;
    }

    public function test_tarea_importada_se_reasigna_a_empresa_externa_y_de_vuelta_a_personal_interno(): void
    {
        $tarea = $this->plan->tareas()->orderBy('id')->firstOrFail();
        $this->assertSame(['propio', null], [$tarea->ejecutor, $tarea->responsable_id]);

        // «Reasignar» ofrece personal interno y empresa externa (en la ficha del mantenimiento y en la de la tarea).
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $this->plan))->assertOk()
            ->assertSee('data-reasignar-tarea', false)->assertSee('reasignar-contratista-'.$tarea->id, false)->assertSee('Constructora Norte S. A.');
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.show', $tarea))->assertOk()->assertSee('reasignar-contratista-'.$tarea->id, false);

        // Validación: empresa externa exige la empresa; personal interno exige el operador; un proveedor inactivo no sirve.
        $this->reasignar($tarea, ['ejecutor' => 'contratista'])->assertSessionHasErrorsIn('reasignar'.$tarea->id, 'contratista_id');
        $this->reasignar($tarea, ['ejecutor' => 'propio'])->assertSessionHasErrorsIn('reasignar'.$tarea->id, 'responsable_id');
        $inactivo = $this->empresa->replicate()->forceFill(['codigo' => 'CTR-2', 'razon_clave' => 'otra', 'activo' => false, 'token_envio' => (string) Str::uuid()]);
        $inactivo->save();
        $this->reasignar($tarea, ['ejecutor' => 'contratista', 'contratista_id' => $inactivo->id])->assertSessionHasErrorsIn('reasignar'.$tarea->id, 'contratista_id');
        // Un operador no gestiona la tarea.
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.responsable', $tarea), ['ejecutor' => 'contratista', 'contratista_id' => $this->empresa->id])->assertForbidden();

        // Primero a un operador, con otro operador adicional; luego a la empresa: quedan sin operadores.
        $otro = $this->crearOperador($this->plan->activo->infraestructura);
        $this->reasignar($tarea, ['ejecutor' => 'propio', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->put(route('tareas-trabajo.operadores', $tarea), ['operadores' => [$otro->id]])->assertSessionHasNoErrors();
        $this->reasignar($tarea, ['ejecutor' => 'contratista', 'contratista_id' => $this->empresa->id, 'costo_contratacion' => '1,250.50'])->assertSessionHasNoErrors();
        $tarea->refresh();
        $this->assertSame(['contratista', $this->empresa->id, '1250.50', null, 0],
            [$tarea->ejecutor, (int) $tarea->contratista_id, $tarea->costo_contratacion, $tarea->responsable_id, $tarea->operadores()->count()]);
        $this->assertDatabaseHas('eventos_mantenimiento', ['accion' => 'tarea.reasignada', 'tarea_trabajo_id' => $tarea->id]);

        // Se refleja en los costos (contratación de la empresa), en la matriz y en el reporte de gastos.
        $lineas = app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(mantenimientoId: $this->plan->id));
        $this->assertSame([125050], $lineas->where('concepto', 'contratacion')->pluck('centavos')->values()->all());
        $this->assertStringContainsString('Externo: Constructora Norte', $this->matriz());
        $this->actingAs($this->admin)->get(route('reportes.index', ['reporte' => 'gastos', 'desde' => '2026-12-01', 'hasta' => '2026-12-31', 'ejecucion' => 'externa']))
            ->assertOk()->assertSee('Constructora Norte');

        // De vuelta a personal interno: deja de ser externa y pierde el monto.
        $this->reasignar($tarea, ['ejecutor' => 'propio', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $tarea->refresh();
        $this->assertSame(['propio', null, null, $this->operador->id], [$tarea->ejecutor, $tarea->contratista_id, $tarea->costo_contratacion, (int) $tarea->responsable_id]);
        $this->assertSame([], app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(mantenimientoId: $this->plan->id))->where('concepto', 'contratacion')->all());
        $this->assertStringNotContainsString('Externo: Constructora Norte', $this->matriz());
        $this->assertStringContainsString($this->operador->name, $this->matriz());
    }

    public function test_tarea_importada_y_tarea_nueva_admiten_interno_y_externo_al_editar_y_al_crear(): void
    {
        // Edición completa de una tarea importada (fecha prevista ya pasada, sin cambiarla).
        $tarea = $this->plan->tareas()->orderBy('id')->firstOrFail();
        $this->actingAs($this->supervisor)->get(route('tareas-trabajo.edit', $tarea))->assertOk()->assertSee('value="contratista"', false)->assertSee('Constructora Norte S. A.');
        $editar = fn (array $d) => $this->actingAs($this->supervisor)->put(route('tareas-trabajo.update', $tarea),
            $d + ['descripcion' => $tarea->descripcion, 'fecha_prevista' => $tarea->fecha_prevista->format('Y-m-d')]);
        $editar(['ejecutor' => 'contratista', 'contratista_id' => $this->empresa->id, 'costo_contratacion' => '300'])->assertSessionHasNoErrors();
        $this->assertSame(['contratista', '300.00'], [$tarea->fresh()->ejecutor, $tarea->fresh()->costo_contratacion]);
        $editar(['ejecutor' => 'propio'])->assertSessionHasNoErrors();
        $this->assertSame(['propio', null], [$tarea->fresh()->ejecutor, $tarea->fresh()->contratista_id]);

        // Tarea nueva en el plan importado: personal interno y empresa externa.
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $this->plan))->assertOk()->assertSee('id="tarea-contratista"', false);
        $nueva = fn (array $d) => $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $this->plan), $d + ['fecha_prevista' => '2026-12-20']);
        $nueva(['descripcion' => 'Revisión con operador', 'ejecutor' => 'propio', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $nueva(['descripcion' => 'Revisión con empresa', 'ejecutor' => 'contratista', 'contratista_id' => $this->empresa->id, 'costo_contratacion' => '800'])->assertSessionHasNoErrors();
        $this->assertSame(['propio', $this->operador->id], [TareaTrabajo::query()->where('descripcion', 'Revisión con operador')->value('ejecutor'),
            (int) TareaTrabajo::query()->where('descripcion', 'Revisión con operador')->value('responsable_id')]);
        $externa = TareaTrabajo::query()->where('descripcion', 'Revisión con empresa')->sole();
        $this->assertSame(['contratista', $this->empresa->id, '800.00'], [$externa->ejecutor, (int) $externa->contratista_id, $externa->costo_contratacion]);

        // La tarea nueva también se reasigna en ambos sentidos.
        $this->reasignar($externa, ['ejecutor' => 'propio', 'responsable_id' => $this->operador->id])->assertSessionHasNoErrors();
        $this->assertSame('propio', $externa->fresh()->ejecutor);
        $this->reasignar($externa, ['ejecutor' => 'contratista', 'contratista_id' => $this->empresa->id])->assertSessionHasNoErrors();
        $this->assertSame(['contratista', null], [$externa->fresh()->ejecutor, $externa->fresh()->costo_contratacion]);
    }

    public function test_cambiar_la_periodicidad_cambia_la_matriz_su_xlsx_y_pdf_y_las_pantallas(): void
    {
        $this->assertSame(['semanal', 'Semanal'], [$this->plan->periodicidad->value, $this->plan->periodo_texto]);
        $this->assertSame(['Semanal'], $this->plan->tareas()->pluck('periodo_texto')->unique()->values()->all());
        $fila = fn () => collect($this->matrizXlsx())->first(fn ($f) => ($f[1] ?? null) === 'Planta eléctrica de emergencia' && ($f[2] ?? null) === 'Pruebas de esfuerzo');
        $this->assertSame('Semanal', $fila()[3]);

        // Solo cambiar el nombre no toca el texto de la matriz.
        $datos = ['nombre' => 'Pruebas de esfuerzo', 'descripcion' => $this->plan->descripcion, 'periodicidad' => 'semanal', 'disparador' => 'tiempo',
            'periodo_texto' => 'Semanal', 'fecha_programada' => $this->plan->fecha_programada->format('Y-m-d')];
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $this->plan), ['descripcion' => 'Prueba de carga'] + $datos)->assertSessionHasNoErrors();
        $this->assertSame('Semanal', $this->plan->fresh()->periodo_texto);

        // Semanal -> Mensual con el texto como estaba: el texto viejo se quita del plan y de sus tareas.
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $this->plan), ['periodicidad' => 'mensual'] + $datos)->assertSessionHasNoErrors();
        $this->plan->refresh();
        $this->assertSame(['mensual', null, 'Mensual'], [$this->plan->periodicidad->value, $this->plan->periodo_texto, $this->plan->periodoVisible()]);
        $this->assertSame([null], $this->plan->tareas()->pluck('periodo_texto')->unique()->values()->all());
        $this->assertSame('Mensual', $fila()[3]);
        $html = $this->matriz();
        $this->assertMatchesRegularExpression('/Pruebas de esfuerzo.{0,400}Mensual/s', $html);
        $pdf = $this->actingAs($this->admin)->get(route('matriz-mantenimiento.pdf', ['anio' => 2026]))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $this->plan))->assertOk()->assertSee('Mensual');
        $this->assertDatabaseHas('eventos_mantenimiento', ['accion' => 'mantenimiento.actualizado', 'mantenimiento_id' => $this->plan->id]);

        // Cambiar la periodicidad escribiendo un texto propio lo conserva (y una tarea con texto propio también).
        $tarea = $this->plan->tareas()->orderBy('id')->firstOrFail();
        $tarea->forceFill(['periodo_texto' => 'Cada mes, primera semana'])->save();
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $this->plan),
            ['periodicidad' => 'trimestral', 'periodo_texto' => 'Trimestral (enero, abril, julio, octubre)'] + $datos)->assertSessionHasNoErrors();
        $this->assertSame(['trimestral', 'Trimestral (enero, abril, julio, octubre)'], [$this->plan->fresh()->periodicidad->value, $this->plan->fresh()->periodo_texto]);
        $this->assertSame('Cada mes, primera semana', $tarea->fresh()->periodo_texto);

        // Y de nuevo sin tocar el texto: se quita el del plan; el propio de la tarea se respeta.
        $this->actingAs($this->supervisor)->put(route('mantenimientos.update', $this->plan),
            ['periodicidad' => 'semestral', 'periodo_texto' => 'Trimestral (enero, abril, julio, octubre)'] + $datos)->assertSessionHasNoErrors();
        $this->assertSame(['semestral', 'Semestral'], [$this->plan->fresh()->periodicidad->value, $this->plan->fresh()->periodoVisible()]);
        $this->assertSame('Cada mes, primera semana', $tarea->fresh()->periodo_texto);
        $this->assertSame('Semestral', $this->plan->fresh()->periodo_texto ?? $this->plan->fresh()->periodoVisible());
        $xlsx = $fila();
        $this->assertSame('Cada mes, primera semana', $xlsx[3]); // la tarea conserva su texto propio en la matriz
    }
}
