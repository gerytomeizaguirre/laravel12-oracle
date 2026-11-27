<?php

namespace Tests\Feature\Presupuestos;

use App\Enums\EstadoOperacion;
use App\Enums\EstadoVersionPresupuesto;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\VersionPresupuesto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M10.1 (RF-079/080, UX-45): presupuesto único por orden, partidas con importes calculados en el servidor,
 * versiones inmutables, catálogos configurables, idempotencia y auditoría.
 */
class PresupuestosM101Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_crear_presupuesto_con_moneda_explicita_y_version_uno_en_borrador(): void
    {
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee(['Esta orden no tiene presupuesto', 'Crear presupuesto', 'XTS · Moneda de prueba']);

        $this->crear(null, ['justificacion' => 'Sustitución del tablero principal.'])
            ->assertRedirect(route('operaciones.presupuesto.show', $this->operacion))->assertSessionHasNoErrors();

        $presupuesto = $this->presupuesto();
        $version = $this->vigente();
        $this->assertSame([$this->moneda->id, $this->laura->id], [(int) $presupuesto->moneda_id, (int) $presupuesto->creado_por_id]);
        $this->assertSame([1, EstadoVersionPresupuesto::Borrador, 'Sustitución del tablero principal.'], [$version->numero, $version->estado, $version->justificacion]);
        $this->assertSame('0.00', (string) $version->total_estimado);

        $evento = DB::table('eventos_auditoria')->where('accion', 'presupuesto.creado')->sole();
        $this->assertSame(['presupuesto', $presupuesto->id, $this->laura->id], [$evento->entidad_tipo, (int) $evento->entidad_id, (int) $evento->actor_id]);
        $this->assertStringNotContainsString('tablero', (string) $evento->valores);
    }

    public function test_un_solo_presupuesto_por_orden_y_reenvio_identico_no_duplica(): void
    {
        $token = (string) Str::uuid();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->crear(null, ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->assertSame(1, Presupuesto::query()->count());
        $this->assertSame(1, VersionPresupuesto::query()->count());

        // Mismo token con otro contenido: rechazado.
        $this->crear(null, ['token_envio' => $token, 'justificacion' => 'Otro contenido'])->assertSessionHasErrors('token_envio');
        // Otro token: la orden ya tiene presupuesto.
        $this->crear()->assertSessionHasErrors('presupuesto');
        $this->assertSame(1, Presupuesto::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'presupuesto.creado')->count());
    }

    public function test_moneda_inactiva_o_inexistente_se_rechaza_y_no_hay_moneda_por_defecto(): void
    {
        $this->crear(null, ['moneda_id' => 999999])->assertSessionHasErrors('moneda_id');
        $this->actingAs($this->admin)->patch(route('catalogos-presupuestarios.monedas.estado', $this->moneda), ['activo' => 0])->assertSessionHasNoErrors();
        $this->crear()->assertSessionHasErrors('moneda_id');
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.store', $this->operacion), ['token_envio' => (string) Str::uuid()])
            ->assertSessionHasErrors('moneda_id');
        $this->assertSame(0, Presupuesto::query()->count());

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))
            ->assertSee('No hay monedas activas')->assertDontSee('HNL')->assertDontSee('USD');
    }

    public function test_importe_y_total_se_calculan_en_el_servidor_con_decimales_exactos(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['cantidad' => '3', 'precio_unitario' => '0.1'])->assertSessionHasNoErrors();
        $this->partida(['cantidad' => '2.675', 'precio_unitario' => '1', 'categoria_presupuestaria_id' => $this->manoObra->id, 'unidad' => 'horas'])->assertSessionHasNoErrors();
        $this->partida(['cantidad' => '1', 'precio_unitario' => '0.005'])->assertSessionHasNoErrors();

        $version = $this->vigente();
        $this->assertSame(['0.30', '2.68', '0.01'], $this->importes($version));
        $this->assertSame('2.99', (string) $version->total_estimado);
        $partida = PartidaPresupuesto::query()->where('unidad', 'horas')->sole();
        $this->assertSame(['2.675', '1.0000', 2], [(string) $partida->cantidad, (string) $partida->precio_unitario, $partida->orden]);
    }

    public function test_importes_y_totales_enviados_por_el_navegador_se_rechazan(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        foreach (['importe' => '1', 'total_estimado' => '1', 'estado' => 'aprobada', 'orden' => 99, 'version_presupuesto_id' => 1] as $campo => $valor) {
            $this->partida([$campo => $valor])->assertSessionHasErrors($campo);
        }
        $this->crear(null, ['solicitud_autorizacion_id' => 1, 'creado_por_id' => $this->admin->id])->assertSessionHasErrors(['solicitud_autorizacion_id', 'creado_por_id']);
        $this->assertSame(0, PartidaPresupuesto::query()->count());
    }

    public function test_montos_invalidos_se_rechazan_junto_al_campo(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        foreach (['NaN', 'INF', '-5', '1e3', 'abc', '1,50', '0', '9999999999'] as $cantidad) {
            $this->partida(['cantidad' => $cantidad])->assertSessionHasErrors('cantidad');
        }
        foreach (['NaN', '-0.01', '1e2', '100000000000', '1.00001'] as $precio) {
            $this->partida(['precio_unitario' => $precio])->assertSessionHasErrors('precio_unitario');
        }
        // Importe fuera de DECIMAL(15,2).
        $this->partida(['cantidad' => '999999999', 'precio_unitario' => '99999999999'])->assertSessionHasErrors('precio_unitario');
        $this->assertSame(0, PartidaPresupuesto::query()->count());

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion));
        $this->partida(['cantidad' => 'NaN'])->assertSessionHasErrors('cantidad');
        $this->followRedirects($this->partida(['cantidad' => '-1']))
            ->assertSee('id="cantidad-error"', false)->assertSee('aria-describedby="cantidad-error"', false);
    }

    public function test_editar_y_eliminar_partidas_del_borrador_recalcula_y_audita(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '500'])->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '300'])->assertSessionHasNoErrors();
        $version = $this->vigente();
        [$primera, $segunda] = PartidaPresupuesto::query()->orderBy('orden')->get()->all();

        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.partidas.update', [$this->operacion, $version->id, $primera->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Cable THHN 12', 'cantidad' => '2', 'precio_unitario' => '300',
        ])->assertSessionHasNoErrors();
        $this->assertSame('900.00', (string) $version->fresh()->total_estimado);

        $this->actingAs($this->laura)->delete(route('operaciones.presupuesto.partidas.destroy', [$this->operacion, $version->id, $segunda->id]))->assertSessionHasNoErrors();
        $this->assertSame('600.00', (string) $version->fresh()->total_estimado);
        $this->assertSame(['presupuesto.creado', 'presupuesto.partida_agregada', 'presupuesto.partida_agregada', 'presupuesto.partida_editada', 'presupuesto.partida_eliminada'],
            DB::table('eventos_auditoria')->where('entidad_tipo', 'presupuesto')->orderBy('id')->pluck('accion')->all());
        $this->assertStringNotContainsString('THHN', (string) DB::table('eventos_auditoria')->where('accion', 'presupuesto.partida_editada')->value('valores'));

        $this->actingAs($this->laura)->patch(route('operaciones.presupuesto.versiones.update', [$this->operacion, $version->id]), ['justificacion' => 'Ajuste'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Ajuste', $version->fresh()->justificacion);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'presupuesto.borrador_editado')->count());
    }

    public function test_partida_repetida_con_el_mismo_token_no_se_duplica(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $token = (string) Str::uuid();
        $this->partida(['token_envio' => $token])->assertSessionHasNoErrors();
        $this->partida(['token_envio' => $token])->assertSessionHasNoErrors();
        $this->assertSame(1, PartidaPresupuesto::query()->count());
        $this->partida(['token_envio' => $token, 'precio_unitario' => '999'])->assertSessionHasErrors('token_envio');
        $this->assertSame(1, PartidaPresupuesto::query()->count());
        $this->assertSame('100.00', (string) $this->vigente()->total_estimado);
    }

    public function test_version_presentada_no_admite_cambios_de_partidas(): void
    {
        $version = $this->presentado();
        $partida = PartidaPresupuesto::query()->firstOrFail();

        $this->partida([], null, $version->id)->assertSessionHasErrors('version');
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.partidas.update', [$this->operacion, $version->id, $partida->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Ajuste', 'cantidad' => '1', 'precio_unitario' => '1',
        ])->assertSessionHasErrors('version');
        $this->actingAs($this->laura)->delete(route('operaciones.presupuesto.partidas.destroy', [$this->operacion, $version->id, $partida->id]))->assertSessionHasErrors('version');
        $this->actingAs($this->laura)->patch(route('operaciones.presupuesto.versiones.update', [$this->operacion, $version->id]), ['justificacion' => 'X'])->assertSessionHasErrors('version');
        $this->assertSame(['500.00', '300.00'], $this->importes($version));
        $this->assertSame('800.00', (string) $version->fresh()->total_estimado);
    }

    public function test_no_se_presenta_sin_partidas_ni_con_categoria_desactivada(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasErrors('version');
        $this->partida(['categoria_presupuestaria_id' => $this->manoObra->id])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->patch(route('catalogos-presupuestarios.categorias.estado', $this->manoObra), ['activo' => 0])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasErrors('version');
        $this->assertSame(EstadoVersionPresupuesto::Borrador, $this->vigente()->estado);
        // Una categoría desactivada no se usa en partidas nuevas.
        $this->partida(['categoria_presupuestaria_id' => $this->manoObra->id])->assertSessionHasErrors('categoria_presupuestaria_id');
    }

    public function test_desactivar_categoria_conserva_partidas_historicas(): void
    {
        $version = $this->aprobado();
        $this->actingAs($this->admin)->patch(route('catalogos-presupuestarios.categorias.estado', $this->materiales), ['activo' => 0])->assertSessionHasNoErrors();
        $this->assertSame(2, PartidaPresupuesto::query()->where('categoria_presupuestaria_id', $this->materiales->id)->count());
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('Categoría desactivada')->assertSee('800.00');
        $this->assertSame(EstadoVersionPresupuesto::Aprobada, $version->fresh()->estado);
    }

    public function test_versionado_devuelta_corregida_y_aprobada_conserva_la_historia(): void
    {
        // v1: 500 + 300 = 800, devuelta para corregir.
        $v1 = $this->presentado();
        $this->decidir($this->sofia, 'devuelta', 'Actualizar la cotización de materiales.')->assertSessionHasNoErrors();
        $this->assertSame(EstadoVersionPresupuesto::Devuelta, $v1->fresh()->estado);

        // v2 copia las partidas; se corrige la primera a 600 → 900 y se aprueba.
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $v2 = $this->vigente();
        $this->assertSame([2, $v1->id, EstadoVersionPresupuesto::Borrador], [$v2->numero, (int) $v2->version_base_id, $v2->estado]);
        $primera = PartidaPresupuesto::query()->where('version_presupuesto_id', $v2->id)->orderBy('orden')->firstOrFail();
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.partidas.update', [$this->operacion, $v2->id, $primera->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Partida 1', 'cantidad' => '1', 'precio_unitario' => '600',
        ])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        $this->decidir($this->sofia, 'aprobada')->assertSessionHasNoErrors();

        $this->assertSame(['500.00', '300.00'], $this->importes($v1->fresh()));
        $this->assertSame('800.00', (string) $v1->fresh()->total_estimado);
        $this->assertSame(['600.00', '300.00'], $this->importes($v2->fresh()));
        $this->assertSame([EstadoVersionPresupuesto::Aprobada, '900.00'], [$v2->fresh()->estado, (string) $v2->fresh()->total_estimado]);
        $this->assertSame('Actualizar la cotización de materiales.', $v1->fresh()->solicitud->motivo_decision);
        $this->assertSame($v2->id, $this->presupuesto()->versionAutorizada->id);

        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.show', [$this->operacion, 'version' => 1]))->assertOk()
            ->assertSee(['Versión 1', 'Devuelta para corregir', 'Actualizar la cotización de materiales.', '800.00', '900.00', 'Monto autorizado']);
    }

    public function test_solo_una_version_abierta_y_nueva_version_idempotente(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->nuevaVersion()->assertSessionHasErrors('version');
        $this->partida()->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->nuevaVersion()->assertSessionHasErrors('version');
        $this->flushSession();
        $this->decidir($this->sofia, 'rechazada', 'Fuera de alcance.')->assertSessionHasNoErrors();

        $token = (string) Str::uuid();
        $this->nuevaVersion(null, $token)->assertSessionHasNoErrors();
        $this->nuevaVersion(null, $token)->assertSessionHasNoErrors();
        $this->assertSame(2, VersionPresupuesto::query()->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'presupuesto.version_creada')->count());
    }

    public function test_ids_de_version_o_partida_de_otro_presupuesto_responden_404(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->partida()->assertSessionHasNoErrors();
        $propia = $this->vigente();
        $partida = PartidaPresupuesto::query()->firstOrFail();

        $otra = Operacion::factory()->en($this->area, $this->laura)->estado(EstadoOperacion::Planificada)
            ->create(['proceso_id' => $this->procesoOrden->id, 'fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.store', $otra), ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.partidas.store', [$otra, $propia->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Ajuste', 'cantidad' => '1', 'precio_unitario' => '1',
        ])->assertNotFound();
        $otraVersion = Presupuesto::query()->where('operacion_id', $otra->id)->sole()->versiones()->sole();
        $this->actingAs($this->laura)->delete(route('operaciones.presupuesto.partidas.destroy', [$otra, $otraVersion->id, $partida->id]))->assertNotFound();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.versiones.presentar', [$otra, $propia->id]))->assertNotFound();
        $this->assertSame(1, PartidaPresupuesto::query()->count());
    }

    public function test_panel_ux45_muestra_resumen_partidas_y_acciones_permitidas(): void
    {
        $this->aprobado();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee(['Presupuesto de', 'XTS · Moneda de prueba', 'Estimado (versión 1)', 'XTS 800.00', 'Comprometido', 'Pagado', 'Pendiente de pago',
                'Aprobada', 'Versión vigente', 'Última actualización', 'Laura Gómez', 'Categoría', 'Concepto', 'Cantidad', 'Unidad',
                'Precio unitario', 'Importe', 'Total (XTS)', 'Crear versión 2', 'Historial de versiones'])
            ->assertDontSee('Añadir partida')->assertDontSee('Registrar decisión');

        // Ficha de la orden: resumen y acceso al presupuesto.
        $this->actingAs($this->laura)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertSee(['Presupuesto', 'Abrir el presupuesto', 'XTS 800.00']);
    }

    public function test_aprobado_vigente_coexiste_con_nueva_propuesta_pendiente(): void
    {
        $v1 = $this->aprobado();
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $this->partida(['precio_unitario' => '200'])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();

        $this->assertSame($v1->id, $this->presupuesto()->versionAutorizada->id);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('La versión 1 sigue siendo el monto autorizado')->assertSee('XTS 1,000.00')->assertSee('XTS 800.00');

        // Rechazar la v2 no retira la autorización de la v1.
        $this->decidir($this->sofia, 'rechazada', 'No justificado.')->assertSessionHasNoErrors();
        $this->assertSame($v1->id, $this->presupuesto()->versionAutorizada->id);
        $this->assertSame(0, DB::table('eventos_auditoria')->where('accion', 'presupuesto.version_autorizada_cambiada')
            ->where('valores', 'like', '%"despues":'.$this->vigente()->id.'%')->count());
    }
}
