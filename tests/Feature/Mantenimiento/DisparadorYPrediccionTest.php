<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Medicion\ProcesarEfectosLectura;
use App\Enums\PeriodicidadMantenimiento;
use App\Models\AvisoRiesgo;
use App\Models\LecturaMedidor;
use App\Models\Mantenimiento;
use App\Models\Medidor;
use App\Support\Mantenimientos\PrediccionLecturas;
use App\Support\Zona;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Contabilidad\EscenarioCostos;
use Tests\TestCase;

/** Plan v4, bloques 7 y 8: disparadores por días, uso o lo que ocurra primero, y predicción al registrar cada lectura. */
class DisparadorYPrediccionTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    private Medidor $horometro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
        $variable = DB::table('variables_medicion')->insertGetId(['codigo' => 'HORAS', 'nombre' => 'Horas de uso', 'unidad' => 'h',
            'tipo' => 'uso_acumulado', 'decimales' => 1, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->horometro = (new Medidor)->forceFill(['activo_id' => $this->activo->id, 'variable_medicion_id' => $variable, 'nombre' => 'Horómetro',
            'activo' => true, 'instalado_at' => now()->subDays(60), 'base_valor' => 0, 'base_acumulado' => 0, 'creado_por_id' => $this->supervisor->id]);
        $this->horometro->save();
    }

    private function lectura(Medidor $medidor, int $dia, float $valor, ?float $equivalente = null, bool $procesar = true): LecturaMedidor
    {
        $l = (new LecturaMedidor)->forceFill(['medidor_id' => $medidor->id, 'activo_id' => $medidor->activo_id, 'valor' => $valor,
            'valor_equivalente' => $equivalente ?? $valor, 'medido_at' => now()->addDays($dia), 'registrado_at' => now(), 'registrado_por_id' => $this->juan->id,
            'origen' => 'manual', 'estado' => 'valida']);
        $l->save();
        if ($procesar) {
            app(ProcesarEfectosLectura::class)->ejecutar($l->id);
        }

        return $l;
    }

    public function test_dias_especificos_de_la_semana(): void
    {
        // 2 de marzo de 2026 es lunes: lunes y jueves.
        $fechas = PeriodicidadMantenimiento::DiasSemana->fechas(CarbonImmutable::create(2026, 3, 2), CarbonImmutable::create(2026, 3, 15), 10, [1, 4]);
        $this->assertSame(['2026-03-02', '2026-03-05', '2026-03-09', '2026-03-12'], array_map(fn ($f) => $f->toDateString(), $fechas));
        $this->assertSame([], PeriodicidadMantenimiento::Pendiente->fechas(CarbonImmutable::create(2026, 3, 2), CarbonImmutable::create(2026, 12, 31)));

        $this->actingAs($this->supervisor)->get(route('mantenimientos.create', ['tipo' => 'preventivo']))->assertOk()
            ->assertSee('¿Qué dispara el mantenimiento?')->assertSee('Días específicos de la semana')->assertSee('Horómetro (h)');
        $this->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo', 'nombre' => 'Limpieza de cisterna',
            'periodicidad' => 'dias_semana', 'fecha_programada' => '2026-03-02', 'disparador' => 'tiempo'])->assertSessionHasErrors('dias_semana');
        $this->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo', 'nombre' => 'Limpieza de cisterna',
            'periodicidad' => 'dias_semana', 'dias_semana' => ['4', '1'], 'fecha_programada' => '2026-03-02', 'disparador' => 'tiempo',
            'periodo_texto' => 'Dos veces por semana'])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->assertSame(['dias_semana', '1,4', 'Dos veces por semana'], [$m->periodicidad->value, $m->dias_semana, $m->periodo_texto]);
        $this->get(route('mantenimientos.show', $m))->assertOk()->assertSee('05/03/2026')->assertSee('09/03/2026');
    }

    public function test_disparador_por_uso_valida_el_medidor_y_toma_el_uso_actual(): void
    {
        $this->lectura($this->horometro, -10, 100);
        $base = ['activo_id' => $this->activo->id, 'tipo' => 'preventivo', 'nombre' => 'Servicio del montacargas', 'periodicidad' => 'bimestral',
            'fecha_programada' => '2026-03-02', 'disparador' => 'tiempo_o_uso'];
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), $base)->assertSessionHasErrors(['medidor_id', 'intervalo_uso']);
        $ajeno = (new Medidor)->forceFill(['activo_id' => $this->activoAjeno->id, 'variable_medicion_id' => $this->horometro->variable_medicion_id,
            'nombre' => 'Horómetro ajeno', 'activo' => true, 'instalado_at' => now(), 'base_valor' => 0, 'base_acumulado' => 0, 'creado_por_id' => $this->supervisor->id]);
        $ajeno->save();
        $this->post(route('mantenimientos.store'), $base + ['medidor_id' => $ajeno->id, 'intervalo_uso' => '250'])->assertSessionHasErrors('medidor_id');
        $this->post(route('mantenimientos.store'), $base + ['medidor_id' => $this->horometro->id, 'intervalo_uso' => '250'])->assertSessionHasNoErrors();
        $m = Mantenimiento::query()->latest('id')->firstOrFail();
        $this->assertSame(['tiempo_o_uso', $this->horometro->id, '250.000', '100.000'], [$m->disparador->value, $m->medidor_id, $m->intervalo_uso, $m->uso_referencia]);
    }

    public function test_cada_lectura_reevalua_el_limite_de_uso_y_abre_el_aviso(): void
    {
        $this->lectura($this->horometro, -30, 100);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Servicio cada 250 h', 'fecha_programada' => '2026-03-02', 'disparador' => 'uso', 'medidor_id' => $this->horometro->id, 'intervalo_uso' => '250'])
            ->assertSessionHasNoErrors();
        foreach ([-20 => 150, -10 => 200, 0 => 250] as $dia => $valor) {
            $this->lectura($this->horometro, $dia, $valor);
        }
        $aviso = AvisoRiesgo::query()->sole();
        $this->assertSame(['uso', AvisoRiesgo::ABIERTO, now(Zona::ZONA)->addDays(20)->toDateString()], [$aviso->umbral, $aviso->estado, $aviso->fecha_estimada->toDateString()]);
        $this->assertEqualsWithDelta(350.0, (float) $aviso->valor_umbral, 0.001);
        $this->actingAs($this->supervisor)->get(route('avisos-riesgo.index'))->assertOk()->assertSee('Límite de uso del plan')->assertSee('Servicio cada 250 h');
    }

    public function test_la_regresion_usa_el_uso_equivalente_tras_sustituir_el_medidor(): void
    {
        // El medidor nuevo marca 10, 60, 110, 160 (el anterior terminó en 1000): el uso continuo es 1010 … 1160.
        foreach ([-30 => [10, 1010], -20 => [60, 1060], -10 => [110, 1110], 0 => [160, 1160]] as $dia => [$valor, $equivalente]) {
            $this->lectura($this->horometro, $dia, $valor, $equivalente, false);
        }
        $r = app(PrediccionLecturas::class)->evaluar($this->horometro->fresh(), 180, 1260.0);
        $this->assertSame('riesgo', $r['estado']);
        $this->assertEqualsWithDelta(20.0, $r['dias_hasta'], 0.01); // 5 por día desde 1160 hasta 1260
    }

    public function test_si_python_falla_la_lectura_se_conserva(): void
    {
        config(['prediccion.python' => 'C:\\no-existe\\python.exe']);
        $this->lectura($this->horometro, -30, 100);
        $this->actingAs($this->supervisor)->post(route('mantenimientos.store'), ['activo_id' => $this->activo->id, 'tipo' => 'preventivo',
            'nombre' => 'Servicio cada 250 h', 'fecha_programada' => '2026-03-02', 'disparador' => 'uso', 'medidor_id' => $this->horometro->id, 'intervalo_uso' => '250'])
            ->assertSessionHasNoErrors();
        $l = $this->lectura($this->horometro, 0, 250);
        $this->assertNotNull($l->fresh()->efectos_at);
        $this->assertSame(0, AvisoRiesgo::query()->count());
        $this->assertSame('servicio_no_disponible', app(PrediccionLecturas::class)->evaluar($this->horometro, 180, 350.0)['estado']);
    }
}
