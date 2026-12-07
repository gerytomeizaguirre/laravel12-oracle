<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Mantenimientos\GestionAvisosRiesgo;
use App\Models\Activo;
use App\Models\AvisoRiesgo;
use App\Models\InfraestructuraCritica;
use App\Models\LecturaMedidor;
use App\Models\Mantenimiento;
use App\Models\Medidor;
use App\Models\User;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Organizacion\ContextoInfraestructura;
use Tests\TestCase;

/**
 * Versión reducida, etapa 8: predicción con Python (regresión lineal sobre lecturas) frente a datos conocidos, con su
 * error; aviso de riesgo que el Supervisor programa o descarta. La predicción nunca crea mantenimientos.
 */
class RiesgoPredictivoTest extends TestCase
{
    use ContextoInfraestructura, RefreshDatabase;

    private User $supervisor;

    private User $operador;

    private Activo $activo;

    private int $variableId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 12, 0, 0, 'UTC'));
        $admin = User::factory()->administrador()->create();
        $this->supervisor = User::factory()->rol('supervisor')->create();
        $infra = new InfraestructuraCritica;
        $infra->forceFill(['codigo' => 'DC-1', 'nombre' => 'Centro de datos', 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $admin->id])->save();
        $infra->supervisores()->attach($this->supervisor->id);
        $this->operador = $this->crearOperador($infra);
        $this->activo = $this->crearActivo($infra, null, ['codigo' => 'UPS-1']);
        $this->variableId = DB::table('variables_medicion')->insertGetId(['codigo' => 'TEMP', 'nombre' => 'Temperatura',
            'unidad' => '°C', 'tipo' => 'condicion', 'decimales' => 1, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @param array<int, float> $lecturas días relativos a hoy => valor */
    private function medidor(array $lecturas, ?float $maximo = 80.0): Medidor
    {
        $medidor = (new Medidor)->forceFill(['activo_id' => $this->activo->id, 'variable_medicion_id' => $this->variableId, 'nombre' => 'Temperatura del banco',
            'activo' => true, 'instalado_at' => now()->subDays(100), 'umbral_maximo' => $maximo, 'creado_por_id' => $this->supervisor->id]);
        $medidor->save();
        foreach ($lecturas as $dia => $valor) {
            (new LecturaMedidor)->forceFill(['medidor_id' => $medidor->id, 'activo_id' => $this->activo->id, 'valor' => $valor,
                'medido_at' => now()->addDays($dia), 'registrado_at' => now(), 'registrado_por_id' => $this->operador->id,
                'origen' => 'manual', 'estado' => 'valida'])->save();
        }

        return $medidor;
    }

    public function test_tendencia_exacta_estima_la_fecha_y_el_aviso_no_crea_mantenimientos(): void
    {
        // 0,5 °C por día desde 50: alcanza 80 en 20 días.
        $medidor = $this->medidor([-40 => 50, -30 => 55, -20 => 60, -10 => 65, 0 => 70]);
        $resultado = app(GestionAvisosRiesgo::class)->evaluar($medidor);
        $this->assertSame(['riesgo', 'maximo', 'alta'], [$resultado['estado'], $resultado['umbral'], $resultado['confianza']]);
        $this->assertEqualsWithDelta(20.0, $resultado['dias_hasta'], 0.01);
        $this->assertEqualsWithDelta(0.0, $resultado['error_dias'], 0.01);
        $aviso = AvisoRiesgo::query()->sole();
        $this->assertSame([AvisoRiesgo::ABIERTO, now(Zona::ZONA)->addDays(20)->toDateString()], [$aviso->estado, $aviso->fecha_estimada->toDateString()]);
        $this->assertSame(0, Mantenimiento::query()->count());

        // Reevaluar actualiza el mismo aviso abierto.
        app(GestionAvisosRiesgo::class)->evaluarTodos();
        $this->assertSame(1, AvisoRiesgo::query()->count());

        // Decide el Supervisor: el operador no programa; descartar exige motivo; programar crea un predictivo.
        $this->actingAs($this->supervisor)->get(route('avisos-riesgo.index'))->assertOk()->assertSee($aviso->codigo)->assertSee('Programar mantenimiento predictivo');
        $this->actingAs($this->operador)->post(route('avisos-riesgo.programar', $aviso), ['fecha_programada' => '2026-03-05'])->assertForbidden();
        $this->actingAs($this->supervisor)->post(route('avisos-riesgo.descartar', $aviso), ['motivo' => 'x'])->assertSessionHasErrors('motivo');
        $this->actingAs($this->supervisor)->post(route('avisos-riesgo.programar', $aviso), ['fecha_programada' => '2026-03-05'])->assertRedirect();
        $m = Mantenimiento::query()->sole();
        $this->assertSame(['predictivo', AvisoRiesgo::PROGRAMADO, $m->id], [$m->tipo->value, $aviso->fresh()->estado, (int) $aviso->fresh()->mantenimiento_id]);
    }

    public function test_datos_con_ruido_dentro_del_error_y_sin_riesgo_o_sin_servicio_no_hay_aviso(): void
    {
        // Tendencia real de 0,5 por día con ruido conocido: la fecha estimada cae dentro de su error.
        $medidor = $this->medidor([-50 => 45.6, -40 => 49.5, -30 => 55.3, -20 => 59.2, -10 => 65.4, 0 => 69.6]);
        $r = app(GestionAvisosRiesgo::class)->evaluar($medidor);
        $this->assertSame('riesgo', $r['estado']);
        $this->assertGreaterThan(0.0, $r['error_dias']);
        $this->assertLessThanOrEqual($r['error_dias'] * 3, abs($r['dias_hasta'] - 20.0));
        $this->assertGreaterThan(0.95, $r['r2']);

        // Estable: sin riesgo y sin aviso.
        $estable = $this->medidor([-20 => 60, -10 => 60.2, 0 => 59.9]);
        $this->assertSame('sin_riesgo', app(GestionAvisosRiesgo::class)->evaluar($estable)['estado']);
        $this->assertSame(1, AvisoRiesgo::query()->count());

        // Sin intérprete de Python: el sistema sigue funcionando y no abre avisos.
        config(['prediccion.python' => 'interprete-inexistente-'.uniqid()]);
        $otro = $this->medidor([-40 => 50, -30 => 55, -20 => 60, -10 => 65, 0 => 70]);
        $this->assertSame('servicio_no_disponible', app(GestionAvisosRiesgo::class)->evaluar($otro)['estado']);
        $this->assertSame(1, AvisoRiesgo::query()->count());
    }

    /** Mantenimiento predictivo de la ficha del activo: con 4 correctivos finalizados estima la próxima falla (Python real). */
    public function test_mantenimiento_predictivo_estima_la_proxima_falla_del_activo(): void
    {
        $url = route('prediccion.activo', $this->activo);
        $this->actingAs($this->supervisor)->get($url)->assertOk()->assertSee('data-prediccion="insuficiente"', false);
        foreach (['2025-09-01', '2025-11-01', '2026-01-01', '2026-03-01'] as $i => $fecha) {
            (new \App\Models\Mantenimiento)->forceFill(['codigo' => 'MNT-00000'.($i + 1), 'activo_id' => $this->activo->id, 'tipo' => 'correctivo',
                'nombre' => 'Correctivo '.$i, 'fecha_programada' => $fecha, 'supervisor_id' => $this->supervisor->id, 'creado_por_id' => $this->supervisor->id,
                'estado' => 'finalizado', 'finalizado_at' => $fecha.' 15:00:00'])->save();
        }
        $this->actingAs($this->supervisor)->get($url)->assertOk()->assertSee('data-prediccion="suficiente"', false)->assertSee('Próxima falla estimada');
        $this->actingAs($this->operador)->get($url)->assertOk();
        // Sin intérprete la ficha sigue abriendo con «servicio no disponible».
        config(['prediccion.python' => 'interprete-inexistente-'.uniqid()]);
        $this->actingAs($this->supervisor)->get($url)->assertOk()->assertSee('data-prediccion="servicio_no_disponible"', false);
    }

    /** «Evaluar ahora»: el Supervisor de la infraestructura (o el Administrador) lanza la evaluación sin esperar a las 06:00. */
    public function test_evaluar_ahora_desde_la_pantalla(): void
    {
        $this->medidor([-40 => 50, -30 => 55, -20 => 60, -10 => 65, 0 => 70]);
        $this->actingAs($this->operador)->get(route('avisos-riesgo.index'))->assertOk()->assertDontSee('data-evaluar-riesgo', false);
        $this->actingAs($this->operador)->post(route('avisos-riesgo.evaluar'))->assertForbidden();
        $this->assertSame(0, AvisoRiesgo::query()->count());

        $this->actingAs($this->supervisor)->get(route('avisos-riesgo.index'))->assertOk()->assertSee('data-evaluar-riesgo', false);
        $this->actingAs($this->supervisor)->from(route('avisos-riesgo.index'))->post(route('avisos-riesgo.evaluar'))
            ->assertRedirect(route('avisos-riesgo.index'))->assertSessionHas('status', 'Se evaluó 1 medidor. Los avisos abiertos aparecen en esta lista.');
        $this->assertSame(AvisoRiesgo::ABIERTO, AvisoRiesgo::query()->sole()->estado);

        // Un Supervisor sin infraestructura a cargo no evalúa.
        $this->actingAs(User::factory()->rol('supervisor')->create())->post(route('avisos-riesgo.evaluar'))->assertForbidden();
    }
}
