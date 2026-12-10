<?php

namespace Tests\Feature\Activos;

use App\Actions\Activos\ImportarMatrizActivos;
use App\Enums\DisparadorMantenimiento;
use App\Enums\PeriodicidadMantenimiento;
use App\Models\Activo;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\TareaTrabajo;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Activos\PlantillaMatriz;
use App\Support\Mantenimientos\MatrizMantenimiento;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/** Plan v4, bloque 6: importar la matriz de activos críticos de referencia y exportarla con la misma estructura. */
class ImportarMatrizActivosTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private const PLANILLA = __DIR__.'/../../Fixtures/matriz-activos-criticos-ejemplo.xlsx';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 12, 9, 10, 0, 0, Zona::ZONA)); // miércoles
        $this->admin = User::factory()->administrador()->create();
    }

    private function subir(User $quien)
    {
        return $this->actingAs($quien)->post(route('activos.importar-matriz.previsualizar'), [
            'archivo' => new UploadedFile(self::PLANILLA, 'Matriz_Activos_Criticos.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ]);
    }

    public function test_lectura_de_la_planilla_de_referencia(): void
    {
        $vista = app(ImportarMatrizActivos::class)->leer(self::PLANILLA);
        $this->assertSame(['infraestructuras' => 8, 'activos' => 43, 'planes' => 45, 'tareas' => 345, 'pendientes' => 9], $vista['conteos']);
        $this->assertSame(['Infraestructura Eléctrica', 'Sistema de refrigeración', 'Agua Potable', 'Infraestructura', 'Equipos de seguridad',
            'Maquinaria y Equipo', 'Vehículos', 'Herramientas Tecnológicas'], array_column($vista['procesos'], 'nombre'));
        $this->assertContains('«Cargadores de electricidad (para montacargas)» tiene 6 paso(s) de apoyo (los demás activos tienen 7).', $vista['advertencias']);
        $planta = $vista['procesos'][0]['activos'][0];
        $this->assertSame(['Pruebas de esfuerzo', 'Mantenimiento preventivo'], array_column($planta['planes'], 'nombre'));
        $this->assertCount(7, $planta['planes'][1]['pasos']);
    }

    public function test_mapeo_de_periodos(): void
    {
        $p = fn (string $t) => ImportarMatrizActivos::periodo($t);
        $this->assertSame(PeriodicidadMantenimiento::Mensual, $p('Cuatrimestral / Mensual')['periodicidad']);
        $this->assertSame(PeriodicidadMantenimiento::Cuatrimestral, $p('Cuatrimestral')['periodicidad']);
        $this->assertSame(PeriodicidadMantenimiento::Bimestral, $p('Bimensual')['periodicidad']);
        $this->assertSame(PeriodicidadMantenimiento::Bimestral, $p('Cada dos meses')['periodicidad']);
        $this->assertSame(PeriodicidadMantenimiento::Semestral, $p('Cada 6 meses')['periodicidad']);
        $this->assertSame(['periodicidad' => PeriodicidadMantenimiento::DiasSemana, 'dias_semana' => '1,4'], array_intersect_key($p('Dos veces por semana'), array_flip(['periodicidad', 'dias_semana'])));
        $montacargas = $p('C/250 hrs/ BIMENSUAL');
        $this->assertSame([PeriodicidadMantenimiento::Bimestral, DisparadorMantenimiento::TiempoOUso, '250'], [$montacargas['periodicidad'], $montacargas['disparador'], $montacargas['intervalo_uso']]);
        $this->assertSame(PeriodicidadMantenimiento::Pendiente, $p('pendiente información')['periodicidad']);
        $this->assertSame(PeriodicidadMantenimiento::Pendiente, $p('')['periodicidad']);
    }

    public function test_importacion_completa_sin_duplicar_y_solo_administrador(): void
    {
        $supervisor = $this->crearSupervisor();
        $this->subir($supervisor)->assertForbidden();
        $this->actingAs($supervisor)->get(route('activos.importar-matriz.create'))->assertForbidden();

        $this->actingAs($this->admin)->get(route('activos.index'))->assertOk()->assertSee('Importar matriz (.xlsx)');
        $this->subir($this->admin)->assertOk()->assertSee('data-conteo="activos">43', false)->assertSee('data-conteo="pendientes">9', false)
            ->assertSee('Dos veces por semana')->assertSee('Días específicos de la semana');
        $token = session('importacion_matriz');
        $this->assertCount(1, Storage::disk('privado')->allFiles('importaciones-matriz'));
        $this->post(route('activos.importar-matriz.confirmar'), ['token' => $token])->assertRedirect(route('infraestructuras.index'))
            ->assertSessionHas('status', fn ($s) => str_contains($s, '8 infraestructura(s)') && str_contains($s, '43 activo(s)') && str_contains($s, '345 tarea(s)'));
        $this->assertCount(0, Storage::disk('privado')->allFiles('importaciones-matriz'));

        $this->assertSame([8, 43, 45, 345], [InfraestructuraCritica::query()->count(), Activo::query()->count(), Mantenimiento::query()->count(), TareaTrabajo::query()->count()]);
        $this->assertSame(0, InfraestructuraCritica::query()->has('supervisores')->count());
        $this->assertSame(0, TareaTrabajo::query()->whereNotNull('responsable_id')->count());
        $this->assertSame(1, TipoActivo::query()->where('nombre', 'Cubiertas')->count());
        $this->assertSame(9, Mantenimiento::query()->where('periodicidad', 'pendiente')->count());
        $aires = Mantenimiento::query()->whereHas('activo', fn ($q) => $q->where('nombre', 'Aires Acondicionados'))->sole();
        $this->assertSame(['mensual', 'Cuatrimestral / Mensual', 'programado'], [$aires->periodicidad->value, $aires->periodo_texto, $aires->estado->value]);
        $this->assertSame(8, $aires->tareas()->count());
        $this->assertSame(['Cuatrimestral / Mensual'], $aires->tareas()->pluck('periodo_texto')->unique()->values()->all());
        $cisternas = Mantenimiento::query()->whereHas('activo', fn ($q) => $q->where('nombre', 'Cisternas'))->sole();
        $this->assertSame(['dias_semana', '1,4', '2026-12-10'], [$cisternas->periodicidad->value, $cisternas->dias_semana, $cisternas->fecha_programada->toDateString()]);
        $montacargas = Mantenimiento::query()->whereHas('activo', fn ($q) => $q->where('nombre', 'Montacargas'))->sole();
        $this->assertSame(['bimestral', 'tiempo_o_uso', '250.000'], [$montacargas->periodicidad->value, $montacargas->disparador->value, $montacargas->intervalo_uso]);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'infraestructura.importada']);

        // Volver a importar no duplica.
        $this->subir($this->admin)->assertOk();
        $this->post(route('activos.importar-matriz.confirmar'), ['token' => session('importacion_matriz')])->assertRedirect();
        $this->assertSame([8, 43, 45, 345], [InfraestructuraCritica::query()->count(), Activo::query()->count(), Mantenimiento::query()->count(), TareaTrabajo::query()->count()]);
    }

    public function test_archivo_no_valido_y_token_ajeno(): void
    {
        $this->actingAs($this->admin)->post(route('activos.importar-matriz.previsualizar'), ['archivo' => UploadedFile::fake()->create('matriz.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('archivo');
        $this->post(route('activos.importar-matriz.confirmar'), ['token' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d'])->assertStatus(419);
        $this->assertSame(0, InfraestructuraCritica::query()->count());
    }

    public function test_la_matriz_exportada_conserva_la_estructura_de_la_planilla(): void
    {
        $vista = app(ImportarMatrizActivos::class)->leer(self::PLANILLA);
        app(ImportarMatrizActivos::class)->importar($this->admin, $vista);
        $respuesta = $this->actingAs($this->admin)->get(route('matriz-mantenimiento.descargar', ['anio' => 2026]))->assertOk();
        $archivo = tempnam(sys_get_temp_dir(), 'sigo-matriz-');
        file_put_contents($archivo, $respuesta->getContent());
        $lector = new Reader;
        $lector->open($archivo);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            $this->assertSame('Ruta de trabajo', $hoja->getName());
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            break;
        }
        $lector->close();
        unlink($archivo);

        $enc = collect($filas)->search(fn ($f) => ($f[0] ?? null) === 'PROCESOS CRÍTICOS');
        $this->assertSame(MatrizMantenimiento::ENCABEZADOS, array_slice($filas[$enc], 0, 5));
        $todas = array_slice($filas, $enc + 2);
        // C-6: 345 actividades + una fila «Total INF-xx» por infraestructura + «TOTAL GENERAL» (quien ve importes).
        $totales = array_values(array_filter($todas, fn ($f) => str_starts_with((string) ($f[0] ?? ''), 'Total ') || ($f[0] ?? '') === 'TOTAL GENERAL'));
        $this->assertCount(9, $totales);
        $this->assertSame('Total INF-01 · Infraestructura Eléctrica', $totales[0][0]);
        $this->assertSame('TOTAL GENERAL', end($totales)[0]);
        $datos = array_values(array_filter($todas, fn ($f) => ! in_array($f, $totales, true)));
        $this->assertCount(345, $datos);
        $this->assertSame(['Infraestructura Eléctrica', 'Planta eléctrica de emergencia', 'Pruebas de esfuerzo', 'Semanal'], array_slice($datos[0], 0, 4));
        $aires = collect($datos)->search(fn ($f) => ($f[1] ?? null) === 'Aires Acondicionados');
        $this->assertSame(['Mantenimiento preventivo', 'Cuatrimestral / Mensual'], [$datos[$aires][2], $datos[$aires][3]]);
        // Diciembre: planes desde el 9/12 (semana 2) y Cisternas lunes y jueves (semanas 2, 3, 4).
        $this->assertSame('P', $datos[$aires][5 + 44 + 1]);
        $servidores = collect($datos)->search(fn ($f) => ($f[1] ?? null) === 'Servidores');
        $this->assertSame('Pendiente información', $datos[$servidores][3]);
        $this->assertSame([], array_filter(array_slice($datos[$servidores], 5, 48), fn ($v) => $v !== '' && $v !== null));
    }

    public function test_matriz_en_pdf_con_los_mismos_filtros_y_totales_en_pantalla(): void
    {
        app(ImportarMatrizActivos::class)->importar($this->admin, app(ImportarMatrizActivos::class)->leer(self::PLANILLA));
        $infra = InfraestructuraCritica::query()->where('codigo', 'INF-02')->firstOrFail();
        $pdf = $this->actingAs($this->admin)->get(route('matriz-mantenimiento.pdf', ['anio' => 2026, 'infraestructura' => $infra->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $html = $this->get(route('matriz-mantenimiento.index', ['anio' => 2026, 'infraestructura' => $infra->id]))->assertOk()
            ->assertSee('data-total-infraestructura', false)->assertSee('Total INF-02 · Sistema de refrigeración')->assertSee('TOTAL GENERAL')
            ->assertSee('Descargar PDF')->getContent();
        $this->assertSame(24, substr_count($html, 'data-fila-matriz'));
        $this->get(route('matriz-mantenimiento.index', ['anio' => 2026, 'ejecucion' => 'externa']))->assertOk()->assertSee('data-aviso-sin-asignar', false);
        // El supervisor sin infraestructuras a cargo no ve costos ni totales.
        $supervisor = $this->crearSupervisor();
        $this->actingAs($supervisor)->get(route('matriz-mantenimiento.index'))->assertOk()->assertDontSee('data-total-general', false);
    }

    /** La plantilla descargable se importa sin errores ni advertencias (misma estructura que lee la importación). */
    public function test_plantilla_descargable_se_importa_sin_problemas(): void
    {
        $this->actingAs($this->admin)->get(route('activos.importar-matriz.create'))->assertOk()
            ->assertSee(route('activos.importar-matriz.plantilla'), false)->assertSee('Descargar plantilla (.xlsx)');
        $respuesta = $this->get(route('activos.importar-matriz.plantilla'))->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('plantilla-matriz-activos-criticos.xlsx', (string) $respuesta->headers->get('Content-Disposition'));
        $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        file_put_contents($ruta, $respuesta->getContent());

        // Hojas: «Ruta de trabajo» primero (la que se importa) e «Instrucciones» con los períodos válidos.
        $lector = new Reader;
        $lector->open($ruta);
        $hojas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            $hojas[$hoja->getName()] = array_map(fn ($f) => $f->toArray(), iterator_to_array($hoja->getRowIterator(), false));
        }
        $lector->close();
        $this->assertSame(['Ruta de trabajo', 'Instrucciones'], array_keys($hojas));
        $this->assertSame(['PROCESOS CRÍTICOS', 'ACTIVOS', 'Actividad', 'PERIODO', 'RESPONSABLE (ASIGNAR)', 'ENERO'], array_slice($hojas['Ruta de trabajo'][2], 0, 6));
        $this->assertStringContainsString('Períodos que reconoce SIGO', implode(' ', array_map(fn ($f) => (string) ($f[0] ?? ''), $hojas['Instrucciones'])));

        // Se lee sin advertencias, con todos los períodos del ejemplo reconocidos.
        $vista = app(ImportarMatrizActivos::class)->leer($ruta);
        $this->assertSame(['infraestructuras' => 2, 'activos' => 4, 'planes' => 5, 'tareas' => 33, 'pendientes' => 1], $vista['conteos']);
        $this->assertSame([], $vista['advertencias']);
        // Cada período de la hoja «Instrucciones» se reconoce (solo «Pendiente información» queda pendiente).
        foreach (PlantillaMatriz::PERIODOS as [$ejemplo]) {
            $texto = str_replace(' (o vacío)', '', $ejemplo);
            $esperaPendiente = str_starts_with($texto, 'Pendiente');
            $this->assertSame($esperaPendiente, ImportarMatrizActivos::periodo($texto)['periodicidad'] === PeriodicidadMantenimiento::Pendiente, $texto);
        }

        // Y el flujo completo de la pantalla: vista previa y confirmación.
        $this->post(route('activos.importar-matriz.previsualizar'), [
            'archivo' => new UploadedFile($ruta, 'plantilla-matriz-activos-criticos.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertOk()->assertSee('data-vista-previa-matriz', false)->assertDontSee('Advertencias');
        $this->post(route('activos.importar-matriz.confirmar'), ['token' => session('importacion_matriz')])->assertRedirect(route('infraestructuras.index'));
        $this->assertSame(2, InfraestructuraCritica::query()->count());
        $this->assertSame(4, Activo::query()->count());
        $camion = Mantenimiento::query()->whereHas('activo', fn ($q) => $q->where('nombre', 'Camión de carga'))->sole();
        $this->assertSame([DisparadorMantenimiento::TiempoOUso, 5000.0], [$camion->disparador, (float) $camion->intervalo_uso]);
        @unlink($ruta);

        // Solo el Administrador descarga la plantilla (como la importación).
        $operador = $this->crearOperador(InfraestructuraCritica::query()->firstOrFail());
        $this->actingAs($operador)->get(route('activos.importar-matriz.plantilla'))->assertForbidden();
    }
}
