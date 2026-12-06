<?php

namespace Tests\Feature\Aceptacion;

use App\Actions\Mantenimientos\GestionAvisosRiesgo;
use App\Models\Area;
use App\Models\InfraestructuraCritica;
use App\Models\LecturaMedidor;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\Medidor;
use App\Models\Moneda;
use App\Models\Operacion;
use App\Models\PresupuestoAnual;
use App\Models\SolicitudMaterial;
use App\Models\TareaTrabajo;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Activos\ContextoActivos;
use Tests\TestCase;

/**
 * Escenario de aceptación de la versión reducida (docs/SIGO_VERSION_REDUCIDA.md §9): falla de un UPS en el centro de
 * datos, de punta a punta. La compra completa (pasos 7–9: recepción parcial, defectuosos y pago separado) se verifica
 * en AdquisicionesEtapa2Test; aquí la existencia entra por la recepción.
 */
class FallaUpsTest extends TestCase
{
    use ContextoActivos, RefreshDatabase;

    private const LISTA = ['tareas', 'evidencias', 'materiales', 'equipo'];

    public function test_falla_de_un_ups_de_punta_a_punta(): void
    {
        $this->withoutVite();
        Storage::fake('privado');
        $this->travelTo(CarbonImmutable::create(2026, 3, 2, 9, 0, 0, Operacion::ZONA));
        $admin = User::factory()->administrador()->create();
        $area = Area::factory()->create();
        $proceso = $this->proceso(['area_id' => $area->id]);
        $supervisor = User::factory()->rol('supervisor')->create(['area_id' => $area->id]);
        $financiero = User::factory()->rol('supervisor')->create();
        $financiero->forceFill(['supervisor_financiero' => true])->save();

        // 1. El Administrador registra el centro de datos y designa al Supervisor.
        $dc = new InfraestructuraCritica;
        $dc->forceFill(['codigo' => 'DC-1', 'nombre' => 'Centro de datos', 'area_id' => $area->id, 'criticidad' => 'alta', 'estado' => 'operativa',
            'creado_por_id' => $admin->id])->save();
        $this->actingAs($admin)->patch(route('organizacion.responsable', $dc), ['supervisor_id' => $supervisor->id])->assertSessionHasNoErrors();
        $this->assertSame($supervisor->id, (int) $dc->fresh()->supervisor_id);
        $operador = User::factory()->rol('operador')->create(['area_id' => $area->id]);
        $this->actingAs($admin)->patch(route('organizacion.base', $operador), ['infraestructura_base_id' => $dc->id])->assertSessionHasNoErrors();
        $operador->refresh();
        $supervisor->refresh();

        // 2. El Supervisor registra el UPS (los demás activos siguen el mismo alta).
        $ups = $this->activo($proceso, $this->tipo([$proceso]), ['codigo' => 'UPS-1', 'nombre' => 'UPS principal', 'infraestructura_id' => $dc->id]);

        // 3. El Supervisor financiero asigna el presupuesto anual.
        $moneda = tap((new Moneda)->forceFill(['codigo' => 'HNL', 'nombre' => 'Lempira', 'activo' => true, 'creado_por_id' => $admin->id]))->save();
        $presupuesto = tap((new PresupuestoAnual)->forceFill(['anio' => 2026, 'moneda_id' => $moneda->id, 'monto_total' => '1000000.00', 'creado_por_id' => $admin->id]))->save();
        $this->actingAs($financiero)->post(route('finanzas.distribuir', $presupuesto), ['infraestructura_id' => $dc->id, 'monto' => '300000'])->assertSessionHasNoErrors();

        // 4. El operador detecta la falla y la reporta desde el QR del activo.
        $this->actingAs($operador)->get(route('activos.show', $ups))->assertOk()->assertSee('data-reportar-falla-activo', false);
        $this->actingAs($operador)->post(route('tickets.store'), ['activo_id' => $ups->id, 'tipo' => 'falla', 'titulo' => 'El UPS no sostiene la carga',
            'descripcion' => 'Al cortar la energía el UPS se apaga a los pocos segundos.', 'token_envio' => (string) Str::uuid()])->assertRedirect();
        $ticket = Ticket::query()->sole();

        // 5. El Supervisor genera el correctivo, define las tareas, asigna operadores y lo aprueba.
        $this->actingAs($supervisor)->post(route('tickets.correctivo', $ticket), ['fecha_programada' => '2026-03-03', 'prioridad' => 'alta',
            'responsable_id' => $operador->id])->assertRedirect();
        $m = Mantenimiento::query()->sole();
        $this->actingAs($supervisor)->post(route('mantenimientos.tareas.store', $m), ['descripcion' => 'Cambiar el banco de baterías',
            'responsable_id' => $operador->id, 'fecha_prevista' => '2026-03-03'])->assertSessionHasNoErrors();
        $tarea = TareaTrabajo::query()->sole();
        $this->actingAs($supervisor)->patch(route('mantenimientos.estado', $m), ['estado' => 'aprobado'])->assertSessionHasNoErrors();

        // 6–8. El operador pide baterías; no hay existencia: se compra y se recibe.
        $this->actingAs($supervisor)->post(route('materiales.store'), ['codigo' => 'BAT-12V', 'nombre' => 'Batería 12 V', 'unidad' => 'unidades',
            'area_id' => $area->id, 'infraestructura_id' => $dc->id, 'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $bateria = Material::query()->sole();
        $this->actingAs($operador)->post(route('solicitudes-material.store', $tarea), ['lineas' => [['material_id' => $bateria->id, 'cantidad' => '4']],
            'token_envio' => (string) Str::uuid()])->assertRedirect();
        $solicitud = SolicitudMaterial::query()->sole();
        $this->actingAs($supervisor)->patch(route('solicitudes-material.decidir', $solicitud), ['autorizadas' => [$solicitud->lineas->first()->id => '4']])->assertSessionHasNoErrors();
        $this->actingAs($supervisor)->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasErrors('entrega');
        $this->actingAs($supervisor)->post(route('materiales.entrada', $bateria), ['cantidad' => '4', 'costo_unitario' => '1500', 'referencia' => 'Compra OC-UPS',
            'token_envio' => (string) Str::uuid()])->assertSessionHasNoErrors();

        // 10. Se entregan las baterías al operador.
        $this->actingAs($supervisor)->post(route('solicitudes-material.entregar', $solicitud))->assertSessionHasNoErrors();
        $this->assertSame('0.000', (string) Cantidades::de($bateria->fresh()->existencia));

        // 11. El operador ejecuta, registra evidencia y materiales consumidos, y envía a revisión.
        $this->actingAs($operador)->patch(route('tareas-trabajo.avance', $tarea), ['estado' => 'completada', 'comentario' => 'Banco reemplazado',
            'evidencia' => UploadedFile::fake()->image('banco.jpg')])->assertSessionHasNoErrors();
        $this->actingAs($operador)->post(route('solicitudes-material.uso', $solicitud), ['consumidas' => [$solicitud->lineas->first()->id => '4']])->assertSessionHasNoErrors();
        $this->actingAs($operador)->patch(route('mantenimientos.estado', $m), ['estado' => 'en_revision'])->assertSessionHasNoErrors();

        // 12. El Supervisor revisa la calidad y cierra el mantenimiento.
        $this->actingAs($supervisor)->post(route('mantenimientos.revision', $m), ['resultado' => 'conforme', 'lista' => self::LISTA,
            'observaciones' => 'Autonomía verificada con carga.'])->assertSessionHasNoErrors();
        $this->assertSame('finalizado', $m->fresh()->estado->value);

        // 13. El ticket queda resuelto y el historial del UPS refleja el consumo (4 × 1 500 = 6 000).
        $this->assertSame('resuelto', $ticket->fresh()->estado->value);
        $consumo = DB::table('movimientos_material')->where('mantenimiento_id', $m->id)->where('tipo', 'consumo')->sum('cantidad');
        $this->assertSame('4.000', (string) Cantidades::de((string) $consumo));
        $this->actingAs($supervisor)->get(route('mantenimientos.show', $m))->assertOk()->assertSee('BAT-12V');

        // 14. Las lecturas del UPS alimentan el análisis predictivo.
        $variable = DB::table('variables_medicion')->insertGetId(['codigo' => 'TEMP-UPS', 'nombre' => 'Temperatura', 'unidad' => '°C', 'tipo' => 'condicion',
            'decimales' => 1, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        $medidor = tap((new Medidor)->forceFill(['activo_id' => $ups->id, 'variable_medicion_id' => $variable, 'nombre' => 'Temperatura del banco',
            'activo' => true, 'instalado_at' => now()->subDays(60), 'umbral_maximo' => 45, 'creado_por_id' => $supervisor->id]))->save();
        foreach ([-30 => 30, -20 => 33, -10 => 36, 0 => 39] as $dia => $valor) {
            (new LecturaMedidor)->forceFill(['medidor_id' => $medidor->id, 'activo_id' => $ups->id, 'valor' => $valor, 'medido_at' => now()->addDays($dia),
                'registrado_at' => now(), 'registrado_por_id' => $operador->id, 'origen' => 'manual', 'estado' => 'valida'])->save();
        }
        $this->assertSame('riesgo', app(GestionAvisosRiesgo::class)->evaluar($medidor)['estado']);
        $this->actingAs($supervisor)->get(route('dashboard'))->assertOk()->assertSee('data-estado-infra="DC-1"', false);
    }
}
