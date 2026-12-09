<?php

namespace Tests\Feature\Contabilidad;

use App\Actions\Campo\GestionRegistrosTiempo;
use App\Models\RegistroTiempo;
use App\Models\TareaTrabajo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Plan v4, bloque 1: tarifa por hora de cada usuario, congelada en cada tramo de tiempo, y horas declaradas al avanzar. */
class TarifaHoraTest extends TestCase
{
    use EscenarioCostos, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenarioCostos();
    }

    public function test_el_administrador_fija_la_tarifa_y_la_bitacora_registra_el_campo_sin_el_importe(): void
    {
        $this->actingAs($this->admin)->post(route('usuarios.store'), [
            'name' => 'Marta Técnica', 'email' => 'marta@example.test', 'cargo' => 'Técnica', 'tarifa_hora' => '1,250.50',
            'rol' => 'operador', 'activo' => '1',
        ])->assertSessionHasNoErrors();
        $marta = User::query()->where('email', 'marta@example.test')->sole();
        $this->assertSame('1250.50', $marta->tarifa_hora);

        // Editar sin enviar la tarifa no la borra; enviarla la cambia.
        $base = ['name' => $marta->name, 'email' => $marta->email, 'rol' => 'operador', 'activo' => '1'];
        $this->put(route('usuarios.update', $marta), $base + ['cargo' => 'Jefa'])->assertSessionHasNoErrors();
        $this->assertSame('1250.50', $marta->refresh()->tarifa_hora);
        $this->put(route('usuarios.update', $marta), $base + ['tarifa_hora' => '130'])->assertSessionHasNoErrors();
        $this->assertSame('130.00', $marta->refresh()->tarifa_hora);

        $evento = DB::table('eventos_auditoria')->where('accion', 'usuario.actualizado')->where('entidad_id', $marta->id)->latest('id')->first();
        $this->assertContains('tarifa_hora', json_decode($evento->campos, true));
        $this->assertStringNotContainsString('130', (string) $evento->valores);

        $this->get(route('usuarios.index'))->assertOk()->assertSee('Tarifa: Q 130.00/h');
        $this->get(route('usuarios.show', $marta))->assertOk()->assertSee('Q 130.00 por hora');
    }

    public function test_tarifa_no_valida_se_rechaza_y_solo_el_administrador_la_cambia(): void
    {
        $base = ['name' => $this->juan->name, 'email' => $this->juan->email, 'rol' => 'operador', 'activo' => '1'];
        foreach (['-5', 'abc', '12.345', '100000'] as $mala) {
            $this->actingAs($this->admin)->put(route('usuarios.update', $this->juan), $base + ['tarifa_hora' => $mala])->assertSessionHasErrors('tarifa_hora');
        }
        $this->assertSame('120.00', $this->juan->refresh()->tarifa_hora);

        $this->actingAs($this->supervisor)->put(route('usuarios.update', $this->juan), $base + ['tarifa_hora' => '999'])->assertForbidden();
        // Mi perfil no admite la tarifa: el operador no cambia la suya.
        $this->actingAs($this->juan)->patch(route('perfil.update'), ['name' => $this->juan->name, 'email' => $this->juan->email, 'tarifa_hora' => '999']);
        $this->assertSame('120.00', $this->juan->refresh()->tarifa_hora);
    }

    public function test_la_tarifa_se_congela_en_el_cronometro_y_en_las_horas_declaradas(): void
    {
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Limpiar filtros',
            'responsable_id' => $this->juan->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();

        $cronometro = app(GestionRegistrosTiempo::class)->iniciar($this->juan, ['token_envio' => (string) Str::uuid(), 'tarea_trabajo_id' => $tarea->id]);
        $this->assertSame('120.00', $cronometro->tarifa_hora);
        $this->travel(90)->minutes();
        app(GestionRegistrosTiempo::class)->pausar($this->juan, $cronometro, null);

        // Horas declaradas al registrar el avance (sin cronómetro).
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'en_progreso', 'horas' => '2.5'])
            ->assertSessionHasNoErrors();
        $declarado = RegistroTiempo::query()->latest('id')->firstOrFail();
        $this->assertSame(150, $declarado->minutos());
        $this->assertSame('120.00', $declarado->tarifa_hora);
        $this->assertDatabaseHas('eventos_auditoria', ['accion' => 'tiempo.declarado', 'entidad_id' => $declarado->id]);

        // Un aumento posterior no cambia lo ya registrado.
        $this->juan->forceFill(['tarifa_hora' => '200.00'])->save();
        $this->assertSame(['120.00', '120.00'], [$cronometro->refresh()->tarifa_hora, $declarado->refresh()->tarifa_hora]);
    }

    public function test_horas_fuera_de_rango_o_con_cronometro_en_marcha_se_rechazan(): void
    {
        $m = $this->mantenimientoDe($this->activo, $this->supervisor);
        $this->actingAs($this->supervisor)->post(route('tareas-trabajo.store'), ['mantenimiento_id' => $m->id, 'descripcion' => 'Revisar drenaje',
            'responsable_id' => $this->juan->id, 'fecha_prevista' => now()->toDateString()])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->latest('id')->firstOrFail();

        foreach (['0.1', '25', 'x'] as $malo) {
            $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'en_progreso', 'horas' => $malo])
                ->assertSessionHasErrorsIn('avance'.$tarea->id, 'horas');
        }
        app(GestionRegistrosTiempo::class)->iniciar($this->juan, ['token_envio' => (string) Str::uuid(), 'tarea_trabajo_id' => $tarea->id]);
        $this->actingAs($this->juan)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'horas' => '1'])
            ->assertSessionHasErrorsIn('avance'.$tarea->id, 'horas');
        // Todo o nada: el avance tampoco se aplicó.
        $this->assertNotSame('completada', $tarea->refresh()->estado->value);
        $this->assertSame(1, RegistroTiempo::query()->count());
    }
}
