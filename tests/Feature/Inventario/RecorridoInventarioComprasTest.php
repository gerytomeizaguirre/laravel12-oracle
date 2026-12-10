<?php

namespace Tests\Feature\Inventario;

use App\Models\ConteoInventario;
use App\Models\FacturaCompra;
use App\Models\InfraestructuraCritica;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Moneda;
use App\Models\MovimientoPresupuesto;
use App\Models\OrdenCompra;
use App\Models\PresupuestoAnual;
use App\Models\Proveedor;
use App\Models\SolicitudCompra;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\TrasladoMaterial;
use App\Models\User;
use App\Queries\Contabilidad\CostosOperacion;
use App\Queries\Contabilidad\FiltrosCosto;
use App\Queries\Finanzas\EstadoCuentaInfraestructura;
use App\Support\Inventario\Cantidades;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\Feature\Reportes\LecturaDocumentos;
use Tests\TestCase;

/**
 * Recorrido completo de inventario y compras con reportes:
 * - existencia inicial de cable; compra de reposición (filtros, cable y un servicio) recibida en dos partes, facturada y
 *   pagada en dos pagos; compra de un operador para un correctivo, recibida en parte y cerrada por lo recibido, con
 *   factura pagada en parte; compra anulada sin recibir;
 * - consumo con devolución de sobrante en una tarea del correctivo, conteo físico con diferencias, traslado a otra
 *   infraestructura (recibido) y otro cancelado;
 * - se comprueba que existencias, costo promedio, presupuesto, Contabilidad, Gastos, reporte de Compras y reporte de
 *   Inventario (pantalla, XLSX y PDF) muestran exactamente lo registrado, con el alcance y los importes de cada rol.
 */
class RecorridoInventarioComprasTest extends TestCase
{
    use ContextoInfraestructura, LecturaDocumentos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    private User $admin;

    private User $sara;

    private User $marco;

    private User $ajeno;

    private User $ana;

    private InfraestructuraCritica $dc;

    private InfraestructuraCritica $planta;

