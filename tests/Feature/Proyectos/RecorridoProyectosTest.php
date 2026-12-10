<?php

namespace Tests\Feature\Proyectos;

use App\Models\InfraestructuraCritica;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\ProyectoInfraestructura;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * Recorrido completo de proyectos con gastos y reportes:
 * - P1, infraestructura existente e híbrido: dos operadores con horas, materiales pedidos, entregados y usados, dos
 *   contratistas (monto al crear, corregido después y monto al recibir la factura); recepción por su Supervisor.
 * - P2, infraestructura nueva y externo: dos tareas de contratista que superan el presupuesto institucional; la recibe
 *   el Administrador y la infraestructura queda incorporada.
 * - P3, existente e interno: se cancela a mitad de camino con horas ya trabajadas.
 * Después se comprueba que costos, saldos devueltos, cuentas del presupuesto, reportes (pantalla, XLSX y PDF), la
 * ficha del proyecto y su Excel de Contabilidad muestran exactamente lo registrado, con el alcance de cada rol.
 */
class RecorridoProyectosTest extends TestCase
{
    use ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private User $admin;

    private User $sara;      // Supervisora del centro de datos

    private User $diego;     // Supervisor designado para la infraestructura nueva

    private User $ana;       // operadora, Q 50.00/h

    private User $beto;      // operador, Q 80.00/h

    private InfraestructuraCritica $dc;

    private Proveedor $norte;

    private Proveedor $sur;

    private PresupuestoAnual $presupuesto;

