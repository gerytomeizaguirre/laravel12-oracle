<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\CrearPresupuesto;
use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Presupuestos\GuardarPartida;
use App\Enums\EstadoOperacion;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * M10.1: permisos de los cuatro roles, alcance por área y proceso, IDs ajenos, llamadas directas, fugas por la
 * interfaz y restricciones de base de datos (inmutabilidad, rangos, reversión protegida).
 */
class PermisosPresupuestosM101Test extends TestCase
{
    use ContextoPresupuestos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
    }

    public function test_administrador_no_gestiona_y_auditor_solo_consulta(): void
    {
        $this->crear($this->admin)->assertForbidden();
        $this->crear()->assertSessionHasNoErrors();
        $this->partida([], $this->admin)->assertForbidden();
        $this->partida()->assertSessionHasNoErrors();
        $this->actingAs($this->auditor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()
            ->assertSee('100.00')->assertDontSee('Añadir partida')->assertDontSee('Presentar para autorización')->assertDontSee('Registrar decisión');
        $this->partida([], $this->auditor)->assertForbidden();
        $this->presentar($this->auditor)->assertForbidden();
        $this->nuevaVersion($this->auditor)->assertForbidden();
        $this->assertSame(1, PartidaPresupuesto::query()->count());
    }

    /** B-01 (D-02): sin asignación vigente al proceso de la orden, el Auditor no consulta importes; la revocación lo retira. */
    public function test_b01_auditor_sin_asignacion_no_consulta_el_presupuesto(): void
    {
        // El Administrador queda excluido de los actos económicos (B-02): prepara la gestora designada.
        $this->crear()->assertSessionHasNoErrors();
        $this->partida()->assertSessionHasNoErrors();
        $ruta = route('operaciones.presupuesto.show', $this->operacion);

        $sinAsignacion = User::factory()->rol('auditor')->create();
        $this->actingAs($sinAsignacion)->get($ruta)->assertForbidden();
        $this->actingAs($sinAsignacion)->get(route('operaciones.show', $this->operacion))->assertForbidden();

        $this->actingAs($this->auditor)->get($ruta)->assertOk()->assertSee('100.00');
        DB::table('proceso_usuario')->where('proceso_id', $this->procesoOrden->id)->where('user_id', $this->auditor->id)->update(['activo' => false]);
        $this->actingAs($this->auditor)->get($ruta)->assertForbidden();
    }

    public function test_operador_no_consulta_importes_ni_ve_el_presupuesto_en_la_orden(): void
    {
        $this->aprobado();
        $this->actingAs($this->pedro)->get(route('operaciones.presupuesto.show', $this->operacion))->assertForbidden();
        $this->actingAs($this->pedro)->get(route('operaciones.show', $this->operacion))->assertOk()
            ->assertDontSee('Abrir el presupuesto')->assertDontSee('800.00')->assertDontSee('XTS');
        $this->crear($this->pedro)->assertForbidden();
        $this->partida([], $this->pedro)->assertForbidden();
    }

    public function test_supervisor_de_otra_area_o_sin_proceso_no_consulta_ni_gestiona(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->actingAs($this->otroSupervisor)->get(route('operaciones.presupuesto.show', $this->operacion))->assertForbidden();
        $this->partida([], $this->otroSupervisor)->assertForbidden();

        $this->procesoOrden->usuarios()->updateExistingPivot($this->laura->id, ['activo' => false]);
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertForbidden();
        $this->partida()->assertForbidden();
        $this->assertSame(0, PartidaPresupuesto::query()->count());
    }

    public function test_cuenta_inactiva_no_accede(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $this->laura->forceFill(['activo' => false])->save();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertRedirect(route('login'));
        $this->partida()->assertRedirect(route('login'));
        $this->assertSame(0, PartidaPresupuesto::query()->count());
    }

    public function test_llamadas_directas_a_las_acciones_reautorizan(): void
    {
        try {
            app(CrearPresupuesto::class)->ejecutar($this->pedro, $this->operacion, ['moneda_id' => $this->moneda->id, 'justificacion' => null, 'token_envio' => (string) Str::uuid()]);
            $this->fail('El Operador no debía crear presupuestos.');
        } catch (AuthorizationException) {
        }
        $this->crear()->assertSessionHasNoErrors();
        $this->expectException(AuthorizationException::class);
        app(GuardarPartida::class)->ejecutar($this->otroSupervisor, $this->operacion, $this->vigente()->id, [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Cable', 'cantidad' => '1', 'unidad' => null, 'precio_unitario' => '1',
        ]);
    }

    public function test_orden_terminal_no_admite_gestion_de_presupuesto(): void
    {
        $this->operacion->forceFill(['estado' => EstadoOperacion::Finalizada])->save();
        $this->crear()->assertForbidden();
        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $this->operacion))->assertOk()->assertDontSee('Crear presupuesto</button>', false);
    }

    public function test_orden_ajena_por_url_no_revela_su_presupuesto(): void
    {
        $ajena = Operacion::factory()->en($this->otraArea, $this->otroSupervisor)->estado(EstadoOperacion::Planificada)
            ->create(['fecha_inicio' => '2026-12-01', 'fecha_limite' => '2026-12-31']);
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $this->otroSupervisor->id, 'facultad' => 'gestor', 'area_id' => $this->otraArea->id,
            'operacion_id' => $ajena->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'motivo' => 'Gestión del presupuesto de la orden ajena.',
        ]);
        $this->actingAs($this->otroSupervisor)->post(route('operaciones.presupuesto.store', $ajena), ['moneda_id' => $this->moneda->id, 'token_envio' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();
        $version = Presupuesto::query()->where('operacion_id', $ajena->id)->sole()->versiones()->sole();

        $this->actingAs($this->laura)->get(route('operaciones.presupuesto.show', $ajena))->assertForbidden();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.partidas.store', [$ajena, $version->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Cable', 'cantidad' => '1', 'precio_unitario' => '1',
        ])->assertForbidden();
        // La versión ajena tampoco se alcanza desde la orden propia.
        $this->crear()->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('operaciones.presupuesto.partidas.store', [$this->operacion, $version->id]), [
            'categoria_presupuestaria_id' => $this->materiales->id, 'concepto' => 'Cable', 'cantidad' => '1', 'precio_unitario' => '1',
        ])->assertNotFound();
    }

    public function test_catalogos_solo_los_administra_el_administrador_con_codigos_validos(): void
    {
        $this->actingAs($this->laura)->get(route('catalogos-presupuestarios.index'))->assertForbidden();
        $this->actingAs($this->laura)->post(route('catalogos-presupuestarios.store'), ['tipo' => 'moneda', 'codigo' => 'ABC', 'nombre' => 'Otra'])->assertForbidden();
        $this->actingAs($this->auditor)->patch(route('catalogos-presupuestarios.monedas.estado', $this->moneda), ['activo' => 0])->assertForbidden();

        $this->actingAs($this->admin)->post(route('catalogos-presupuestarios.store'), ['tipo' => 'moneda', 'codigo' => 'AB1', 'nombre' => 'Mal'])->assertSessionHasErrors('codigo');
        $this->actingAs($this->admin)->post(route('catalogos-presupuestarios.store'), ['tipo' => 'moneda', 'codigo' => 'xts', 'nombre' => 'Repetida'])->assertSessionHasErrors('codigo');
        $this->actingAs($this->admin)->get(route('catalogos-presupuestarios.index'))->assertOk()->assertSee(['XTS', 'Materiales', 'Mano de obra']);
        $this->actingAs($this->laura)->get(route('operaciones.index'))->assertDontSee('Monedas y categorías');
        $this->assertSame(3, DB::table('eventos_auditoria')->where('accion', 'catalogo_presupuestario.creado')->count());
    }

    public function test_la_base_impide_modificar_versiones_decididas_y_partidas_no_editables(): void
    {
        $version = $this->aprobado();
        $partida = PartidaPresupuesto::query()->firstOrFail();
        $intentos = [
            fn () => DB::table('versiones_presupuesto')->where('id', $version->id)->update(['total_estimado' => 1]),
            fn () => DB::table('versiones_presupuesto')->where('id', $version->id)->update(['estado' => 'borrador']),
            fn () => DB::table('versiones_presupuesto')->where('id', $version->id)->delete(),
            fn () => DB::table('partidas_presupuesto')->where('id', $partida->id)->update(['precio_unitario' => 1]),
            fn () => DB::table('partidas_presupuesto')->where('id', $partida->id)->delete(),
            fn () => DB::table('partidas_presupuesto')->insert(['version_presupuesto_id' => $version->id, 'categoria_presupuestaria_id' => $this->materiales->id,
                'concepto' => 'Extra', 'cantidad' => 1, 'precio_unitario' => 1, 'importe' => 1, 'orden' => 9, 'created_at' => now(), 'updated_at' => now()]),
        ];
        foreach ($intentos as $i => $intento) {
            try {
                $intento();
                $this->fail("El intento {$i} debía rechazarse.");
            } catch (QueryException) {
            }
        }
        $this->assertSame(['500.00', '300.00'], $this->importes($version));
        $this->assertSame('800.00', (string) $version->fresh()->total_estimado);
    }

    public function test_la_base_rechaza_cantidades_negativas_y_estados_desconocidos(): void
    {
        $this->crear()->assertSessionHasNoErrors();
        $version = $this->vigente();
        foreach ([['cantidad' => -1], ['cantidad' => 0], ['precio_unitario' => -1], ['importe' => -1]] as $cambio) {
            try {
                DB::table('partidas_presupuesto')->insert($cambio + ['version_presupuesto_id' => $version->id, 'categoria_presupuestaria_id' => $this->materiales->id,
                    'concepto' => 'Mal', 'cantidad' => 1, 'precio_unitario' => 1, 'importe' => 1, 'orden' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $this->fail('Debía rechazarse '.json_encode($cambio));
            } catch (QueryException) {
            }
        }
        $this->expectException(QueryException::class);
        DB::table('versiones_presupuesto')->where('id', $version->id)->update(['estado' => 'aprobada_por_admin']);
    }

    public function test_la_reversion_de_la_migracion_se_niega_con_datos(): void
    {
        $migracion = require database_path('migrations/2027_08_01_000001_crear_presupuestos_m101.php');
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse: hay monedas y categorías.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('no se revierte M10.1', $error->getMessage());
        }
        $this->assertSame(1, DB::table('monedas')->count());
    }
}
