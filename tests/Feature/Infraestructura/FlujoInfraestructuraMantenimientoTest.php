<?php

namespace Tests\Feature\Infraestructura;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoTareaTrabajo;
use App\Models\Activo;
use App\Models\Area;
use App\Models\EventoMantenimiento;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\Proceso;
use App\Models\Proyecto;
use App\Models\ReportePublico;
use App\Models\TareaTrabajo;
use App\Models\TipoActivo;
use App\Models\User;
use App\Support\Mantenimientos\AvisosTareas;
use App\Support\Mantenimientos\MatrizMantenimiento;
use App\Support\Mantenimientos\PrediccionFallas;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Flujo principal de la demostración: infraestructura → activo → mantenimiento preventivo con tareas → costo en el
 * presupuesto anual del área; más QR público, proyecto de construcción, matriz Excel, avisos y predictivo.
 */
class FlujoInfraestructuraMantenimientoTest extends TestCase
{
    use ContextoActivos, ContextoEjecucionProyecto, RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $operador;

    private User $auditor;

    private User $ajeno;

    private Area $areaA;

    private Area $areaB;

    private Area $areaC;

    private Proceso $elec;

    private TipoActivo $tipo;

    private Moneda $hnl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA)); // lunes, semana ISO 10

        $this->admin = User::factory()->administrador()->create(['name' => 'Admin Demo']);
        [$this->areaA, $this->areaB, $this->areaC] = [Area::factory()->create(['nombre' => 'Área A']), Area::factory()->create(['nombre' => 'Área B']), Area::factory()->create(['nombre' => 'Área C'])];
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->areaA->id]);
        $otro = $this->proceso(['codigo' => 'HIDRO', 'nombre' => 'Hidráulica', 'area_id' => $this->areaB->id]);
        $this->tipo = $this->tipo([$this->elec, $otro], ['nombre' => 'Planta eléctrica']);
        $this->supervisor = User::factory()->rol('supervisor')->create(['name' => 'Laura Supervisora', 'area_id' => $this->areaA->id]);
        $this->areaA->supervisores()->attach($this->supervisor->id);
        $this->operador = User::factory()->rol('operador')->create(['name' => 'Pedro Operador', 'area_id' => $this->areaA->id]);
        $this->auditor = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        foreach ([$this->supervisor, $this->operador, $this->auditor] as $u) {
            $this->elec->usuarios()->attach($u, ['activo' => true]);
        }
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno', 'area_id' => $this->areaB->id]);
        $this->areaB->supervisores()->attach($this->ajeno->id);
        $otro->usuarios()->attach($this->ajeno, ['activo' => true]);
        $this->hnl = new Moneda;
        $this->hnl->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $this->admin->id])->save();
    }

    public function test_formulario_y_registro_de_infraestructura_sin_error(): void
    {
        $this->actingAs($this->admin)->get(route('infraestructuras.create'))
            ->assertOk()->assertSee('Registrar infraestructura');

        $this->actingAs($this->admin)->post(route('infraestructuras.store'), [
            'codigo' => 'INF-PRUEBA', 'nombre' => 'Infraestructura de prueba',
            'area_id' => $this->areaA->id, 'criticidad' => 'alta', 'estado' => 'operativa',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $infraestructura = InfraestructuraCritica::query()->where('codigo', 'INF-PRUEBA')->firstOrFail();
        $this->actingAs($this->admin)->get(route('infraestructuras.show', $infraestructura))
            ->assertOk()->assertSee('Infraestructura de prueba');
        $this->actingAs($this->admin)->get(route('areas.show', $this->areaA))
            ->assertOk()->assertSee('Infraestructura de prueba')->assertDontSee('Historial de auditoría');
    }

    public function test_activo_con_responsable_externo_y_tipo_habilitado(): void
    {
        $infraestructura = $this->infraestructura();
        $this->actingAs($this->admin)->get(route('activos.create', ['infraestructura' => $infraestructura->id]))
            ->assertOk()->assertSee('Nombre del responsable externo')->assertSee('Planta eléctrica');

        $datos = $this->datosActivo($this->elec, $this->tipo, [
            'codigo' => 'EXT-01', 'infraestructura_id' => $infraestructura->id,
            'responsable_nombre' => 'Técnica contratista de demostración',
        ]);
        $this->actingAs($this->admin)->post(route('activos.store'), $datos)->assertRedirect()->assertSessionHasNoErrors();
        $activo = Activo::query()->where('codigo', 'EXT-01')->firstOrFail();
        $this->assertNull($activo->responsable_id);
        $this->assertSame('Técnica contratista de demostración', $activo->responsable_nombre);
        $this->actingAs($this->admin)->get(route('activos.show', $activo))
            ->assertOk()->assertSee('Técnica contratista de demostración')->assertSee($this->areaA->nombre);

        $this->actingAs($this->admin)->post(route('activos.store'), ['codigo' => 'EXT-02',
            'responsable_id' => $this->supervisor->id] + $datos)->assertSessionHasErrors('responsable_nombre');
    }

    private function infraestructura(array $datos = []): InfraestructuraCritica
    {
        $this->actingAs($this->admin)->post(route('infraestructuras.store'), $datos + [
            'codigo' => 'inf-elec-01', 'nombre' => 'Infraestructura eléctrica', 'area_id' => $this->areaA->id, 'ubicacion' => 'Edificio central',
            'criticidad' => 'alta', 'estado' => 'operativa', 'descripcion' => 'Respaldo eléctrico del campus',
        ])->assertSessionHasNoErrors();

        return InfraestructuraCritica::query()->latest('id')->firstOrFail();
    }

    private function activoEn(InfraestructuraCritica $infra, string $codigo = 'PLT-01'): Activo
    {
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, [
            'codigo' => $codigo, 'nombre' => 'Planta eléctrica de emergencia', 'infraestructura_id' => $infra->id,
        ]))->assertSessionHasNoErrors();

        return Activo::query()->where('codigo', $codigo)->firstOrFail();
    }

    private function preventivo(Activo $activo, array $cambios = []): Mantenimiento
    {
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), $cambios + [
            'activo_id' => $activo->id, 'tipo' => 'preventivo', 'nombre' => 'Preventivo mensual de planta', 'periodicidad' => 'mensual',
            'fecha_programada' => '2026-03-02', 'responsable_id' => $this->operador->id,
        ])->assertSessionHasNoErrors();

        return Mantenimiento::query()->latest('id')->firstOrFail();
    }

    private function presupuesto(): PresupuestoAnual
    {
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $this->hnl->id, 'monto_total' => '1000000'])
            ->assertSessionHasNoErrors();
        $p = PresupuestoAnual::query()->firstOrFail();
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [
            $this->areaA->id => 40, $this->areaB->id => 35, $this->areaC->id => 25]])->assertSessionHasNoErrors();

        return $p->fresh();
    }

    public function test_menu_lateral_tiene_exactamente_las_opciones_definidas(): void
    {
        $html = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->getContent();
        preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
        // Fase 2: cada opción lleva un icono decorativo; se compara solo su texto.
        preg_match_all('/<a [^>]*>(.*?)<\/a>/s', $nav[0], $textos);
        $textos[1] = array_map(fn (string $t) => trim(strip_tags($t)), $textos[1]);
        // Orden pedido por el asesor: Inicio, Órdenes de trabajo, Mantenimiento preventivo, Gestión de activos, Gestión de
        // inventario, Checklists e inspecciones, Gestión de proveedores, Gestión de equipos de campo, Adquisiciones,
        // Análisis e informes y Configuración.
        $this->assertSame(['Panel de control', 'Notificaciones', 'Órdenes de trabajo', 'Tickets y correctivos', 'Proyectos', 'Proyectos de infraestructura', 'Mantenimientos', 'Riesgo predictivo',
            'Planes preventivos', 'Catálogo de actividades', 'Activos', 'Infraestructuras críticas', 'Recursos y reservas', 'Materiales', 'Solicitudes de materiales', 'Reclamos a proveedores',
            'Proveedores', 'Tareas por ejecutar', 'Tareas', 'Calendario', 'Compras', 'Contratos', 'Presupuestos', 'Reportes',
            'Organización', 'Préstamos de operadores', 'Áreas', 'Subáreas', 'Usuarios', 'Monedas'], array_map('html_entity_decode', $textos[1]));
        preg_match_all('/<p class="menu-grupo">(.*?)<\/p>/', $nav[0], $grupos);
        $this->assertSame(['Inicio', 'Órdenes de trabajo', 'Mantenimiento preventivo', 'Gestión de activos', 'Gestión de inventario',
            'Gestión de proveedores', 'Gestión de equipos de campo', 'Adquisiciones', 'Análisis e informes', 'Configuración'],
            array_map('html_entity_decode', $grupos[1]));
        // «Mi perfil» y «Cerrar sesión» solo están en el menú del usuario del encabezado.
        $this->assertStringNotContainsString('Cerrar sesión', $nav[0]);
        $this->assertStringContainsString('Mi perfil', $html);
        $this->assertStringContainsString('Cerrar sesión', $html);

        // Los cuatro roles cargan todas las opciones visibles de su menú sin 403/404.
        foreach ([$this->admin, $this->supervisor, $this->operador, $this->auditor] as $u) {
            $html = $this->actingAs($u)->get(route('dashboard'))->assertOk()->getContent();
            preg_match('/<nav aria-label="Navegación principal".*?<\/nav>/s', $html, $nav);
            preg_match_all('/href="([^"]+)"/', $nav[0], $urls);
            foreach ($urls[1] as $url) {
                $this->actingAs($u)->get($url)->assertOk();
            }
        }
    }

    public function test_flujo_activo_mantenimiento_y_costo_en_presupuesto_del_area(): void
    {
        $infra = $this->infraestructura();
        $this->assertSame('INF-ELEC-01', $infra->codigo);
        $activo = $this->activoEn($infra);
        $this->assertSame($infra->id, $activo->infraestructura_id);
        $this->actingAs($this->admin)->get(route('infraestructuras.show', $infra))->assertOk()->assertSee('PLT-01');
        $this->actingAs($this->admin)->get(route('activos.show', $activo))->assertOk()->assertSee('INF-ELEC-01')->assertSee('Historial de mantenimiento');

        // B-30: el Administrador no programa mantenimientos.
        $this->actingAs($this->admin)->get(route('mantenimientos.create'))->assertForbidden();
        $m = $this->preventivo($activo);
        $this->assertSame('MNT-'.str_pad((string) $m->id, 6, '0', STR_PAD_LEFT), $m->codigo);
        $this->assertSame($this->operador->id, $m->responsable_id);

        $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Control y supervisión durante los trabajos',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-02'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Verificación de reportes',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-03'])->assertSessionHasNoErrors();
        [$t1, $t2] = $m->tareas()->orderBy('id')->get()->all();

        // El Operador no lo inicia sin aprobación del Supervisor; aprobado, lo inicia y avanza su tarea con evidencia.
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasErrors('estado');
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasErrors('estado');
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $t1), ['estado' => 'completada', 'comentario' => 'Trabajo supervisado',
            'evidencia' => UploadedFile::fake()->image('foto.jpg')])->assertSessionHasNoErrors();
        $this->assertSame(EstadoTareaTrabajo::Completada, $t1->fresh()->estado);
        $this->assertNotNull($t1->fresh()->evidencia_ruta);
        Storage::disk('privado')->assertExists($t1->fresh()->evidencia_ruta);

        // Eliminación lógica: la completada no se elimina; la pendiente sí, con motivo, usuario y fecha; se restaura.
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $t1), ['motivo' => 'Prueba de borrado', 'confirmacion' => '1'])->assertForbidden();
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $t2), ['motivo' => 'Duplicada'])->assertSessionHasErrorsIn('eliminar'.$t2->id, 'confirmacion');
        $this->actingAs($this->supervisor)->delete(route('tareas-trabajo.destroy', $t2), ['motivo' => 'Duplicada con otra tarea', 'confirmacion' => '1'])->assertSessionHasNoErrors();
        $borrada = TareaTrabajo::withTrashed()->find($t2->id);
        $this->assertTrue($borrada->trashed());
        $this->assertSame($this->supervisor->id, $borrada->eliminado_por_id);
        $this->assertSame('Duplicada con otra tarea', $borrada->motivo_eliminacion);
        $this->actingAs($this->operador)->patch(route('tareas-trabajo.restore', $t2))->assertForbidden();
        $this->actingAs($this->supervisor)->patch(route('tareas-trabajo.restore', $t2))->assertSessionHasNoErrors();
        $this->assertFalse($t2->fresh()->trashed());

        // No se envía a revisión con tareas pendientes ni se cierra sin revisión.
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_revision'])->assertSessionHasErrors('estado');
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'finalizado', 'comentario' => 'Listo'])->assertSessionHasErrors('estado');

        // Presupuesto: L 1,000,000 (A 40 %, B 35 %, C 25 %); compromiso y gasto que lo liquida no se cuentan dos veces.
        $p = $this->presupuesto();
        $this->assertSame(40000000, $p->balanceArea($this->areaA->id)['disponible']);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.movimientos.store', $m), ['tipo' => 'compromiso', 'descripcion' => 'Orden de compra de filtros',
            'fecha' => '2026-03-02', 'monto' => '12500'])->assertSessionHasNoErrors();
        $compromiso = MovimientoPresupuesto::query()->where('tipo', 'compromiso')->firstOrFail();
        $this->actingAs($this->supervisor)->post(route('mantenimientos.movimientos.store', $m), ['tipo' => 'gasto', 'descripcion' => 'Factura de filtros',
            'fecha' => '2026-03-05', 'monto' => '12500', 'compromiso_origen_id' => $compromiso->id])->assertSessionHasNoErrors();
        $balance = $p->fresh(['asignaciones', 'movimientos'])->balanceArea($this->areaA->id);
        $this->assertSame(['asignado' => 40000000, 'comprometido' => 0, 'ejecutado' => 1250000, 'ingresos' => 0, 'disponible' => 38750000], $balance);
        $this->assertSame(35000000, $p->fresh(['asignaciones', 'movimientos'])->balanceArea($this->areaB->id)['disponible']);
        // No se gasta más que el disponible del área.
        $this->actingAs($this->supervisor)->post(route('mantenimientos.movimientos.store', $m), ['tipo' => 'gasto', 'descripcion' => 'Excesivo',
            'fecha' => '2026-03-05', 'monto' => '500000'])->assertSessionHasErrors('monto');
        // Un mantenimiento con movimientos no se elimina.
        $this->assertFalse($this->supervisor->can('delete', $m->fresh()));

        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()
            ->assertSee('Orden de compra de filtros')->assertSee($m->codigo)->assertSee('L 387,500.00');
        // Fase 2: «mayores gastos» suma solo gastos reales (12,500), sin la reserva que liquidó (no 25,000).
        $html = $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->getContent();
        preg_match('/data-grafico="gasto-mantenimientos".*?<\/figure>/s', $html, $grafico);
        $this->assertStringContainsString($m->codigo, $grafico[0]);
        $this->assertStringContainsString('L 12,500.00', $grafico[0]);
        $this->assertStringNotContainsString('L 25,000.00', $grafico[0]);
        $this->actingAs($this->supervisor)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertDontSee('Área B');
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('L 387,500.00');
        // El Operador consulta y ejecuta el mantenimiento sin recibir importes: ni el bloque de costos ni los
        // movimientos presupuestarios del historial (su detalle contiene montos).
        $this->actingAs($this->operador)->get(route('mantenimientos.show', $m))->assertOk()->assertSee($m->codigo)
            ->assertDontSee('data-costos-mantenimiento', false)->assertDontSee('Costos y presupuesto del área')
            ->assertDontSee('HNL')->assertDontSee('12,500')->assertDontSee('Orden de compra de filtros');
        $this->actingAs($this->auditor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('data-costos-mantenimiento', false)
            ->assertSee('Orden de compra de filtros');
        $this->actingAs($this->admin)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('data-costos-mantenimiento', false);
        $this->assertGreaterThanOrEqual(6, EventoMantenimiento::query()->where('mantenimiento_id', $m->id)->count());
    }

    public function test_alcance_y_coherencia_de_infraestructura(): void
    {
        $infraB = $this->infraestructura(['codigo' => 'INF-B', 'area_id' => $this->areaB->id]);
        // Un activo del proceso ELEC (área A) no puede quedar en una infraestructura del área B.
        $this->actingAs($this->admin)->post(route('activos.store'), $this->datosActivo($this->elec, $this->tipo, ['codigo' => 'X-1', 'infraestructura_id' => $infraB->id]))
            ->assertSessionHasErrors('infraestructura_id');
        $this->actingAs($this->supervisor)->post(route('infraestructuras.store'), ['codigo' => 'NO', 'nombre' => 'x', 'area_id' => $this->areaA->id, 'criticidad' => 'alta', 'estado' => 'operativa'])
            ->assertForbidden();

        $infra = $this->infraestructura();
        $activo = $this->activoEn($infra);
        $m = $this->preventivo($activo);
        $this->actingAs($this->ajeno)->get(route('mantenimientos.show', $m))->assertForbidden();
        $this->actingAs($this->ajeno)->post(route('mantenimientos.store'), ['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'x', 'fecha_programada' => '2026-03-03'])
            ->assertSessionHasErrors('activo_id');
        $this->actingAs($this->auditor)->get(route('mantenimientos.show', $m))->assertOk();
        $this->actingAs($this->auditor)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_ejecucion'])->assertForbidden();
        $this->actingAs($this->operador)->get(route('mantenimientos.show', $m))->assertOk();

        // Eliminación lógica de un mantenimiento programado sin costos y restauración.
        $this->actingAs($this->supervisor)->delete(route('mantenimientos.destroy', $m), ['motivo' => 'Programado por error', 'confirmacion' => '1'])->assertRedirect(route('mantenimientos.index'));
        $this->assertSoftDeleted('mantenimientos', ['id' => $m->id]);
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('Programado por error');
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.restore', $m))->assertRedirect();
        $this->assertNotSoftDeleted('mantenimientos', ['id' => $m->id]);
    }

    public function test_distribucion_no_supera_el_cien_por_ciento_y_conserva_historial(): void
    {
        $p = $this->presupuesto();
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [$this->areaA->id => 50, $this->areaB->id => 35, $this->areaC->id => 25]])
            ->assertSessionHasErrors('porcentajes');
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [$this->areaC->id => 20], 'motivo' => 'Ajuste'])->assertSessionHasNoErrors();
        $p = $p->fresh(['asignaciones', 'historial']);
        $this->assertSame(95.0, $p->porcentajeAsignado());
        $this->assertSame(4, $p->historial->where('accion', '!=', 'presupuesto.creado')->count());
        $this->actingAs($this->supervisor)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [$this->areaA->id => 10]])->assertForbidden();
        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee('L 50,000.00'); // 5 % no distribuido
    }

    public function test_presupuesto_de_un_anio_pasado_es_historico_y_solo_consulta(): void
    {
        $p = $this->presupuesto();
        $this->travelTo(CarbonImmutable::create(2027, 1, 10, 9, 0, 0, Operacion::ZONA));
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [$this->areaA->id => 10]])->assertForbidden();
        $this->actingAs($this->admin)->post(route('presupuestos-anuales.reasignar', $p), ['desde' => $this->areaA->id, 'hacia' => $this->areaB->id,
            'monto' => '100', 'motivo' => 'Ajuste anual'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()
            ->assertSee('Histórico · solo consulta')->assertDontSee('Distribuir por áreas');
        $this->assertSame(40.0, (float) $p->fresh('asignaciones')->asignaciones->firstWhere('area_id', $this->areaA->id)->porcentaje);
    }

    public function test_reducir_o_retirar_una_asignacion_solo_sobre_su_saldo_disponible(): void
    {
        $p = $this->presupuesto(); // Área A: 40 % de 1,000,000 = 400,000
        $gasto = new MovimientoPresupuesto;
        $gasto->forceFill(['presupuesto_anual_id' => $p->id, 'area_id' => $this->areaA->id, 'origen' => 'institucional', 'tipo' => 'gasto',
            'descripcion' => 'Gasto ejecutado', 'fecha' => '2026-03-02', 'monto' => '300000.00', 'moneda_id' => $p->moneda_id,
            'registrado_por_id' => $this->admin->id, 'referencia' => 'MP-2026-PRUEBA'])->save();

        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee('Disponible para retirar: L 100,000.00');
        // Retirar toda el área tocaría lo gastado: se rechaza e indica el límite.
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [$this->areaA->id => 0]])
            ->assertSessionHasErrors(['porcentajes' => 'Área A: solo se puede retirar su saldo disponible (L 100,000.00). El porcentaje mínimo es 30.00 %; lo comprometido y lo gastado se conservan.']);
        // Retirar exactamente el disponible sí se permite y conserva gasto e historial.
        $this->actingAs($this->admin)->put(route('presupuestos-anuales.distribuir', $p), ['porcentajes' => [$this->areaA->id => 30], 'motivo' => 'Retiro del saldo libre'])
            ->assertSessionHasNoErrors();
        $p = $p->fresh(['asignaciones', 'movimientos', 'historial']);
        $this->assertSame(0, $p->balanceArea($this->areaA->id)['disponible']);
        $this->assertSame(30000000, $p->balanceArea($this->areaA->id)['ejecutado']);
        $this->assertTrue($p->historial->contains(fn ($h) => $h->accion === 'asignacion.modificada' && $h->motivo === 'Retiro del saldo libre'));
        $this->assertDatabaseHas('movimientos_presupuesto', ['id' => $gasto->id, 'monto' => '300000.00']);
    }

    public function test_retiro_de_asignacion_solo_del_saldo_disponible_vuelve_al_saldo_institucional(): void
    {
        $p = $this->presupuesto(); // Área A: 400,000
        $gasto = new MovimientoPresupuesto;
        $gasto->forceFill(['presupuesto_anual_id' => $p->id, 'area_id' => $this->areaA->id, 'origen' => 'institucional', 'tipo' => 'gasto',
            'descripcion' => 'Gasto ejecutado', 'fecha' => '2026-03-02', 'monto' => '250000.00', 'moneda_id' => $p->moneda_id,
            'registrado_por_id' => $this->admin->id, 'referencia' => 'MP-2026-PRUEBA'])->save();
        $ruta = route('presupuestos-anuales.retirar', $p);

        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee('Reducir o retirar');
        $this->actingAs($this->admin)->post($ruta, ['area_id' => $this->areaA->id, 'monto' => '150000.01', 'motivo' => 'Retiro excesivo'])
            ->assertSessionHasErrorsIn('retiro', 'monto');
        $this->actingAs($this->supervisor)->post($ruta, ['area_id' => $this->areaA->id, 'monto' => '10', 'motivo' => 'Sin permiso'])->assertForbidden();
        $this->actingAs($this->admin)->post($ruta, ['area_id' => $this->areaA->id, 'monto' => '150000', 'motivo' => 'Retiro del saldo libre'])
            ->assertSessionHasNoErrors();

        $p = $p->fresh(['asignaciones', 'movimientos', 'historial']);
        $this->assertSame(0, $p->balanceArea($this->areaA->id)['disponible']);
        $this->assertSame(25000000, $p->balanceArea($this->areaA->id)['ejecutado']);
        $this->assertTrue($p->historial->contains(fn ($h) => $h->accion === 'asignacion.retirada' && $h->motivo === 'Retiro del saldo libre'));
        $this->assertDatabaseHas('movimientos_presupuesto', ['id' => $gasto->id, 'monto' => '250000.00']);
        // El retiro vuelve al saldo institucional no distribuido.
        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee('Sin saldo disponible')
            ->assertSeeInOrder(['Saldo institucional no distribuido', 'L 150,000.00']);
    }

    public function test_editar_nombre_de_moneda_conserva_su_codigo(): void
    {
        $this->actingAs($this->admin)->put(route('catalogos-presupuestarios.monedas.update', $this->hnl), ['nombre' => 'Lempira hondureño', 'codigo' => 'XXX'])
            ->assertRedirect(route('catalogos-presupuestarios.index'));
        $this->assertSame(['HNL', 'Lempira hondureño'], [$this->hnl->fresh()->codigo, $this->hnl->fresh()->nombre]);
        $this->actingAs($this->supervisor)->put(route('catalogos-presupuestarios.monedas.update', $this->hnl), ['nombre' => 'Otro'])->assertForbidden();
        $this->actingAs($this->admin)->get(route('catalogos-presupuestarios.index'))->assertOk()->assertSee('Editar HNL');
    }

    public function test_revision_del_asesor_habilita_al_administrador_en_mantenimientos(): void
    {
        $this->actingAs($this->admin)->get(route('mantenimientos.create'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('mantenimientos.index'))->assertOk()->assertDontSee('Nuevo mantenimiento')->assertDontSee('Matriz anual');

        config(['revision.administrador_gestiona_mantenimientos' => true]);
        $this->actingAs($this->admin)->get(route('mantenimientos.index'))->assertOk()->assertSee('Nuevo mantenimiento');
        $this->actingAs($this->admin)->get(route('mantenimientos.create'))->assertOk();
    }

    public function test_simbolo_visible_unico_no_cambia_la_moneda_registrada(): void
    {
        $p = $this->presupuesto();
        config(['moneda.simbolo_visible' => 'Q']);
        $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', $p))->assertOk()->assertSee('Q 400,000.00')->assertDontSee('L 400,000.00');
        $this->assertSame('HNL', $p->fresh('moneda')->moneda->codigo);
    }

    public function test_qr_publico_reporte_y_correctivo(): void
    {
        $activo = $this->activoEn($this->infraestructura());
        $this->actingAs($this->admin)->post(route('activos.qr-publico.generar', $activo))->assertSessionHasNoErrors();
        $token = $activo->fresh()->token_publico;
        $this->assertSame(40, strlen($token));
        auth()->logout();

        $this->get(route('reporte-publico.formulario', Str::random(40)))->assertNotFound();
        $this->get(route('reporte-publico.formulario', $token))->assertOk()->assertSee('PLT-01')->assertDontSee('Servicios eléctricos');
        $this->post(route('reporte-publico.enviar', $token), ['descripcion' => 'corto'])->assertSessionHasErrors('descripcion');
        $this->post(route('reporte-publico.enviar', $token), ['descripcion' => 'La planta no arranca en la prueba semanal', 'foto' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('foto');
        $this->post(route('reporte-publico.enviar', $token), ['descripcion' => 'La planta no arranca en la prueba semanal', 'contacto' => '9999-0000',
            'foto' => UploadedFile::fake()->image('falla.png')])->assertRedirect(route('reporte-publico.enviado', $token));
        $reporte = ReportePublico::query()->firstOrFail();
        $this->assertSame(0, Mantenimiento::query()->count()); // ningún mantenimiento automático

        $this->actingAs($this->operador)->get(route('reportes-qr.show', $reporte))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('reportes-qr.index'))->assertOk()->assertSee($reporte->codigo);
        // Fase 1, Paso 2 (D): la ficha muestra al Supervisor del área las acciones de cada etapa (antes se ocultaban).
        $this->actingAs($this->supervisor)->get(route('reportes-qr.show', $reporte))->assertOk()->assertSee('Registrar decisión')
            ->assertDontSee('la atención corresponde al Supervisor del área');
        $this->actingAs($this->auditor)->get(route('reportes-qr.show', $reporte))->assertOk()->assertDontSee('Registrar decisión');
        $this->actingAs($this->supervisor)->patch(route('reportes-qr.decidir', $reporte), ['decision' => 'aceptado'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->get(route('reportes-qr.show', $reporte))->assertOk()->assertSee('Crear correctivo y asignar');
        $this->actingAs($this->supervisor)->post(route('reportes-qr.correctivo', $reporte), ['responsable_id' => $this->operador->id, 'fecha_programada' => '2026-03-03'])
            ->assertRedirect();
        $correctivo = Mantenimiento::query()->firstOrFail();
        $this->assertSame('correctivo', $correctivo->tipo->value);
        $this->assertSame($this->operador->id, $correctivo->responsable_id);
        $this->assertSame($reporte->id, $correctivo->reporte_publico_id);
        $this->assertSame(0, MovimientoPresupuesto::query()->count()); // sin compromiso automático

        $this->actingAs($this->supervisor)->get(route('reportes-qr.show', $reporte))->assertOk()->assertSee('Verificar reparación');
        $this->actingAs($this->supervisor)->patch(route('reportes-qr.verificar', $reporte), [])->assertSessionHasErrors('comentario');
        $this->actingAs($this->supervisor)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'aprobado'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'en_ejecucion'])->assertSessionHasNoErrors();
        $this->actingAs($this->operador)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('mantenimientos.revision', $correctivo), ['resultado' => 'conforme', 'lista' => ['tareas', 'evidencias', 'materiales', 'equipo'],
            'observaciones' => 'Batería reemplazada'])->assertSessionHasNoErrors();
        $this->assertSame('finalizado', $correctivo->fresh()->estado->value);
        $this->actingAs($this->supervisor)->patch(route('reportes-qr.verificar', $reporte), ['comentario' => 'Arranca correctamente'])->assertSessionHasNoErrors();
        $this->assertSame('verificado', $reporte->fresh()->estado->value);

        $this->actingAs($this->admin)->delete(route('activos.qr-publico.revocar', $activo));
        auth()->logout();
        $this->get(route('reporte-publico.formulario', $token))->assertNotFound();
    }

    public function test_matriz_excel_real_con_semanas_del_anio(): void
    {
        $activo = $this->activoEn($this->infraestructura());
        $m = $this->preventivo($activo);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Registro en sistema de mantenimiento',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-04'])->assertSessionHasNoErrors();

        // Fase 1 (H): el archivo se entrega desde memoria y no deja carpetas en storage/app/private/tmp-matriz.
        $restos = fn () => is_dir(storage_path('app/private/tmp-matriz')) ? count(scandir(storage_path('app/private/tmp-matriz'))) : 0;
        $antes = $restos();
        $respuesta = $this->actingAs($this->auditor)->get(route('matriz-mantenimiento.descargar', ['anio' => 2026]))->assertOk();
        $this->assertStringContainsString('spreadsheetml', $respuesta->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="matriz-mantenimiento-2026.xlsx"', $respuesta->headers->get('Content-Disposition'));
        $this->assertSame($antes, $restos());
        $archivo = tempnam(sys_get_temp_dir(), 'sigo-matriz-prueba-');
        file_put_contents($archivo, $respuesta->getContent());
        $this->assertSame("PK\x03\x04", file_get_contents($archivo, false, null, 0, 4));
        $filas = [];
        $reader = new Reader;
        $reader->open($archivo);
        foreach ($reader->getSheetIterator() as $hoja) {
            $this->assertSame('Ruta de trabajo', $hoja->getName());
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            break;
        }
        $reader->close();
        @unlink($archivo);
        $this->assertSame('INFRAESTRUCTURA CRÍTICA', $filas[2][0]);
        $this->assertSame('ENERO', $filas[2][5]);
        $this->assertSame(53, count(MatrizMantenimiento::semanas(2026))); // 2026 tiene 53 semanas ISO
        $this->assertStringStartsWith('S1', $filas[3][5]);
        $mant = $filas[4];
        $this->assertSame('Infraestructura eléctrica', $mant[0]);
        $this->assertSame('Mensual', $mant[3]);
        // Semana ISO 10 (2–8 mar) es la columna 5 + 9; abril 2 cae en la semana 14 (5 + 13). Diez ocurrencias (mar–dic): la del
        // 2 de enero de 2027 cae en la semana ISO 53 de 2026, pero no es del año calendario elegido y no se marca.
        $this->assertSame('X', $mant[14]);
        $this->assertSame('X', $mant[18]);
        $this->assertSame(10, count(array_filter(array_slice($mant, 5), fn ($v) => $v === 'X')));
        $this->assertStringContainsString('Registro en sistema de mantenimiento', $filas[5][2]);
        $this->assertSame('X', $filas[5][14]);
        // Fuera de alcance: el supervisor ajeno obtiene una matriz sin filas.
        $this->actingAs($this->ajeno)->get(route('matriz-mantenimiento.index', ['anio' => 2026]))->assertOk()->assertSee('Sin mantenimientos preventivos');
    }

    public function test_proyecto_de_construccion_tareas_presupuesto_e_infraestructura_unica(): void
    {
        $this->actingAs($this->supervisor)->post(route('proyectos.store'), [
            'nombre' => 'Construcción de subestación', 'objetivo' => 'Construir una subestación nueva para el edificio B.',
            'alcance' => 'Obra civil, montaje electromecánico y pruebas.', 'modalidad' => 'mixta', 'proceso_id' => $this->elec->id,
            'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->supervisor->id, 'coordinador_id' => '', 'prioridad' => 'alta',
            'fecha_inicio' => '2026-03-10', 'fecha_limite' => '2026-09-30', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $proyecto = Proyecto::query()->firstOrFail();
        $p = $this->presupuesto();

        $this->actingAs($this->supervisor)->get(route('obra-proyecto.show', $proyecto))->assertOk()->assertSee('Construcción de subestación');
        $this->actingAs($this->supervisor)->patch(route('obra-proyecto.ubicacion', $proyecto), ['ubicacion_prevista' => 'Lote norte'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('obra-proyecto.tareas.store', $proyecto), ['descripcion' => 'Replanteo topográfico',
            'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-12'])->assertSessionHasNoErrors();
        $this->actingAs($this->supervisor)->post(route('obra-proyecto.movimientos.store', $proyecto), ['tipo' => 'compromiso', 'descripcion' => 'Contrato de obra civil',
            'fecha' => '2026-03-10', 'monto' => '150000'])->assertSessionHasNoErrors();
        $this->assertSame(25000000, $p->fresh(['asignaciones', 'movimientos'])->balanceArea($this->areaA->id)['disponible']);
        $this->actingAs($this->operador)->post(route('obra-proyecto.tareas.store', $proyecto), ['descripcion' => 'x', 'responsable_id' => $this->operador->id, 'fecha_prevista' => '2026-03-12'])
            ->assertForbidden();

        // Infraestructura solo al finalizar y una sola vez.
        $this->actingAs($this->supervisor)->post(route('obra-proyecto.infraestructura', $proyecto), ['codigo' => 'SUB-B', 'nombre' => 'Subestación B', 'criticidad' => 'alta'])
            ->assertSessionHasErrors('codigo');
        $proyecto->operacion->forceFill(['estado' => EstadoOperacion::Finalizada])->saveQuietly();
        $this->actingAs($this->supervisor)->post(route('obra-proyecto.infraestructura', $proyecto), ['codigo' => 'SUB-B', 'nombre' => 'Subestación B', 'criticidad' => 'alta'])
            ->assertRedirect();
        $infra = InfraestructuraCritica::query()->where('codigo', 'SUB-B')->firstOrFail();
        $this->assertSame('Lote norte', $infra->ubicacion);
        $this->assertSame($this->areaA->id, $infra->area_id);
        $this->actingAs($this->supervisor)->post(route('obra-proyecto.infraestructura', $proyecto), ['codigo' => 'SUB-C', 'nombre' => 'Otra', 'criticidad' => 'alta'])
            ->assertSessionHasErrors('codigo');
        $this->assertSame(1, InfraestructuraCritica::query()->where('codigo', 'like', 'SUB-%')->count());
    }

    public function test_operador_puede_avanzar_su_tarea_de_proyecto_sin_abrir_una_ficha_no_autorizada(): void
    {
        $this->actingAs($this->supervisor)->post(route('proyectos.store'), [
            'nombre' => 'Proyecto con tarea asignada', 'objetivo' => 'Construir una instalación nueva.',
            'alcance' => 'Obra y pruebas.', 'modalidad' => 'interna', 'proceso_id' => $this->elec->id,
            'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->supervisor->id, 'coordinador_id' => '',
            'prioridad' => 'alta', 'fecha_inicio' => '2026-03-02', 'fecha_limite' => '2026-04-30',
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $proyecto = Proyecto::query()->firstOrFail();
        $this->actingAs($this->supervisor)->post(route('obra-proyecto.tareas.store', $proyecto), [
            'descripcion' => 'Tarea del operador', 'responsable_id' => $this->operador->id,
            'fecha_prevista' => '2026-03-03',
        ])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->firstOrFail();
        // Etapa 3: ejecutar exige actividad vinculada en ejecución y autorización vigente de la orden central.
        $tarea->forceFill(['actividad_id' => $this->prepararEjecucion($proyecto, $this->operador)->id])->save();

        $obra = route('obra-proyecto.show', $proyecto);
        $this->actingAs($this->operador)->get($obra)->assertForbidden();
        $agenda = $this->contenidoPrincipal($this->actingAs($this->operador)->get(route('trabajo-hoy'))->assertOk());
        $this->assertStringNotContainsString($obra, $agenda);
        $this->assertStringContainsString('avance='.$tarea->id, $agenda);

        $lista = $this->contenidoPrincipal($this->actingAs($this->operador)->get(route('tareas-trabajo.index', [
            'alcance' => 'mias', 'avance' => $tarea->id,
        ]))->assertOk());
        $this->assertStringNotContainsString($obra, $lista);
        $this->assertStringContainsString('data-abrir-al-cargar', $lista);
        $this->assertStringContainsString('data-abrir-modal="avance-'.$tarea->id.'"', $lista);
        $ajena = $this->contenidoPrincipal($this->actingAs($this->ajeno)->get(route('tareas-trabajo.index', [
            'alcance' => 'todas', 'avance' => $tarea->id,
        ]))->assertOk());
        $this->assertStringNotContainsString('Tarea del operador', $ajena);
        $this->assertStringNotContainsString('data-abrir-al-cargar', $ajena);

        $this->actingAs($this->operador)->patch(route('tareas-trabajo.avance', $tarea), [
            'estado' => EstadoTareaTrabajo::EnProgreso->value, 'comentario' => 'Avance registrado por el responsable.',
        ])->assertRedirect();
        $this->assertSame(EstadoTareaTrabajo::EnProgreso, $tarea->fresh()->estado);
    }

    public function test_trabajo_de_hoy_y_avisos_sin_duplicados(): void
    {
        $m = $this->preventivo($this->activoEn($this->infraestructura()));
        foreach ([['Hoy', '2026-03-02'], ['Atrasada', '2026-02-20'], ['Próxima', '2026-03-05']] as [$d, $f]) {
            $t = new TareaTrabajo;
            $t->forceFill(['mantenimiento_id' => $m->id, 'descripcion' => 'Tarea '.$d, 'responsable_id' => $this->operador->id, 'fecha_prevista' => $f,
                'estado' => 'pendiente', 'creado_por_id' => $this->supervisor->id])->save();
        }
        $this->actingAs($this->operador)->get(route('trabajo-hoy'))->assertOk()->assertSee('Tarea Hoy')->assertSee('Tarea Atrasada')->assertSee('Tarea Próxima');

        $avisos = app(AvisosTareas::class);
        $this->assertSame(2, $avisos->sincronizar($this->operador));
        $avisos->sincronizar($this->operador);
        $this->assertSame(2, $this->operador->notifications()->count());
        $aviso = $this->operador->notifications()->where('type', 'tarea.atrasada')->firstOrFail();
        $this->actingAs($this->operador)->post(route('notificaciones.abrir', $aviso->id))->assertRedirect(route('mantenimientos.show', $m));

        $this->actingAs($this->supervisor)->get(route('dashboard'))->assertOk()->assertSee('data-contador="tareas_atrasadas"', false);
    }

    public function test_prediccion_distingue_estados_y_no_bloquea(): void
    {
        $activo = $this->activoEn($this->infraestructura());
        $correctivo = function (string $fecha) use ($activo): void {
            $m = new Mantenimiento;
            $m->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Falla', 'periodicidad' => 'unica', 'fecha_programada' => $fecha,
                'supervisor_id' => $this->supervisor->id, 'estado' => 'finalizado', 'finalizado_at' => $fecha.' 16:00:00',
                'creado_por_id' => $this->supervisor->id])->save();
        };
        $correctivo('2025-01-10');
        $correctivo('2025-03-11');
        $this->actingAs($this->operador)->get(route('prediccion.activo', $activo))->assertOk()->assertSee('data-prediccion="insuficiente"', false);
        // Intervalos de 60 días, estables: intervalo promedio; próxima = última + 60 días (calculada, no inventada).
        $correctivo('2025-05-10');
        $correctivo('2025-07-09');
        $html = $this->actingAs($this->operador)->get(route('prediccion.activo', $activo))->assertOk()->getContent();
        $this->assertStringContainsString('data-prediccion="suficiente"', $html);
        $this->assertStringContainsString('07/09/2025', $html);
        (new Mantenimiento)->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Pendiente',
            'periodicidad' => 'unica', 'fecha_programada' => '2026-01-01', 'supervisor_id' => $this->supervisor->id,
            'estado' => 'programado', 'creado_por_id' => $this->supervisor->id])->save();
        $this->assertStringContainsString('07/09/2025', $this->actingAs($this->operador)
            ->get(route('prediccion.activo', $activo))->assertOk()->getContent());
        // Intervalos irregulares: modelo no aplicable.
        $correctivo('2025-07-12');
        $correctivo('2025-12-30');
        $this->actingAs($this->operador)->get(route('prediccion.activo', $activo))->assertSee('data-prediccion="no_aplicable"', false);

        config(['prediccion.python' => 'C:\\no\\existe\\python.exe']);
        $this->actingAs($this->operador)->get(route('prediccion.activo', $activo))->assertOk()->assertSee('data-prediccion="servicio_no_disponible"', false);
    }

    public function test_prediccion_agrupa_la_finalizacion_utc_en_su_dia_local(): void
    {
        $activo = $this->activoEn($this->infraestructura());
        foreach (['2025-01-11', '2025-03-12', '2025-05-11', '2025-07-10'] as $fechaUtc) {
            (new Mantenimiento)->forceFill(['activo_id' => $activo->id, 'tipo' => 'correctivo', 'nombre' => 'Falla histórica',
                'periodicidad' => 'unica', 'fecha_programada' => $fechaUtc, 'supervisor_id' => $this->supervisor->id,
                'estado' => 'finalizado', 'finalizado_at' => $fechaUtc.' 01:00:00', 'creado_por_id' => $this->supervisor->id])->save();
        }

        $resultado = app(PrediccionFallas::class)->predecir($activo);
        $this->assertSame('suficiente', $resultado['estado']);
        $this->assertSame(['2025-01-10', '2025-03-11', '2025-05-10', '2025-07-09'], $resultado['historial']);
    }

    /** Fase 1 (G): estado de cuenta con entrada, salida y saldo acumulado coherente con el balance; sin doble descuento. */
    public function test_fase1_estado_de_cuenta_con_saldo_y_lenguaje_claro(): void
    {
        $m = $this->preventivo($this->activoEn($this->infraestructura()));
        $p = $this->presupuesto();
        $registrar = fn (array $datos) => $this->actingAs($this->supervisor)->post(route('mantenimientos.movimientos.store', $m), $datos + ['fecha' => '2026-03-02'])
            ->assertSessionHasNoErrors();
        $registrar(['tipo' => 'compromiso', 'descripcion' => 'Orden de compra de filtros', 'monto' => '12500']);
        $compromiso = MovimientoPresupuesto::query()->where('tipo', 'compromiso')->firstOrFail();
        $registrar(['tipo' => 'gasto', 'descripcion' => 'Factura de filtros', 'monto' => '12500', 'compromiso_origen_id' => $compromiso->id, 'fecha' => '2026-03-05']);
        $registrar(['tipo' => 'gasto', 'descripcion' => 'Repuesto menor', 'monto' => '300', 'fecha' => '2026-03-06']);
        $registrar(['tipo' => 'ingreso', 'descripcion' => 'Venta de chatarra', 'monto' => '200', 'fecha' => '2026-03-07']);
        $this->assertSame(38740000, $p->fresh(['asignaciones', 'movimientos'])->balanceArea($this->areaA->id)['disponible']);

        $html = $this->actingAs($this->admin)->get(route('presupuestos-anuales.show', ['presupuesto' => $p, 'area' => $this->areaA->id]))->assertOk()
            ->assertSee('Reservado (compromiso)')->assertSee('Gastado')->assertSee('Disponible')->assertSee('libera')
            ->assertDontSee('data-sin-conciliar', false)->getContent();
        preg_match_all('/data-saldo>([^<]+)</', $html, $saldos);
        // Asignación 400 000 → reserva 12 500 → el gasto que la paga no descuenta otra vez → −300 → +200.
        $this->assertSame(['L 400,000.00', 'L 387,500.00', 'L 387,500.00', 'L 387,200.00', 'L 387,400.00'], array_map('trim', $saldos[1]));

        // Filtrar por tipo conserva el saldo calculado sobre la secuencia completa.
        $html = $this->get(route('presupuestos-anuales.show', ['presupuesto' => $p, 'area' => $this->areaA->id, 'tipo' => 'ingreso']))->getContent();
        preg_match_all('/data-saldo>([^<]+)</', $html, $saldos);
        $this->assertSame(['L 387,400.00'], array_map('trim', $saldos[1]));
    }
}
