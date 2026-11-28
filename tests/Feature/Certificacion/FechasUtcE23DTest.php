<?php

namespace Tests\Feature\Certificacion;

use App\Enums\EstadoOperacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\Area;
use App\Models\IntervencionMantenimiento;
use App\Models\Operacion;
use App\Models\OrdenCorrectiva;
use App\Models\Proceso;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * E2.3D (P4) — instantes escritos por el usuario y zona de la conexión (SQLite :memory:).
 *
 * Las columnas TIMESTAMP de Percona solo admiten instantes desde 1970-01-01 00:00:01 UTC; SQLite guarda texto y acepta
 * cualquiera. Sin límite en la aplicación, un reporte de 1969 daba HTTP 500 (QueryException 1292) en Percona
 * (reproducido en el laboratorio) y se aceptaba en SQLite. Ahora ambos motores responden con un error de validación.
 */
class FechasUtcE23DTest extends TestCase
{
    use ConAutorizacionTecnica, ContextoCatalogo, RefreshDatabase;

    private User $laura;

    private User $pedro;

    private Area $area;

    private Proceso $elec;

    private Activo $ups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $this->ups = $this->activo($this->elec, $this->tipo([$this->elec]), ['codigo' => 'UPS-01', 'nombre' => 'UPS de sala']);
        $this->laura = User::factory()->rol('supervisor')->create(['area_id' => $this->area->id]);
        $this->pedro = User::factory()->rol('operador')->create(['area_id' => $this->area->id]);
        $this->area->supervisores()->attach($this->laura->id);
        foreach ([$this->laura, $this->pedro] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
    }

    private function reportar(string $fechaReporte)
    {
        return $this->actingAs($this->laura)->post(route('correctivos.store'), [
            'titulo' => 'UPS sin respaldo', 'falla_reportada' => 'La UPS no conmuta a baterías durante los cortes de energía.',
            'fecha_reporte' => $fechaReporte, 'proceso_id' => $this->elec->id, 'subarea_id' => '', 'activo_id' => $this->ups->id,
            'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta',
            'fecha_inicio' => '2027-03-01', 'fecha_limite' => '2027-03-03', 'token_envio' => (string) Str::uuid(),
        ]);
    }

    public function test_la_conexion_mysql_trabaja_en_utc_sin_depender_de_la_zona_del_servidor(): void
    {
        // Laravel ejecuta «SET time_zone = '+00:00'» al conectar (MySqlConnector::configureTimezone). tests/TestCase.php
        // deja configurada solo la conexión SQLite, así que se lee la definición del archivo de configuración.
        $mysql = (require config_path('database.php'))['connections']['mysql'];
        $this->assertSame('+00:00', $mysql['timezone']);
        $this->assertSame('utf8mb4_unicode_ci', $mysql['collation']);
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function test_reporte_anterior_al_rango_de_timestamp_se_rechaza_con_validacion_y_sin_escrituras(): void
    {
        foreach (['1965-03-01T07:00', '1969-12-31T18:00'] as $valor) {
            $this->reportar($valor)->assertSessionHasErrors(['fecha_reporte' => 'La fecha indicada está fuera del rango temporal admitido para este registro.']);
        }
        $this->assertSame(0, OrdenCorrectiva::query()->count());
        $this->assertSame(0, Operacion::query()->count());

        // Primer minuto admitido: 1969-12-31 18:01 local = 1970-01-01 00:01 UTC.
        $this->reportar('1969-12-31T18:01')->assertSessionHasNoErrors();
        $this->assertSame('1970-01-01 00:01:00', OrdenCorrectiva::query()->sole()->getRawOriginal('fecha_reporte'));
    }

    public function test_reporte_local_cerca_de_medianoche_se_guarda_en_utc_y_se_presenta_en_la_zona_local(): void
    {
        $this->reportar('2026-12-31T23:30')->assertSessionHasNoErrors();
        $orden = OrdenCorrectiva::query()->sole();
        // Cruza medianoche y año en UTC; la presentación vuelve al día civil local.
        $this->assertSame('2027-01-01 05:30:00', $orden->getRawOriginal('fecha_reporte'));
        $this->assertSame('31/12/2026 23:30', $orden->fecha_reporte->timezone(Operacion::ZONA)->format('d/m/Y H:i'));
        $this->assertStringContainsString('31/12/2026 23:30', Operacion::query()->sole()->objetivo);
    }

    public function test_bisiesto_valido_se_admite_y_dia_inexistente_se_rechaza_antes_de_llegar_a_la_base(): void
    {
        $this->reportar('2027-02-29T10:00')->assertSessionHasErrors('fecha_reporte');
        $this->assertSame(0, OrdenCorrectiva::query()->count());
        $this->reportar('2024-02-29T10:00')->assertSessionHasNoErrors();
        $this->assertSame('2024-02-29 16:00:00', OrdenCorrectiva::query()->sole()->getRawOriginal('fecha_reporte'));
    }

    public function test_inicio_real_anterior_al_rango_de_timestamp_se_rechaza_con_validacion(): void
    {
        $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id]);
        Actividad::factory()->en($orden, $this->pedro)->create();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $datos = ['tipo' => 'inspeccion', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id, 'activo_id' => $this->ups->id,
            'inicio_real' => '1969-12-31T18:00', 'fin_real' => '2027-03-01T08:30', 'indisponibilidad_minutos' => '0',
            'diagnostico' => 'Inspección general del equipo sin hallazgos.', 'trabajo_realizado' => 'Revisión visual y prueba de conmutación.'];

        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $datos)
            ->assertSessionHasErrors(['inicio_real' => 'La fecha indicada está fuera del rango temporal admitido para este registro.']);
        $this->assertSame(0, IntervencionMantenimiento::query()->count());

        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), ['inicio_real' => '2027-03-01T07:45'] + $datos)
            ->assertSessionHasNoErrors();
        $this->assertSame(['2027-03-01 13:45:00', '2027-03-01 14:30:00'], [IntervencionMantenimiento::query()->sole()->getRawOriginal('inicio_real'),
            IntervencionMantenimiento::query()->sole()->getRawOriginal('fin_real')]);
    }
}