    private PresupuestoAnual $presupuesto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Zona::ZONA)); // lunes
        $this->admin = User::factory()->administrador()->create();
        $this->sara = $this->crearSupervisor(['name' => 'Sara Supervisora']);
        $this->marco = $this->crearSupervisor(['name' => 'Marco Supervisor']);
        $this->ajeno = $this->crearSupervisor(['name' => 'Supervisor Ajeno']);
        $this->dc = $this->crearInfraestructura($this->sara, ['codigo' => 'DC-1', 'nombre' => 'Centro de datos']);
        $this->planta = $this->crearInfraestructura($this->marco, ['codigo' => 'PL-1', 'nombre' => 'Planta de bombeo']);
        $this->crearInfraestructura($this->ajeno, ['codigo' => 'OT-1', 'nombre' => 'Otra']);
        $this->ana = $this->crearOperador($this->dc, ['name' => 'Ana Operadora']);
        $this->ana->forceFill(['tarifa_hora' => '50.00'])->save();
        $moneda = (new Moneda)->forceFill(['codigo' => 'GTQ', 'nombre' => 'Quetzal', 'activo' => true, 'creado_por_id' => $this->admin->id]);
        $moneda->save();
        $this->como($this->admin)->post(route('presupuestos-anuales.store'), ['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '500000'])->assertSessionHasNoErrors();
        $this->presupuesto = PresupuestoAnual::query()->sole();
        $this->como($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->dc->id, 'monto' => '100000'])->assertSessionHasNoErrors();
        $this->como($this->admin)->post(route('finanzas.distribuir', $this->presupuesto), ['infraestructura_id' => $this->planta->id, 'monto' => '50000'])->assertSessionHasNoErrors();
    }

    private function como(User $u): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function proveedor(string $razon): Proveedor
    {
        $p = new Proveedor;
        $p->forceFill(['razon_social' => $razon, 'razon_clave' => mb_strtolower($razon), 'contacto_comercial' => 'Contacto', 'correo' => 'demo@example.test',
            'telefono' => '0000-0000', 'token_envio' => (string) Str::uuid(), 'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
            'tipo' => 'empresa'])->save();
        $p->forceFill(['codigo' => 'PRV-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT)])->save();
        DB::table('versiones_proveedor')->insert(['proveedor_id' => $p->id, 'version' => 1, 'datos' => '{}', 'registrada_por_id' => $this->admin->id, 'created_at' => now()]);

        return $p;
    }

    private function material(User $actor, InfraestructuraCritica $infra, string $codigo, string $nombre, string $unidad): Material
    {
        $this->como($actor)->post(route('materiales.store'), ['codigo' => $codigo, 'nombre' => $nombre, 'unidad' => $unidad, 'infraestructura_id' => $infra->id,
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        return Material::query()->where('codigo', $codigo)->firstOrFail();
    }

    private function existencia(Material $m): string
    {
        return (string) Cantidades::de($m->fresh()->existencia);
    }

    private function costo(Material $m): string
    {
        return (string) Cantidades::costo($m->fresh()->costo_promedio);
    }

    private function balance(InfraestructuraCritica $i): array
    {
        return app(EstadoCuentaInfraestructura::class)->calcular($this->presupuesto->fresh(), $i->id);
    }

    private function recibir(OrdenCompra $o, array $cantidades, string $conforme = '1'): void
    {
        $this->como($this->sara)->post(route('ordenes-compra.recibir', $o), ['cantidades' => $cantidades, 'conforme' => $conforme,
            'observaciones' => 'Recepción en bodega', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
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

    public function test_recorrido_de_inventario_y_compras_con_reportes(): void
    {
        $suministros = $this->proveedor('Suministros Eléctricos S. A.');
        $ferreteria = $this->proveedor('Ferretería Central');
        $cable = $this->material($this->sara, $this->dc, 'CAB-01', 'Cable de batería', 'metros');
        $filtro = $this->material($this->sara, $this->dc, 'FIL-01', 'Filtro de aire', 'unidades');
        $filtroPlanta = $this->material($this->marco, $this->planta, 'FIL-P1', 'Filtro de aire (planta)', 'unidades');

        // ---- Existencia inicial: 20 m de cable a Q 20.
        $this->como($this->sara)->post(route('materiales.entrada', $cable), ['cantidad' => '20', 'costo_unitario' => '20', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->como($this->ana)->post(route('materiales.entrada', $cable), ['cantidad' => '1', 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame(['20.000', '20.0000'], [$this->existencia($cable), $this->costo($cable)]);

        // ---- Compra 1 (reposición de la Supervisora, queda aprobada): 10 filtros × 150, 10 m de cable × 26 y una calibración de 2,500.
        $this->como($this->sara)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'reposicion', 'origen_id' => $this->dc->id,
            'justificacion' => 'Reponer existencia de la bodega del centro de datos.', 'lineas' => [
                ['material_id' => $filtro->id, 'cantidad' => '10'], ['material_id' => $cable->id, 'cantidad' => '10'],
                ['descripcion' => 'Calibración de analizador de redes', 'unidad' => 'servicio', 'cantidad' => '1'],
            ], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $s1 = SolicitudCompra::query()->latest('id')->firstOrFail()->load('lineas');
        $this->assertSame('aprobada', $s1->estado->value);
        [$lf, $lc, $ls] = $s1->lineas->all();
        $this->como($this->sara)->post(route('ordenes-compra.store', $s1), ['proveedor_id' => $suministros->id, 'fecha_entrega' => '2026-03-06',
            'precios' => [$lf->id => '150', $lc->id => '26', $ls->id => '2500'], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $o1 = OrdenCompra::query()->latest('id')->firstOrFail()->load('lineas');
        $this->assertSame('4260.00', (string) $o1->total);
        $this->assertSame([426000, 0], [$this->balance($this->dc)['comprometido'], $this->balance($this->dc)['ejecutado']]);
        [$of, $oc, $os] = $o1->lineas->all();

        // Recepción en dos partes; el cable recalcula el costo promedio ((20 × 20 + 10 × 26) / 30 = 22).
        $this->travelTo(CarbonImmutable::create(2026, 3, 3, 9, 0, 0, Zona::ZONA));
        $this->recibir($o1, [$of->id => '6', $oc->id => '10', $os->id => '0']);
        $this->assertSame(['6.000', '150.0000', '30.000', '22.0000'], [$this->existencia($filtro), $this->costo($filtro), $this->existencia($cable), $this->costo($cable)]);
        $this->assertSame([116000, 426000 - 116000], [$this->balance($this->dc)['ejecutado'], $this->balance($this->dc)['comprometido']]);
        $this->recibir($o1, [$of->id => '4', $os->id => '1']);
        $this->assertSame('recibida', $o1->fresh()->estado->value);
        $this->assertSame([426000, 0], [$this->balance($this->dc)['ejecutado'], $this->balance($this->dc)['comprometido']]);
        // Factura y dos pagos: un solo gasto por recepción, nada más.
        $this->como($this->sara)->post(route('facturas-compra.store', $o1), ['numero' => 'A-1001', 'fecha_emision' => '2026-03-03', 'importe' => '4260',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $f1 = FacturaCompra::query()->latest('id')->firstOrFail();
        foreach (['3000', '1260'] as $pago) {
            $this->como($this->sara)->post(route('facturas-compra.pagar', $f1), ['fecha' => '2026-03-03', 'importe' => $pago, 'referencia' => 'TRF '.$pago,
                'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        }
        $this->assertSame(['pagada', '0.00'], [$f1->fresh()->estado->value, $f1->fresh('pagos')->saldo()]);
        $this->assertSame(426000, $this->balance($this->dc)['ejecutado'], 'Pagar no crea un segundo gasto.');

        // ---- Correctivo desde un ticket; Ana pide una compra para él (Compra 2: 5 filtros × 160, Ferretería).
        $this->como($this->ana)->post(route('tickets.store'), ['activo_id' => $this->crearActivo($this->dc, null, ['codigo' => 'UPS-1', 'nombre' => 'UPS'])->id,
            'tipo' => 'falla', 'titulo' => 'El UPS no sostiene la carga', 'descripcion' => 'Se apaga al cortar la energía.', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $ticket = Ticket::query()->sole();
        $this->como($this->sara)->post(route('tickets.correctivo', $ticket), ['fecha_programada' => '2026-03-04', 'prioridad' => 'alta', 'responsable_id' => $this->sara->id])->assertSessionHasNoErrors();
        $correctivo = Mantenimiento::query()->sole();
        $tarea = $this->tareaDe($correctivo); // la compra la pide quien trabaja en el correctivo
        $this->como($this->ana)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'mantenimiento', 'origen_id' => $correctivo->id,
            'justificacion' => 'Filtros para el correctivo del UPS.', 'lineas' => [['material_id' => $filtro->id, 'cantidad' => '5']],
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $s2 = SolicitudCompra::query()->latest('id')->firstOrFail();
        $this->assertSame('enviada', $s2->estado->value);
        $this->como($this->ajeno)->post(route('solicitudes-compra.decidir', $s2), ['decision' => 'aprobar'])->assertForbidden();
        $this->como($this->sara)->post(route('solicitudes-compra.decidir', $s2), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('ordenes-compra.store', $s2), ['proveedor_id' => $ferreteria->id, 'fecha_entrega' => '2026-03-05',
            'precios' => [$s2->fresh('lineas')->lineas[0]->id => '160'], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $o2 = OrdenCompra::query()->latest('id')->firstOrFail()->load('lineas');
        // Llegan 2 de 5 y se cierra por lo recibido: gasto 320, se liberan 480.
        $this->recibir($o2, [$o2->lineas[0]->id => '2'], '0');
        $this->como($this->sara)->post(route('ordenes-compra.finalizar', [$o2, 'cerrar']), ['motivo' => 'El proveedor no tiene más existencia.'])->assertSessionHasNoErrors();
        $this->assertSame('cerrada', $o2->fresh()->estado->value);
        $this->como($this->sara)->post(route('facturas-compra.store', $o2), ['numero' => 'FC-77', 'fecha_emision' => '2026-03-03', 'importe' => '320',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $f2 = FacturaCompra::query()->latest('id')->firstOrFail();
        $this->como($this->sara)->post(route('facturas-compra.pagar', $f2), ['fecha' => '2026-03-03', 'importe' => '100', 'referencia' => 'Anticipo',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        // Filtros: 12 en existencia, promedio (10 × 150 + 2 × 160) / 12 = 151.6667.
        $this->assertSame(['12.000', '151.6667'], [$this->existencia($filtro), $this->costo($filtro)]);

        // ---- Compra 3: emitida y anulada sin recibir (no deja gasto ni compromiso).
        $this->como($this->sara)->post(route('solicitudes-compra.store'), ['origen_tipo' => 'reposicion', 'origen_id' => $this->dc->id,
            'justificacion' => 'Cable adicional de reserva.', 'lineas' => [['material_id' => $cable->id, 'cantidad' => '40']], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $s3 = SolicitudCompra::query()->latest('id')->firstOrFail()->load('lineas');
        $this->como($this->sara)->post(route('ordenes-compra.store', $s3), ['proveedor_id' => $suministros->id, 'fecha_entrega' => '2026-03-09',
            'precios' => [$s3->lineas[0]->id => '25'], 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $o3 = OrdenCompra::query()->latest('id')->firstOrFail();
        $this->assertSame(100000, $this->balance($this->dc)['comprometido']);
        $this->como($this->sara)->post(route('ordenes-compra.finalizar', [$o3, 'anular']), ['motivo' => 'Se consiguió con otra infraestructura.'])->assertSessionHasNoErrors();
        $b = $this->balance($this->dc);
        $this->assertSame([0, 458000], [$b['comprometido'], $b['ejecutado']], 'Ejecutado = 4,260 + 320.');
        $this->assertSame(0, $this->balance($this->planta)['ejecutado']);

        // ---- Consumo en el correctivo: Ana pide 5 m de cable, usa 4 y devuelve 1 (costo 4 × 22 = 88).
        $this->travelTo(CarbonImmutable::create(2026, 3, 4, 9, 0, 0, Zona::ZONA));
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'en_progreso', 'comentario' => 'Pido cable',
            'materiales' => [['material_id' => $cable->id, 'cantidad' => '5']]])->assertSessionHasNoErrors();
        $sm = SolicitudMaterial::query()->sole();
        $linea = $sm->lineas()->sole();
        $this->como($this->sara)->patch(route('solicitudes-material.decidir', $sm), ['autorizadas' => [$linea->id => '5']])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('solicitudes-material.entregar', $sm))->assertSessionHasNoErrors();
        $this->assertSame('25.000', $this->existencia($cable));
        $this->como($this->ana)->post(route('solicitudes-material.uso', $sm), ['consumidas' => [$linea->id => '4']])->assertSessionHasNoErrors();
        $this->assertSame(['26.000', '22.0000'], [$this->existencia($cable), $this->costo($cable)], 'El sobrante vuelve al mismo costo.');
        $this->como($this->ana)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'comentario' => 'Cable cambiado', 'horas' => '1'])->assertSessionHasNoErrors();
        $this->como($this->sara)->patch(route('mantenimientos.estado', $correctivo), ['estado' => 'en_revision'])->assertSessionHasNoErrors();
        $this->como($this->sara)->post(route('mantenimientos.revision', $correctivo), ['resultado' => 'conforme', 'lista' => self::LISTA])->assertSessionHasNoErrors();
        $this->assertSame(8800, (int) app(CostosOperacion::class)->lineas($this->admin, new FiltrosCosto(mantenimientoId: $correctivo->id))->where('concepto', 'materiales')->sum('centavos'));

        // ---- Conteo físico: cable 25 (sistema 26 → resta 1), filtros 12 (sin diferencia).
        $this->como($this->ana)->get(route('conteos-inventario.index'))->assertForbidden();
        $this->como($this->sara)->post(route('conteos-inventario.store'), ['infraestructura_id' => $this->dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $conteo = ConteoInventario::query()->with('lineas')->sole();
        $lineaDe = fn (Material $m) => $conteo->lineas->firstWhere('material_id', $m->id)->id;
        $this->como($this->sara)->put(route('conteos-inventario.update', $conteo), ['version' => $conteo->version, 'accion' => 'presentar',
            'cantidades' => [$lineaDe($cable) => '25', $lineaDe($filtro) => '12']])->assertSessionHasNoErrors();
        $this->como($this->ajeno)->post(route('conteos-inventario.aprobar', $conteo))->assertForbidden();
        $this->como($this->sara)->post(route('conteos-inventario.aprobar', $conteo))->assertSessionHasNoErrors();
        $this->assertSame(['25.000', '12.000'], [$this->existencia($cable), $this->existencia($filtro)]);

        // ---- Traslado: 3 filtros a la planta (los recibe Marco al costo promedio); un segundo envío se cancela.
        $this->travelTo(CarbonImmutable::create(2026, 3, 5, 9, 0, 0, Zona::ZONA));
        $this->como($this->sara)->post(route('traslados-material.store', $filtro), ['infraestructura_destino_id' => $this->planta->id, 'cantidad' => '3',
            'motivo' => 'Apoyo a la planta', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $t1 = TrasladoMaterial::query()->latest('id')->firstOrFail();
        $this->como($this->sara)->post(route('traslados-material.recibir', $t1), ['material_destino_id' => $filtroPlanta->id])->assertForbidden();
        $this->como($this->marco)->post(route('traslados-material.recibir', $t1), ['material_destino_id' => $filtroPlanta->id])->assertSessionHasNoErrors();
        $this->assertSame(['9.000', '3.000', '151.6667'], [$this->existencia($filtro), $this->existencia($filtroPlanta), $this->costo($filtroPlanta)]);
        $this->como($this->sara)->post(route('traslados-material.store', $filtro), ['infraestructura_destino_id' => $this->planta->id, 'cantidad' => '2',
            'motivo' => 'Segundo envío', 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $t2 = TrasladoMaterial::query()->latest('id')->firstOrFail();
        $this->assertSame('7.000', $this->existencia($filtro));
        $this->como($this->sara)->post(route('traslados-material.cancelar', $t2), ['motivo_cancelacion' => 'Ya no lo necesitan'])->assertSessionHasNoErrors();
        $this->assertSame('9.000', $this->existencia($filtro));

        // ================= Reportes =================
        // ---- Compras: tres órdenes con total, recibido, facturado, pagado y por pagar.
        $c = $this->totales('compras');
        $this->assertSame([3, 1, 1, 1, 0, 0], [$c['Total de órdenes'], $c['Recibida completa'], $c['Cerrada por lo recibido'], $c['Anulada'], $c['Emitida'], $c['Recibida en parte']]);
        $filas = collect($this->filas('compras'))->keyBy('codigo');
        $this->assertSame(['4260.00', '4260.00', '4260.00', '4260.00', '0.00', 'Recibida completa'], array_map(fn ($k) => $filas[$o1->codigo][$k], ['total', 'recibido', 'facturado', 'pagado', 'por_pagar', 'estado']));
        $this->assertSame(['800.00', '320.00', '320.00', '100.00', '220.00'], [$filas[$o2->codigo]['total'], $filas[$o2->codigo]['recibido'], $filas[$o2->codigo]['facturado'], $filas[$o2->codigo]['pagado'], $filas[$o2->codigo]['por_pagar']]);
        $this->assertSame(['1000.00', '0.00', 'Anulada'], [$filas[$o3->codigo]['total'], $filas[$o3->codigo]['recibido'], $filas[$o3->codigo]['estado']]);
        $this->assertEqualsCanonicalizing([$o1->codigo, $o3->codigo], array_column($this->filas('compras', ['empresa' => $suministros->id]), 'codigo'));
        $this->assertSame([$o2->codigo], array_column($this->filas('compras', ['empresa' => $ferreteria->id]), 'codigo'));
        $this->assertSame([$o2->codigo], array_column($this->filas('compras', ['estado' => 'cerrada']), 'codigo'));
        $this->assertSame([], $this->filas('compras', ['infraestructura' => $this->planta->id]));
        $this->assertSame([], $this->filas('compras', [], $this->ajeno), 'El supervisor ajeno no ve compras del centro de datos.');
        $this->assertCount(3, $this->filas('compras', [], $this->sara));
        // Totales de dinero de todas las órdenes filtradas; el operador no los ve.
        $this->assertSame(['5060.00', '4580.00', '4580.00', '4360.00', '220.00'], [$c['Total de las órdenes (sin anuladas)'], $c['Recibido (gasto)'], $c['Facturado'], $c['Pagado'], $c['Por pagar']]);
        $cf = $this->totales('compras', ['empresa' => $ferreteria->id]);
        $this->assertSame(['800.00', '320.00', '320.00', '100.00', '220.00'], [$cf['Total de las órdenes (sin anuladas)'], $cf['Recibido (gasto)'], $cf['Facturado'], $cf['Pagado'], $cf['Por pagar']]);
        $this->assertSame('0.00', $this->totales('compras', ['estado' => 'anulada'])['Total de las órdenes (sin anuladas)']);
        $this->assertSame('4360.00', $this->totales('compras', [], $this->sara)['Pagado']);
        $this->assertSame('0.00', $this->totales('compras', [], $this->ajeno)['Recibido (gasto)']);
        $cAna = $this->totales('compras', [], $this->ana);
        $this->assertArrayNotHasKey('Pagado', $cAna);
        $this->assertArrayNotHasKey('Total de las órdenes (sin anuladas)', $cAna);
        $consultaC = ['reporte' => 'compras', 'desde' => '2026-03-01', 'hasta' => '2026-03-31'];
        $hojas = $this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consultaC))->assertOk()->getContent());
        $enc = $this->encabezadosXlsx($hojas);
        $suma = fn (string $col) => round(array_sum(array_map(fn ($f) => (float) $f[array_search($col, $enc, true)], $this->datosXlsx($hojas))), 2);
        $this->assertSame([3, 6060.0, 4580.0, 4360.0, 220.0], [count($this->datosXlsx($hojas)), $suma('Total'), $suma('Recibido (gasto)'), $suma('Pagado'), $suma('Por pagar')]);
        $this->assertStringContainsString($o2->codigo, $this->textoPdf($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $consultaC))->assertOk()->getContent()));

        // ---- Inventario: movimientos por tipo, saldo e importe; filtros; alcance.
        $i = $this->totales('inventario');
        $this->assertSame([5, 1, 1, 1, 2, 2, 1], [$i['Entrada'], $i['Consumo'], $i['Devolución de sobrante'], $i['Ajuste (resta)'], $i['Traslado (entrada)'], $i['Traslado (salida)'], $i['Materiales distintos'] - 2],
            'Entradas: inicial + cable y filtros (1.ª recepción) + filtros (2.ª) + filtros (compra 2); traslado: dos salidas; dos entradas (la recepción en la planta y la devolución al cancelar).');
        $movCable = collect($this->filas('inventario'))->where('material_codigo', 'CAB-01')->values();
        $this->assertSame(['20.000', '30.000', '25.000', '26.000', '25.000'], $movCable->pluck('saldo')->all());
        $this->assertSame(['400.00', '260.00', '110.00', '22.00', '22.00'], $movCable->pluck('importe')->all(), 'Entradas al costo de compra; consumo y ajuste al promedio de Q 22.');
        $this->assertSame(['Entrada', 'Entrada', 'Consumo', 'Devolución de sobrante', 'Ajuste (resta)'], $movCable->pluck('tipo')->all());
        $this->assertSame($correctivo->codigo, $movCable[2]['origen']);
        $this->assertSame($conteo->codigo, $movCable[4]['origen']);
        $this->assertSame(['FIL-P1'], array_values(array_unique(array_column($this->filas('inventario', ['infraestructura' => $this->planta->id]), 'material_codigo'))));
        $this->assertCount(1, $this->filas('inventario', ['tipo' => 'consumo']));
        $this->assertSame([], $this->filas('inventario', [], $this->ajeno));
        $this->assertSame(['FIL-P1'], array_values(array_unique(array_column($this->filas('inventario', [], $this->marco), 'material_codigo'))));
        $deAna = $this->filas('inventario', [], $this->ana);
        $this->assertNotEmpty($deAna);
        $this->assertArrayNotHasKey('importe', $deAna[0], 'El operador no ve importes.');
        // Totales de dinero: importe de entradas y salidas del período y valor actual en existencia; cuadran con las filas.
        $this->assertSame(['3260.33', '890.33', '2370.00'], [$i['Importe de entradas'], $i['Importe de salidas'], $i['Valor actual en existencia']],
            'Entradas: cable 400 + 260 + 22, filtros 900 + 600 + 320, traslados 455 + 303.33; salidas: 110 + 22 + 455 + 303.33; existencia: 550 + 1,365 + 455.');
        $todas = collect($this->filas('inventario'));
        $sumaFilas = fn (bool $entra) => number_format($todas->filter(fn ($f) => isset($f['entrada']) === $entra)->sum(fn ($f) => (float) $f['importe']), 2, '.', '');
        $this->assertSame([$i['Importe de entradas'], $i['Importe de salidas']], [$sumaFilas(true), $sumaFilas(false)]);
        $ip = $this->totales('inventario', ['infraestructura' => $this->planta->id]);
        $this->assertSame(['455.00', '0.00', '455.00'], [$ip['Importe de entradas'], $ip['Importe de salidas'], $ip['Valor actual en existencia']]);
        $this->assertSame('110.00', $this->totales('inventario', ['tipo' => 'consumo'])['Importe de salidas']);
        $this->assertSame('455.00', $this->totales('inventario', [], $this->marco)['Valor actual en existencia']);
        $this->assertSame('0.00', $this->totales('inventario', [], $this->ajeno)['Valor actual en existencia']);
        $this->assertArrayNotHasKey('Valor actual en existencia', $this->totales('inventario', [], $this->ana));
        $consultaI = ['reporte' => 'inventario', 'desde' => '2026-03-01', 'hasta' => '2026-03-31'];
        $this->assertCount(count($this->filas('inventario')), $this->datosXlsx($this->leerXlsx($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'xlsx'] + $consultaI))->assertOk()->getContent())));
        $this->assertStringContainsString('CAB-01', $this->textoPdf($this->como($this->admin)->get(route('reportes.exportar', ['formato' => 'pdf'] + $consultaI))->assertOk()->getContent()));

        // ---- Contabilidad y Gastos: compras recibidas aparte; el consumo como material del correctivo.
        $porInfra = $this->como($this->admin)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertOk()->viewData('porInfraestructura');
        $porInfra = collect($porInfra)->keyBy('id');
        $this->assertSame(458000, $porInfra[$this->dc->id]['conceptos']['compras']);
        $this->assertSame(8800, $porInfra[$this->dc->id]['conceptos']['materiales']);
        $this->como($this->admin)->get(route('contabilidad.index', ['desde' => '2026-03-01', 'hasta' => '2026-03-31']))->assertSee('Compras recibidas')
            ->assertSee('estén o no pagadas')->assertDontSee('Compras pagadas');
        $g = $this->totales('gastos');
        $this->assertSame(['88.00', '50.00', '138.00'], [$g['Materiales'], $g['Mano de obra interna'], $g['Costo de operación']], 'Gastos no suma compras: lo comprado cuenta al consumirse.');
        $this->assertSame('88.00', $this->totales('gastos', ['ejecucion' => 'interna'])['Materiales']);

        // ---- Fichas: material con valor en existencia, orden con facturas y pagos, presupuesto con sus órdenes.
        $this->como($this->sara)->get(route('materiales.show', $cable))->assertOk()->assertSee('Q 22.0000')->assertSee('Valor en existencia: Q 550.00');
        $this->como($this->sara)->get(route('materiales.show', $filtro))->assertOk()->assertSee('Valor en existencia: Q 1,365.00');
        $this->como($this->ana)->get(route('materiales.show', $cable))->assertOk()->assertDontSee('Valor en existencia: Q');
        $this->como($this->sara)->get(route('ordenes-compra.show', $o2))->assertOk()->assertSee('Cerrada por lo recibido')->assertSee('FC-77');
        $this->como($this->sara)->get(route('presupuestos-anuales.show', $this->presupuesto))->assertOk()->assertSee($o1->codigo)->assertSee($o2->codigo);
        $this->assertSame(1, MovimientoPresupuesto::query()->where('orden_compra_id', $o3->id)->where('tipo', 'liberacion')->count());
    }

    private function tareaDe(Mantenimiento $m): TareaTrabajo
    {
        $this->como($this->sara)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Cambiar cable de baterías', 'ejecutor' => 'propio',
            'responsable_id' => $this->ana->id, 'fecha_prevista' => now(Zona::ZONA)->toDateString()])->assertSessionHasNoErrors();

        return TareaTrabajo::query()->latest('id')->firstOrFail();
    }
}