    private Material $cable;   // Q 20.00 por metro

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA)); // lunes
        $this->admin = User::factory()->administrador()->create(['name' => 'Admin Recorrido']);
        $this->sara = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $this->diego = $this->crearSupervisor(['name' => 'Diego Designado']);
        $this->dc = $this->crearInfraestructura($this->sara, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $this->ana = $this->crearOperador($this->dc, ['name' => 'Ana Operadora']);
        $this->beto = $this->crearOperador($this->dc, ['name' => 'Beto Operador']);
        $this->ana->forceFill(['tarifa_hora' => '50.00'])->save();
        $this->beto->forceFill(['tarifa_hora' => '80.00'])->save();
        $this->norte = $this->contratista('CTR-1', 'Servicios Norte S. A.');
        $this->sur = $this->contratista('CTR-2', 'Técnica del Sur S. de R. L.');

        $moneda = (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000'])->assertSessionHasNoErrors();
        $this->presupuesto = PresupuestoAnual::query()->sole();
        $this->actingAs($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->dc->id, 'monto' => '200000'])->assertSessionHasNoErrors();

        // Inventario del centro de datos: 50 m de cable a Q 20.00.
        $this->actingAs($this->sara)->post(route('materiales.store'), ['codigo' => 'CAB-01', 'nombre' => 'Cable UTP', 'unidad' => 'metros',
            'infraestructura_id' => $this->dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->cable = Material::query()->sole();
        $this->post(route('materiales.entrada', $this->cable), ['cantidad' => '50', 'costo_unitario' => '20', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
    }

    private function contratista(string $codigo, string $nombre): Proveedor
    {
        $p = (new Proveedor)->forceFill(['codigo' => $codigo, 'clase' => Proveedor::CONTRATISTA, 'token_envio' => (string) Str::uuid(), 'razon_social' => $nombre,
            'razon_clave' => Str::lower($nombre), 'contacto_comercial' => 'Contacto', 'correo' => Str::lower($codigo).'@example.test', 'telefono' => '555',
            'activo' => true, 'creado_por_id' => $this->admin->id]);
        $p->save();

        return $p;
    }

    private function como(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function crear(User $actor, array $datos): ProyectoInfraestructura
    {
        $this->como($actor)->post(route('proyectos-infraestructura.store'), $datos)->assertSessionHasNoErrors();

        return ProyectoInfraestructura::query()->latest('id')->firstOrFail();
    }

    private function estado(User $actor, ProyectoInfraestructura $p, string $accion, array $extra = [])
    {
        return $this->como($actor)->patch(route('proyectos-infraestructura.estado', $p), ['accion' => $accion] + $extra);
    }

    private function tarea(User $sup, ProyectoInfraestructura $p, array $datos): TareaTrabajo
    {
        $this->como($sup)->post(route('proyectos-infraestructura.tareas.store', $p), $datos + ['fecha_prevista' => '2026-03-10'])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function horas(User $operador, TareaTrabajo $t, string $horas, string $estado = 'completada'): void
    {
        $this->como($operador)->patch(route('tareas-trabajo.avance', $t), ['estado' => $estado, 'comentario' => 'Avance', 'horas' => $horas])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> totales del reporte por etiqueta */
    private function totales(string $reporte, array $q = [], ?User $u = null): array
    {
        $r = $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk();

        return collect($r->viewData('totales'))->mapWithKeys(fn ($t) => [$t['etiqueta'] => $t['valor']])->all();
    }

    /** @return list<array<string, mixed>> */
    private function filas(string $reporte, array $q = [], ?User $u = null): array
    {
        return $this->como($u ?? $this->admin)->get(route('reportes.index', $q + ['reporte' => $reporte, 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))
            ->assertOk()->viewData('paginas')->items();
    }

    public function test_recorrido_de_tres_proyectos_con_gastos_saldos_y_reportes(): void
    {
        $cuentas = app(EstadoCuentaInfraestructura::class);

        // ---- P1: existente, híbrido, presupuesto Q 80,000 de la infraestructura.
        $p1 = $this->crear($this->sara, ['alcance' => 'existente', 'modalidad' => 'hibrida', 'nombre' => 'Ampliación del cuarto de UPS', 'infraestructura_id' => $this->dc->id]);
        $this->como($this->sara)->post(route('proyectos-infraestructura.presupuesto', $p1), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '80000'])->assertSessionHasNoErrors();
        $this->assertSame(12000000, $cuentas->calcular($this->presupuesto, $this->dc->id)['disponible'], 'El presupuesto del proyecto queda comprometido.');
        $this->estado($this->sara, $p1, 'planificar')->assertSessionHasNoErrors();
        foreach ([[$this->norte, 'CT-2026-001'], [$this->sur, 'CT-2026-002']] as [$empresa, $contrato]) {
            $this->como($this->sara)->post(route('proyectos-infraestructura.contratistas.store', $p1), ['contratista_id' => $empresa->id, 'contrato' => $contrato])->assertSessionHasNoErrors();
        }
        $cableado = $this->tarea($this->sara, $p1, ['descripcion' => 'Tendido de cableado', 'ejecutor' => 'propio', 'responsable_id' => $this->beto->id]);
        $pruebas = $this->tarea($this->sara, $p1, ['descripcion' => 'Pruebas de carga', 'ejecutor' => 'propio', 'responsable_id' => $this->beto->id]);
        $obra = $this->tarea($this->sara, $p1, ['descripcion' => 'Obra civil', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '30000']);
        $ups = $this->tarea($this->sara, $p1, ['descripcion' => 'Instalación de UPS', 'ejecutor' => 'contratista', 'contratista_id' => $this->sur->id]);
        // Una empresa que no está en el proyecto no se acepta; en proyectos «Reasignar» solo cambia el operador.
        $otra = $this->contratista('CTR-3', 'Empresa fuera del proyecto');
        $this->como($this->sara)->post(route('proyectos-infraestructura.tareas.store', $p1), ['descripcion' => 'X', 'ejecutor' => 'contratista',
            'contratista_id' => $otra->id, 'fecha_prevista' => '2026-03-10'])->assertSessionHasErrors('contratista_id');
        $this->como($this->sara)->patch(route('tareas-trabajo.responsable', $cableado), ['responsable_id' => $this->ana->id])->assertSessionHasNoErrors();
        $this->assertSame($this->ana->id, (int) $cableado->fresh()->responsable_id);
        $this->como($this->sara)->patch(route('tareas-trabajo.responsable', $cableado), ['ejecutor' => 'contratista', 'contratista_id' => $this->norte->id])
            ->assertSessionHasErrorsIn('reasignar'.$cableado->id, 'ejecutor');
        $this->como($this->sara)->get(route('proyectos-infraestructura.show', $p1))->assertOk()->assertDontSee('reasignar-contratista-', false);
        // El monto de la obra se corrige desde «Editar» (en proyectos solo se corrige el monto): Q 30,000 -> Q 32,000.
        $this->como($this->sara)->put(route('tareas-trabajo.update', $obra), ['descripcion' => 'Obra civil', 'fecha_prevista' => '2026-03-10',
            'ejecutor' => 'contratista', 'costo_contratacion' => '32000'])->assertSessionHasNoErrors();
        $this->assertSame('32000.00', $obra->fresh()->costo_contratacion);

        // Ejecución (martes 3/03): Ana pide 10 m de cable, Sara autoriza y entrega, Ana usa 7 m (Q 140) y registra 3 h.
        $this->estado($this->sara, $p1, 'iniciar')->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->como($this->ana)->post(route('solicitudes-material.store', $cableado), ['lineas' => [['material_id' => $this->cable->id, 'cantidad' => '10']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $solicitud = SolicitudMaterial::query()->sole();
        $linea = $solicitud->lineas()->sole();
        $this->como($this->sara)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$linea->id => '10']])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        $this->como($this->ana)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$linea->id => '7']])->assertSessionHasNoErrors();
        $this->horas($this->ana, $cableado, '3');
        $this->horas($this->beto, $pruebas, '1.5', 'en_progreso');
        $this->travelTo(CarbonImmutable::create(2026, 3, 4, 9, 0, 0, Zona::ZONA));
        $this->horas($this->beto, $pruebas, '1');
        // Las empresas: la obra con su monto ya fijado; la UPS con el monto de la factura (Q 12,500.50).
        $this->como($this->sara)->patch(route('tareas-trabajo.avance', $obra), ['estado' => 'completada', 'comentario' => 'Recibida'])->assertSessionHasNoErrors();
        $this->como($this->sara)->patch(route('tareas-trabajo.avance', $ups), ['estado' => 'completada', 'comentario' => 'Factura 778', 'costo_contratacion' => '12,500.50'])
            ->assertSessionHasNoErrors();

        $p1Costos = ['mano_obra' => 3 * 5000 + 2.5 * 8000, 'contratacion' => 3200000 + 1250050, 'materiales' => 7 * 2000];
        $p1Total = (int) array_sum($p1Costos);
        $this->assertSame(4499050, $p1Total);
        $lineas = app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(proyectoId: $p1->id));
        foreach ($p1Costos as $concepto => $centavos) {
            $this->assertSame((int) $centavos, (int) $lineas->where('concepto', $concepto)->sum('centavos'), "P1 · {$concepto}");
        }

        // Recepción: la recibe su Supervisora. Los 7 materiales del inventario (Q 140) ya se descontaron al comprarlos: el
        // proyecto consume 44,990.50 - 140 = 44,850.50 y vuelven 80,000 - 44,850.50 = 35,149.50.
        $p1Consumo = $p1Total - (int) $p1Costos['materiales'];
        $this->estado($this->sara, $p1, 'recepcion')->assertSessionHasNoErrors();
        $this->estado($this->admin, $p1, 'recibir')->assertSessionHasErrors('estado');
        $this->estado($this->sara, $p1, 'recibir')->assertSessionHasNoErrors();
        $this->assertSame(['cerrado', '35149.50'], [$p1->fresh()->estado->value, (string) $p1->fresh()->saldo_devuelto]);
        $this->assertSame(20000000 - $p1Consumo, $cuentas->calcular($this->presupuesto, $this->dc->id)['disponible']);

        // ---- P2: infraestructura nueva, externo, Q 50,000 institucionales; dos contratos que suman Q 55,000.
        $p2 = $this->crear($this->admin, ['alcance' => 'nueva', 'modalidad' => 'externa', 'nombre' => 'Subestación de respaldo', 'supervisor_id' => $this->diego->id,
            'nueva_codigo' => 'SUB-R', 'nueva_nombre' => 'Subestación de respaldo', 'nueva_criticidad' => 'alta', 'contratista_id' => $this->norte->id, 'contrato' => 'CT-2026-010']);
        $this->como($this->admin)->post(route('proyectos-infraestructura.presupuesto', $p2), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '50000'])->assertSessionHasNoErrors();
        $this->assertSame(100000000 - 20000000 - 5000000, $cuentas->sinDistribuir($this->presupuesto->fresh()));
        $this->estado($this->diego, $p2, 'planificar')->assertSessionHasNoErrors();
        $this->como($this->diego)->post(route('proyectos-infraestructura.tareas.store', $p2), ['descripcion' => 'X', 'ejecutor' => 'propio', 'responsable_id' => $this->ana->id,
            'fecha_prevista' => '2026-03-10'])->assertSessionHasErrors('ejecutor');
        $base = $this->tarea($this->diego, $p2, ['descripcion' => 'Base de concreto', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '20000']);
        $trafo = $this->tarea($this->diego, $p2, ['descripcion' => 'Transformador', 'ejecutor' => 'contratista', 'contratista_id' => $this->norte->id, 'costo_contratacion' => '35000']);
        $this->estado($this->diego, $p2, 'iniciar')->assertSessionHasNoErrors();
        foreach ([$base, $trafo] as $t) {
            $this->como($this->diego)->patch(route('tareas-trabajo.avance', $t), ['estado' => 'completada', 'comentario' => 'Listo'])->assertSessionHasNoErrors();
        }
        $this->estado($this->diego, $p2, 'recepcion')->assertSessionHasNoErrors();
        $this->estado($this->diego, $p2, 'recibir')->assertSessionHasErrors('estado');
        $this->estado($this->admin, $p2, 'recibir')->assertSessionHasNoErrors();
        $nueva = InfraestructuraCritica::query()->where('codigo', 'SUB-R')->sole();
        $this->assertSame(['cerrado', '0.00', $nueva->id], [$p2->fresh()->estado->value, (string) $p2->fresh()->saldo_devuelto, (int) $p2->fresh()->infraestructura_id]);
        $this->assertSame([$this->diego->id], $nueva->supervisores()->pluck('users.id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(100000000 - 20000000 - 5000000, $cuentas->sinDistribuir($this->presupuesto->fresh()), 'Se consumió todo su presupuesto.');

        // ---- P3: existente, interno, Q 10,000; Beto trabaja 1 h y se cancela.
        $p3 = $this->crear($this->sara, ['alcance' => 'existente', 'modalidad' => 'interna', 'nombre' => 'Rack adicional', 'infraestructura_id' => $this->dc->id]);
        $this->como($this->sara)->post(route('proyectos-infraestructura.presupuesto', $p3), ['presupuesto_anual_id' => $this->presupuesto->id, 'monto' => '10000'])->assertSessionHasNoErrors();
        $this->estado($this->sara, $p3, 'planificar')->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('proyectos-infraestructura.tareas.store', $p3), ['descripcion' => 'X', 'ejecutor' => 'contratista',
            'contratista_id' => $this->norte->id, 'fecha_prevista' => '2026-03-10'])->assertSessionHasErrors('ejecutor');
        $rack = $this->tarea($this->sara, $p3, ['descripcion' => 'Montaje de rack', 'ejecutor' => 'propio', 'responsable_id' => $this->beto->id]);
        $this->estado($this->sara, $p3, 'iniciar')->assertSessionHasNoErrors();
        $this->horas($this->beto, $rack, '1', 'en_progreso');
        $this->estado($this->sara, $p3, 'cancelar', ['motivo' => 'Se pospone por falta de espacio.'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelado', '9920.00'], [$p3->fresh()->estado->value, (string) $p3->fresh()->saldo_devuelto]);
        $this->assertSame(20000000 - $p1Consumo - 8000, $cuentas->calcular($this->presupuesto->fresh(), $this->dc->id)['disponible']);

        // ---- Reporte «Proyectos»: presupuesto, costo, saldo, % y avance de cada uno; totales; XLSX y PDF iguales.
        $filas = collect($this->filas('proyectos'))->keyBy('codigo');
        $this->assertSame(['50000.00', '55000.00', '-5000.00', '110.00', '2 de 2', 'Cerrado'],
            [$filas[$p2->codigo]['presupuesto'], $filas[$p2->codigo]['costo'], $filas[$p2->codigo]['saldo'], $filas[$p2->codigo]['ejecutado'], $filas[$p2->codigo]['tareas'], $filas[$p2->codigo]['estado']]);
        $this->assertSame(['80000.00', '44990.50', '35009.50', '56.24', '4 de 4'],
            [$filas[$p1->codigo]['presupuesto'], $filas[$p1->codigo]['costo'], $filas[$p1->codigo]['saldo'], $filas[$p1->codigo]['ejecutado'], $filas[$p1->codigo]['tareas']]);
        $this->assertSame(['10000.00', '80.00', '9920.00', '0 de 1', 'Cancelado'],
            [$filas[$p3->codigo]['presupuesto'], $filas[$p3->codigo]['costo'], $filas[$p3->codigo]['saldo'], $filas[$p3->codigo]['tareas'], $filas[$p3->codigo]['estado']]);
        $t = $this->totales('proyectos');
        $this->assertSame([3, '140000.00', '100070.50', '39929.50'], [$t['Proyectos'], $t['Presupuesto asignado'], $t['Costo real'], $t['Saldo (proyectos con presupuesto)']]);
        $this->assertSame([$p1->codigo, $p3->codigo], array_column($this->filas('proyectos', [], $this->sara), 'codigo'), 'Sara ve solo los suyos.');
        $this->assertSame([$p2->codigo], array_column($this->filas('proyectos', ['infraestructura' => $nueva->id]), 'codigo'));
        $this->assertSame([$p3->codigo], array_column($this->filas('proyectos', ['estado' => 'cancelado']), 'codigo'));
        $consulta = ['reporte' => 'proyectos', 'desde' => '2026-03-01', 'hasta' => '2026-03-31'];
        $xlsx = $this->datosXlsx($this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consulta))->assertOk()->getContent()));
        $this->assertCount(3, $xlsx);
        $pdf = $this->textoPdf($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $consulta))->assertOk()->getContent());
        $this->assertStringContainsString($p2->codigo, $pdf);
        $this->como($this->ana)->get(route('reportes.index', $consulta))->assertForbidden();

        // ---- Gastos, sueldos y tiempo con el filtro de proyecto.
        $g1 = $this->totales('gastos', ['proyecto' => $p1->id]);
        $this->assertSame(['350.00', '44500.50', '140.00', '44990.50'], [$g1['Mano de obra interna'], $g1['Contratación externa'], $g1['Materiales'], $g1['Costo de operación']]);
        $this->assertSame('490.00', $this->totales('gastos', ['proyecto' => $p1->id, 'ejecucion' => 'interna'])['Costo de operación'], 'Interno = mano de obra + materiales.');
        $this->assertSame('44500.50', $this->totales('gastos', ['proyecto' => $p1->id, 'ejecucion' => 'externa'])['Costo de operación']);
        $this->assertSame('87000.00', $this->totales('gastos', ['empresa' => $this->norte->id])['Costo de operación'], 'Norte: 32,000 en P1 + 55,000 en P2.');
        $this->assertSame('12500.50', $this->totales('gastos', ['empresa' => $this->sur->id])['Costo de operación']);
        $this->assertSame('55000.00', $this->totales('gastos', ['proyecto' => $p2->id])['Costo de operación']);
        $this->assertSame('100070.50', $this->totales('gastos')['Costo de operación'], 'Todo marzo: P1 + P2 + P3.');
        $this->assertSame('0.00', $this->totales('gastos', ['desde' => '2026-03-03', 'hasta' => '2026-03-03', 'proyecto' => $p2->id])['Costo de operación']);
        $dia3 = $this->totales('gastos', ['desde' => '2026-03-03', 'hasta' => '2026-03-03', 'proyecto' => $p1->id]);
        $this->assertSame(['270.00', '140.00'], [$dia3['Mano de obra interna'], $dia3['Materiales']], 'El 3/03: 3 h de Ana + 1.5 h de Beto y el cable.');
        $s = $this->totales('sueldos', ['proyecto' => $p1->id]);
        $this->assertSame(['5.500', '350.00', 2], [$s['Horas'], $s['Gasto en sueldos'], $s['Personas']]);
        $this->assertSame(['1.000', '80.00'], [$this->totales('sueldos', ['proyecto' => $p3->id])['Horas'], $this->totales('sueldos', ['proyecto' => $p3->id])['Gasto en sueldos']]);
        $this->assertSame('6.500', $this->totales('tiempo')['Horas-persona']);
        $this->assertSame('5.500', $this->totales('tiempo', ['proyecto' => $p1->id])['Horas-persona']);
        $gConsulta = ['reporte' => 'gastos', 'desde' => '2026-03-01', 'hasta' => '2026-03-31', 'proyecto' => $p1->id];
        $pantalla = $this->como($this->admin)->get(route('reportes.index', $gConsulta))->viewData('paginas');
        $hojas = $this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $gConsulta))->assertOk()->getContent());
        $datos = $this->datosXlsx($hojas);
        $this->assertCount($pantalla->total(), $datos);
        $columna = array_search('Total', $this->encabezadosXlsx($hojas), true);
        $this->assertSame(4499050, (int) round(array_sum(array_map(fn ($f) => (float) $f[$columna], $datos)) * 100));
        $this->assertStringContainsString('Proyecto: '.$p1->codigo, $this->textoPdf($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $gConsulta))->getContent()));

        // ---- Ficha del proyecto, su Excel de Contabilidad y la página del presupuesto.
        $ficha = $this->como($this->sara)->get(route('proyectos-infraestructura.show', $p1))->assertOk()->assertSee('44,990.50')->assertSee('35,149.50')->assertSee('CAB-01');
        preg_match('/href="([^"]+)" data-descargar-costos/', $ficha->getContent(), $enlace);
        $hojasExcel = $this->leerXlsx($this->como($this->sara)->get(html_entity_decode($enlace[1]))->assertOk()->getContent());
        $excel = reset($hojasExcel)['filas'];
        $totalExcel = collect($excel)->first(fn ($f) => $f[0] === 'Total');
        $this->assertEquals([350, 44500.5, 140, 44990.5], [$totalExcel[1], $totalExcel[2], $totalExcel[3], $totalExcel[5]]);
        $this->assertNotContains('Costos de estructura (indirectos)', array_map(fn ($f) => (string) $f[0], $excel));
        $this->como($this->admin)->get(route('presupuestos-anuales.show', $this->presupuesto))->assertOk()
            ->assertSee($p1->codigo)->assertSee('35,149.50')->assertSee($p3->codigo)->assertSee('9,920.00');
        // El Operador ve el proyecto en el que trabajó, sin importes; otro Supervisor no lo ve.
        $this->como($this->ana)->get(route('proyectos-infraestructura.show', $p1))->assertOk()->assertDontSee('44,990.50')->assertDontSee('35,149.50');
        $this->como($this->diego)->get(route('proyectos-infraestructura.show', $p1))->assertForbidden();
    }
}
