<?php

namespace Tests\Feature\Contabilidad;

use App\Actions\Campo\GestionRegistrosTiempo;
use App\Actions\Mantenimientos\GestionMantenimientos;
use App\Enums\EstadoMantenimiento;
use App\Models\HoraExtra;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\RevisionMantenimiento;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Queries\Contabilidad\CostoEstructura;
use App\Queries\Contabilidad\CostosOperacion;
use App\Support\Contabilidad\Jornada;
use App\Support\Inventario\Cantidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/** Cambios solicitados C-1, C-2, C-7 y C-8 (docs/PLAN_COSTOS_MATRIZ.md). */
class CambiosSolicitadosTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    private Mantenimiento $mant;

    private Material $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
        $this->mant = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('materiales.store'), ['codigo' => 'CAB-9', 'nombre' => 'Cable', 'unidad' => 'metros',
            'infraestructura_id' => $this->infra->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->cable = Material::query()->latest('id')->firstOrFail();
        $this->post(route('materiales.entrada', $this->cable), ['cantidad' => '50', 'costo_unitario' => '20', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
    }

    private function tarea(string $descripcion = 'Limpiar filtros', ?int $responsable = null): TareaTrabajo
    {
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $this->mant->id, 'descripcion' => $descripcion,
            'responsable_id' => $responsable ?? $this->juan->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }

    private function avance(TareaTrabajo $t, array $datos)
    {
        return $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $t), $datos);
    }

    private function entregar(SolicitudMaterial $s, string $cantidad): void
    {
        $linea = $s->lineas()->firstOrFail();
        $this->actingAs($this->supervisor)->patch(route('solicitudes-material.decidir', $s), ['autorizadas' => [$linea->id => $cantidad]])->assertSessionHasNoErrors();
        $this->post(route('solicitudes-material.entregar', $s))->assertSessionHasNoErrors();
    }

    public function test_c1_completada_es_definitiva_y_los_materiales_se_piden_y_registran_en_el_avance(): void
    {
        $t = $this->tarea();
        $this->actingAs($this->juan)->get(route('mantenimientos.show', $this->mant))->assertOk()
            ->assertSee('data-pedir-materiales-avance', false)->assertDontSee('Registrar consumo');
        // Pide 5 m desde el avance.
        $this->avance($t, ['estado' => 'en_progreso', 'materiales' => [['material_id' => $this->cable->id, 'cantidad' => '5']]])->assertSessionHasNoErrors();
        $solicitud = SolicitudMaterial::query()->where('tarea_trabajo_id', $t->id)->sole();
        $this->entregar($solicitud, '5');
        $linea = $solicitud->lineas()->firstOrFail();

        // Al completar es obligatorio registrar lo usado; usa 3 y 2 vuelven al inventario.
        $this->avance($t, ['estado' => 'completada'])->assertSessionHasErrorsIn('avance'.$t->id, 'uso');
        $this->assertSame('en_progreso', $t->fresh()->estado->value);
        $this->avance($t, ['estado' => 'completada', 'uso' => [$linea->id => '3']])->assertSessionHasNoErrors();
        $this->assertSame(['cerrada', '3.000', '2.000'], [$solicitud->fresh()->estado->value, (string) Cantidades::de($linea->fresh()->cantidad_consumida),
            (string) Cantidades::de($linea->fresh()->cantidad_devuelta)]);
        $this->assertSame('47.000', (string) Cantidades::de($this->cable->fresh()->existencia));

        // Completada no vuelve atrás desde el avance (solo comentario o evidencia).
        $this->avance($t, ['estado' => 'en_progreso'])->assertSessionHasErrorsIn('avance'.$t->id, 'estado');
        $this->assertSame('completada', $t->fresh()->estado->value);
        $this->avance($t, ['estado' => 'completada', 'comentario' => 'Listo, quedó funcionando'])->assertSessionHasNoErrors();
        $this->actingAs($this->juan)->get(route('tareas-trabajo.show', $t))->assertOk()->assertSee('data-tarea-completada', false);
        // El costo del mantenimiento detalla el material usado (3 m × Q 20).
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $this->mant))->assertOk()
            ->assertSee('data-detalle-materiales', false)->assertSee('CAB-9 · Cable')->assertSee('Q 60.00')
            ->assertDontSee('Costos y presupuesto de la infraestructura');
    }

    public function test_c2_al_cerrar_el_mantenimiento_vuelve_al_inventario_lo_no_usado(): void
    {
        $t = $this->tarea();
        $this->avance($t, ['estado' => 'en_progreso', 'materiales' => [['material_id' => $this->cable->id, 'cantidad' => '8']]])->assertSessionHasNoErrors();
        $entregada = SolicitudMaterial::query()->where('tarea_trabajo_id', $t->id)->sole();
        $this->entregar($entregada, '8');
        $this->avance($t, ['estado' => 'en_progreso', 'materiales' => [['material_id' => $this->cable->id, 'cantidad' => '2']]])->assertSessionHasNoErrors();
        $pendiente = SolicitudMaterial::query()->where('tarea_trabajo_id', $t->id)->where('estado', 'solicitada')->sole();
        $this->assertSame('42.000', (string) Cantidades::de($this->cable->fresh()->existencia));

        Mantenimiento::query()->whereKey($this->mant->id)->update(['estado' => EstadoMantenimiento::EnRevision->value]);
        app(GestionMantenimientos::class)->revisar($this->supervisor, $this->mant->fresh(), true, array_keys(RevisionMantenimiento::LISTA), null);

        $this->assertSame('50.000', (string) Cantidades::de($this->cable->fresh()->existencia));
        $this->assertSame(['cerrada', 'rechazada'], [$entregada->fresh()->estado->value, $pendiente->fresh()->estado->value]);
        $this->assertSame(0, CostosOperacion::resumen(app(CostosOperacion::class)->deMantenimiento($this->supervisor, $this->mant))['materiales']);
    }

    public function test_c8_horas_extra_cronologicas_con_recargo_y_autorizacion(): void
    {
        $a = $this->tarea('Tarea A');
        $b = $this->tarea('Tarea B');
        $tiempo = app(GestionRegistrosTiempo::class);
        $this->travelTo(now()->setTime(15, 0)); // 09:00–15:00 (6 h)
        $tiempo->registrarHoras($this->juan, $a, '6');
        $this->travelTo(now()->setTime(20, 0)); // 15:00–20:00 (5 h): 2 h extra y 1 h que excede el máximo
        $tiempo->registrarHoras($this->juan, $b, '5');

        $h = HoraExtra::query()->sole();
        $this->assertSame([11.0, 2.0, 1.0, HoraExtra::POR_AUTORIZAR], [(float) $h->horas_trabajadas, (float) $h->horas_extra, (float) $h->horas_excedidas, $h->estado]);
        $costoB = fn () => (int) app(CostosOperacion::class)->deTarea($this->admin, $b)->sum('centavos');
        $this->assertSame(60000, $costoB()); // sin aprobar: 5 h × Q 120

        // Las autoriza el Supervisor de la infraestructura; ni el propio operador ni el Administrador (es de un operador).
        $this->actingAs($this->juan)->get(route('contabilidad.horas-extra'))->assertForbidden();
        $this->actingAs($this->admin)->patch(route('contabilidad.horas-extra.decidir', $h), ['decision' => 'aprobar'])->assertForbidden();
        $this->actingAs($this->supervisorAjeno)->patch(route('contabilidad.horas-extra.decidir', $h), ['decision' => 'aprobar'])->assertForbidden();
        // La bandeja del Supervisor ofrece la decisión (el permiso se evalúa con la cuenta completa de la persona).
        $this->actingAs($this->supervisor)->get(route('contabilidad.horas-extra'))->assertOk()->assertSee('Juan Pérez')->assertSee('data-excede-maximo', false)
            ->assertSee(route('contabilidad.horas-extra.decidir', $h), false)->assertSee('Aprobar');
        $this->patch(route('contabilidad.horas-extra.decidir', $h), ['decision' => 'rechazar'])->assertSessionHasErrorsIn('horas'.$h->id, 'motivo');
        $this->patch(route('contabilidad.horas-extra.decidir', $h), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $this->assertSame(HoraExtra::APROBADA, $h->fresh()->estado);

        // Tarea B: 3 h ordinarias (las primeras 8 h del día ya cubren A y 2 h de B) + 2 h extra × 1.5; la hora 11 es ordinaria.
        // 3 h × Q 120 + 2 h × Q 180 = Q 720. La tarea A no cambia.
        $this->assertSame(72000, $costoB());
        $this->assertSame(72000, (int) app(CostosOperacion::class)->deTarea($this->admin, $a)->sum('centavos'));
        $this->actingAs($this->supervisor)->get(route('mantenimientos.show', $this->mant))->assertOk()->assertSee('2.00 h extra aprobadas');

        // Las horas extra de un Supervisor las autoriza el Administrador (y nunca él mismo).
        $this->supervisor->forceFill(['tarifa_hora' => '150.00'])->save();
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $this->mant->id, 'descripcion' => 'Supervisión externa',
            'ejecutor' => 'contratista', 'contratista_id' => $this->contratista()->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->travelTo(now()->addDay()->setTime(18, 0));
        app(GestionRegistrosTiempo::class)->registrarHoras($this->supervisor, TareaTrabajo::query()->latest('id')->firstOrFail(), '9');
        $hs = HoraExtra::query()->where('user_id', $this->supervisor->id)->sole();
        $this->actingAs($this->supervisor)->patch(route('contabilidad.horas-extra.decidir', $hs), ['decision' => 'aprobar'])->assertForbidden();
        $this->actingAs($this->admin)->patch(route('contabilidad.horas-extra.decidir', $hs), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $this->assertSame([HoraExtra::APROBADA, 1.0], [$hs->fresh()->estado, (float) $hs->horas_extra]);

        // Informe de horas extra: el Supervisor ve las de su operador y las suyas; XLSX real y PDF real con el mismo alcance.
        $rango = ['desde' => now()->subMonths(2)->toDateString(), 'hasta' => now()->addMonth()->toDateString()];
        $xlsx = $this->actingAs($this->supervisor)->get(route('contabilidad.horas-extra.descargar', ['formato' => 'xlsx'] + $rango))->assertOk();
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-he');
        file_put_contents($ruta, $xlsx->getContent());
        $lector = new Reader;
        $lector->open($ruta);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            break;
        }
        $lector->close();
        unlink($ruta);
        $juan = collect($filas)->first(fn ($f) => ($f[1] ?? null) === 'Juan Pérez');
        $this->assertNotNull($juan);
        $this->assertEquals([11, 2, 1, 360, 'Aprobada'], [$juan[3], $juan[4], $juan[5], $juan[6], $juan[7]]); // 2 h × Q 120 × 1.5
        $this->assertSame('Total aprobado', end($filas)[0]);
        $pdf = $this->get(route('contabilidad.horas-extra.descargar', ['formato' => 'pdf'] + $rango))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->get(route('contabilidad.horas-extra', $rango + ['estado' => 'rechazada']))->assertOk()->assertSee('No hay horas extra registradas en este período');
        $this->get(route('contabilidad.horas-extra.descargar', ['formato' => 'csv']))->assertNotFound();
        $this->actingAs($this->juan)->get(route('contabilidad.horas-extra.descargar', ['formato' => 'xlsx']))->assertForbidden();
    }

    public function test_c7_sueldo_del_periodo_tiempo_aplicado_y_utilizacion(): void
    {
        $t = $this->tarea();
        app(GestionRegistrosTiempo::class)->registrarHoras($this->juan, $t, '4');
        $dias = Jornada::diasLaborales('2026-03-01', '2026-03-31');
        $sueldo = (int) round($dias * 8 * 12000);
        $html = $this->actingAs($this->admin)->get(route('contabilidad.sueldos', ['agrupacion' => 'mes', 'desde' => '2026-03-01', 'hasta' => '2026-03-31']))
            ->assertOk()->assertSee('data-resumen-sueldos', false)->getContent();
        $this->assertStringContainsString('Q '.number_format($sueldo / 100, 2), $html); // sueldo del período de Juan
        $this->assertStringContainsString('4.00 h · Q 480.00', $html); // tiempo aplicado
        $this->assertStringContainsString(number_format(4 * 100 / ($dias * 8), 1).' %', $html); // utilización

        $this->actingAs($this->admin)->get(route('usuarios.show', $this->juan))->assertOk()->assertSee('Sueldo y tiempo de trabajo')
            ->assertSee('Sueldo mensual equivalente');
        $this->actingAs($this->juan)->get(route('contabilidad.sueldos'))->assertForbidden();
    }

    /** Sueldos en dos grupos y costo de estructura: supervisión repartida por infraestructura y administración general. */
    public function test_sueldos_por_grupo_y_costo_de_estructura(): void
    {
        $this->supervisor->forceFill(['tarifa_hora' => '100.00'])->save();
        $this->admin->forceFill(['tarifa_hora' => '200.00'])->save();
        app(GestionRegistrosTiempo::class)->registrarHoras($this->juan, $this->tarea(), '4');
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $this->mant->id, 'descripcion' => 'Acompañar a la empresa',
            'ejecutor' => 'contratista', 'contratista_id' => $this->contratista()->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        app(GestionRegistrosTiempo::class)->registrarHoras($this->supervisor, TareaTrabajo::query()->latest('id')->firstOrFail(), '2');
        $dias = Jornada::diasLaborales('2026-03-01', '2026-03-31');
        $periodo = ['agrupacion' => 'mes', 'desde' => '2026-03-01', 'hasta' => '2026-03-31'];

        // Sueldos: operativo con utilización; supervisión y administración con costo de estructura (el Administrador solo lo ve él).
        $html = $this->actingAs($this->admin)->get(route('contabilidad.sueldos', $periodo))->assertOk()
            ->assertSee('data-grupo-sueldos="operativo"', false)->assertSee('data-grupo-sueldos="estructura"', false)->getContent();
        $this->assertStringContainsString('Ana Admin', $html);
        $this->assertStringContainsString('Q '.number_format(($dias * 8 - 2) * 100, 2), $html); // estructura de Laura: jornada − 2 h en tareas
        $this->actingAs($this->supervisor)->get(route('contabilidad.sueldos', $periodo))->assertOk()->assertDontSee('Ana Admin');

        // Resumen de costos: supervisión de INF-A y administración general, con el costo total de la institución.
        $html = $this->actingAs($this->admin)->get(route('contabilidad.index', $periodo))->assertOk()->assertSee('data-costos-estructura', false)->getContent();
        $this->assertStringContainsString('Q '.number_format(($dias * 8 - 2) * 100, 2), $html);
        $this->assertStringContainsString('Q '.number_format($dias * 8 * 200, 2), $html);
        $estructura = app(CostoEstructura::class)->para($this->admin, '2026-03-01', '2026-03-31');
        $this->assertSame([($dias * 8 - 2) * 10000, $dias * 8 * 20000], [$estructura['infraestructuras'][$this->infra->id]['supervision'], $estructura['administracion']]);
        $this->actingAs($this->supervisor)->get(route('contabilidad.index', $periodo))->assertOk()->assertDontSee('data-costos-estructura', false);
        $this->assertNull(app(CostoEstructura::class)->para($this->supervisor, '2026-03-01', '2026-03-31'));

        // La descarga del resumen incluye los costos de estructura y el costo total.
        $xlsx = $this->actingAs($this->admin)->get(route('contabilidad.descargar', ['vista' => 'resumen'] + $periodo))->assertOk();
        $ruta = tempnam(sys_get_temp_dir(), 'sigo-est');
        file_put_contents($ruta, $xlsx->getContent());
        $lector = new Reader;
        $lector->open($ruta);
        $textos = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $textos[] = (string) ($fila->toArray()[0] ?? '');
            }
            break;
        }
        $lector->close();
        unlink($ruta);
        $this->assertContains('Administración general', $textos);
        $this->assertContains('Costo total (operación + estructura)', $textos);

        // Ficha del Supervisor: sin utilización; la del Administrador solo la ve otro Administrador.
        $this->actingAs($this->admin)->get(route('usuarios.show', $this->supervisor))->assertOk()->assertSee('data-estructura-usuario', false);
        $this->actingAs($this->admin)->get(route('usuarios.show', $this->admin))->assertOk()->assertSee('Sueldo y tiempo de trabajo');
    }
}
