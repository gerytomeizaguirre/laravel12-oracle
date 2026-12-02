<?php

namespace Tests\Feature\Mantenimiento;

use App\Actions\Mantenimiento\ProgramarMantenimiento;
use App\Actions\Medicion\ProcesarEfectosLectura;
use App\Enums\EstadoActividad;
use App\Enums\EstadoCicloMantenimiento;
use App\Enums\EstadoLectura;
use App\Enums\EstadoOcurrencia;
use App\Enums\EstadoOperacion;
use App\Enums\NivelAplicacion;
use App\Models\Actividad;
use App\Models\Activo;
use App\Models\AlertaCondicion;
use App\Models\Area;
use App\Models\CicloMantenimiento;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Models\OcurrenciaMantenimiento;
use App\Models\Operacion;
use App\Models\PlanMantenimiento;
use App\Models\Proceso;
use App\Models\RecepcionOrden;
use App\Models\User;
use App\Models\VariableMedicion;
use App\Queries\Mantenimiento\VigenciaPlan;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Catalogo\ContextoCatalogo;
use Tests\Feature\Operaciones\ConAutorizacionTecnica;
use Tests\TestCase;

/**
 * Fase 4 (D-03/D-08, B-10): medidores, lecturas, programación por uso con ciclos y referencia aprobada.
 * Fechas fijadas con travelTo; SQLite en memoria (no certifica concurrencia de Percona: Fase 6).
 */
class MantenimientoPorUsoTest extends TestCase
{
    use ConAutorizacionTecnica, ContextoCatalogo, RefreshDatabase;

    private User $administrador;

    private User $laura;

    private User $diego;

    private User $pedro;

    private User $ana;

    private User $ajeno;

    private Area $area;

    private Proceso $elec;

    private Activo $tablero;

    private int $plantillaId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::create(2027, 3, 1, 9, 0, 0, Operacion::ZONA));
        $this->administrador = User::factory()->administrador()->create();
        $this->area = Area::factory()->create();
        $this->elec = $this->proceso(['codigo' => 'ELEC', 'nombre' => 'Servicios eléctricos', 'area_id' => $this->area->id]);
        $tipo = $this->tipo([$this->elec]);
        $this->tablero = $this->activo($this->elec, $tipo, ['codigo' => 'GEN-01', 'nombre' => 'Generador']);

        $this->laura = User::factory()->rol('supervisor')->create(['name' => 'Laura Gómez', 'area_id' => $this->area->id]);
        $this->diego = User::factory()->rol('supervisor')->create(['name' => 'Diego Morales', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach([$this->laura->id, $this->diego->id]);
        $this->area->aprobadores()->attach($this->diego->id, ['activo' => true, 'designado_por_id' => $this->administrador->id]);
        $this->pedro = User::factory()->rol('operador')->create(['name' => 'Pedro Ruiz', 'area_id' => $this->area->id]);
        $this->ana = User::factory()->rol('auditor')->create(['name' => 'Ana Auditora']);
        $this->ajeno = User::factory()->rol('supervisor')->create(['name' => 'Supervisor ajeno']);
        foreach ([$this->laura, $this->diego, $this->pedro, $this->ana] as $usuario) {
            $this->elec->usuarios()->attach($usuario, ['activo' => true]);
        }
        $plantilla = $this->plantilla('LUB', ['periodicidad' => 'uso', 'uso_intervalo' => 250, 'uso_unidad' => 'horas_funcionamiento']);
        $this->regla($plantilla, NivelAplicacion::Proceso, $this->elec);
        $this->plantillaId = $plantilla->id;
    }

    private function variable(string $codigo): VariableMedicion
    {
        return VariableMedicion::query()->where('codigo', $codigo)->sole();
    }

    private function medidor(string $variable = 'horas_funcionamiento', array $cambios = []): Medidor
    {
        $this->actingAs($this->laura)->post(route('medidores.store', $this->tablero), $cambios + [
            'variable_medicion_id' => $this->variable($variable)->id, 'nombre' => 'Medidor '.$variable, 'instalado_at' => '2027-01-01T08:00',
        ])->assertSessionHasNoErrors();

        return Medidor::query()->where('variable_medicion_id', $this->variable($variable)->id)->where('activo', true)->sole();
    }

    private function leer(User $actor, Medidor $medidor, string $valor, string $medido, ?string $token = null)
    {
        return $this->actingAs($actor)->post(route('lecturas.store', $medidor), [
            'valor' => $valor, 'medido_at' => $medido, 'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    private function ultima(): LecturaMedidor
    {
        return LecturaMedidor::query()->orderByDesc('id')->firstOrFail();
    }

    private function planUso(Medidor $medidor, array $cambios = []): PlanMantenimiento
    {
        $this->actingAs($this->laura)->post(route('planes.store'), $cambios + [
            'codigo' => 'PM-GEN-USO', 'nombre' => 'Lubricación por horas', 'activo' => '0', 'proceso_id' => $this->elec->id,
            'activo_id' => $this->tablero->id, 'catalogo_actividad_id' => $this->plantillaId, 'responsable_id' => $this->laura->id,
            'periodicidad' => 'uso', 'uso_intervalo' => '250', 'uso_unidad' => 'horas_funcionamiento', 'medidor_id' => $medidor->id,
            'fecha_inicio' => '2027-03-04', 'supervisor_id' => $this->laura->id, 'ejecutor_id' => $this->pedro->id, 'prioridad' => 'alta', 'plazo_dias' => '5',
        ])->assertSessionHasNoErrors();

        return PlanMantenimiento::query()->where('codigo', $cambios['codigo'] ?? 'PM-GEN-USO')->sole();
    }

    /** Plan por uso activo con referencia aprobada sobre la lectura inicial de 1000 h. */
    private function planActivo(array $cambios = []): array
    {
        $medidor = $this->medidor();
        $this->leer($this->laura, $medidor, '1000', '2027-03-01T08:00')->assertSessionHasNoErrors();
        $inicial = $this->ultima();
        $plan = $this->planUso($medidor, $cambios);
        $this->actingAs($this->laura)->post(route('planes.referencia', $plan), ['lectura_id' => $inicial->id])->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->patch(route('planes.activar', $plan))->assertSessionHasNoErrors();

        return [$plan->fresh(), $medidor];
    }

    /** 1000 h (01/03) → 1200 h (10/03) → 1260 h (13/03): hito 1 del ciclo 1 (1000 + 250), con ritmo real coherente. */
    private function llegarAlPrimerHito(Medidor $medidor): void
    {
        $this->avanzar('2027-03-13T09:00');
        $this->leer($this->laura, $medidor, '1200', '2027-03-10T10:00')->assertSessionHasNoErrors();
        $this->leer($this->laura, $medidor, '1260', '2027-03-13T08:00')->assertSessionHasNoErrors();
    }

    private function avanzar(string $local): void
    {
        $this->travelTo(CarbonImmutable::createFromFormat('Y-m-d\TH:i', $local, Operacion::ZONA));
    }

    public function test_lectura_inicial_aprobada_es_requisito_y_nunca_se_presume_cero(): void
    {
        $medidor = $this->medidor();
        $plan = $this->planUso($medidor);
        // Sin referencia aprobada: no se activa (no se presume cero).
        $this->actingAs($this->laura)->patch(route('planes.activar', $plan))->assertSessionHasErrors('estado');
        $this->assertStringContainsString('lectura inicial aprobada', session('errors')->first('estado'));
        $this->assertFalse($plan->fresh()->activo);
        // Sin lecturas válidas no hay referencia que aprobar.
        $this->actingAs($this->laura)->post(route('planes.referencia', $plan), ['lectura_id' => 999])->assertSessionHasErrors('lectura_id');

        $this->leer($this->laura, $medidor, '1000', '2027-03-01T08:00')->assertSessionHasNoErrors();
        $lectura = $this->ultima();
        // El Administrador no aprueba la referencia; tampoco un Supervisor sin el proceso ni el Operador.
        $this->actingAs($this->administrador)->post(route('planes.referencia', $plan), ['lectura_id' => $lectura->id])->assertForbidden();
        $this->actingAs($this->pedro)->post(route('planes.referencia', $plan), ['lectura_id' => $lectura->id])->assertForbidden();
        $this->assertSame(0, CicloMantenimiento::query()->count());

        $this->actingAs($this->laura)->post(route('planes.referencia', $plan), ['lectura_id' => $lectura->id])->assertSessionHasNoErrors();
        $ciclo = CicloMantenimiento::query()->sole();
        $this->assertSame([1, '1000.000', $this->laura->id, $lectura->id, EstadoCicloMantenimiento::Abierto],
            [$ciclo->numero, (string) $ciclo->referencia_equivalente, (int) $ciclo->aprobada_por_id, (int) $ciclo->lectura_referencia_id, $ciclo->estado]);
        // Una segunda aprobación no reemplaza la referencia vigente.
        $this->actingAs($this->laura)->post(route('planes.referencia', $plan), ['lectura_id' => $lectura->id])->assertSessionHasErrors('lectura_id');
        $this->actingAs($this->laura)->patch(route('planes.activar', $plan))->assertSessionHasNoErrors();
        $this->assertTrue($plan->fresh()->activo);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'plan_mantenimiento.referencia_inicial_aprobada')->count());
    }

    public function test_lecturas_coherentes_y_rechazo_de_regresiones_futuras_o_previas_a_la_instalacion(): void
    {
        $medidor = $this->medidor();
        $this->leer($this->laura, $medidor, '1000', '2027-03-01T08:00')->assertSessionHasNoErrors();
        $this->assertSame(EstadoLectura::Valida, $this->ultima()->estado);
        $this->leer($this->laura, $medidor, '999.5', '2027-03-01T08:30')->assertSessionHasErrors('valor');
        $this->leer($this->laura, $medidor, '1001', '2027-03-02T08:00')->assertSessionHasErrors('medido_at');
        $this->leer($this->laura, $medidor, '1001', '2026-12-31T08:00')->assertSessionHasErrors('medido_at');
        $this->leer($this->laura, $medidor, '-5', '2027-03-01T08:30')->assertSessionHasErrors('valor');
        $this->leer($this->laura, $medidor, '1e3', '2027-03-01T08:30')->assertSessionHasErrors('valor');
        // Más horas que el tiempo real transcurrido: queda en revisión, sin efectos.
        $this->leer($this->laura, $medidor, '1005', '2027-03-01T08:59')->assertSessionHasNoErrors();
        $this->assertSame([EstadoLectura::EnRevision, ['ritmo_imposible']], [$this->ultima()->estado, $this->ultima()->motivos_revision]);
        // Reenvío del mismo formulario: no duplica; el mismo token con otro valor se rechaza.
        $token = (string) Str::uuid();
        $this->leer($this->laura, $medidor, '1000.5', '2027-03-01T08:45', $token)->assertSessionHasNoErrors();
        $this->leer($this->laura, $medidor, '1000.5', '2027-03-01T08:45', $token)->assertSessionHasNoErrors();
        $this->leer($this->laura, $medidor, '1000.7', '2027-03-01T08:45', $token)->assertSessionHasErrors('valor');
        $this->assertSame(3, LecturaMedidor::query()->count());
        // Las lecturas son inmutables.
        $this->expectException(\LogicException::class);
        $this->ultima()->forceFill(['valor' => '1'])->save();
    }

    public function test_atraso_exige_revision_independiente_sin_autoaprobacion(): void
    {
        $medidor = $this->medidor();
        $this->leer($this->laura, $medidor, '900', '2027-02-25T08:00')->assertSessionHasNoErrors();
        $lectura = $this->ultima();
        $this->assertSame([EstadoLectura::EnRevision, ['atraso']], [$lectura->estado, $lectura->motivos_revision]);
        $this->assertSame(1, DB::table('notifications')->where('type', 'lectura.revision')->where('notifiable_id', $this->diego->id)->count());

        // Quien la registró no la revisa; tampoco el Operador, el Auditor ni el Administrador.
        $this->actingAs($this->laura)->patch(route('lecturas.revisar', $lectura), ['decision' => 'validar', 'motivo' => 'Verificada en sitio'])->assertSessionHasErrors('decision');
        foreach ([$this->pedro, $this->ana, $this->administrador] as $actor) {
            $this->actingAs($actor)->patch(route('lecturas.revisar', $lectura), ['decision' => 'validar', 'motivo' => 'Verificada en sitio'])->assertForbidden();
        }
        $this->assertSame(EstadoLectura::EnRevision, $lectura->fresh()->estado);
        $this->actingAs($this->diego)->get(route('lecturas.revision'))->assertOk()->assertSee('GEN-01');

        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'validar', 'motivo' => 'Contrastada con la bitácora del turno'])->assertSessionHasNoErrors();
        $lectura->refresh();
        $this->assertSame([EstadoLectura::Valida, $this->diego->id, $this->laura->id], [$lectura->estado, (int) $lectura->revisada_por_id, (int) $lectura->registrado_por_id]);
        $this->assertNotNull($lectura->efectos_at);
        // Se decide una sola vez.
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'rechazar', 'motivo' => 'Otra decisión'])->assertForbidden();
    }

    public function test_el_hito_de_uso_genera_una_sola_orden_y_reintentos_no_duplican(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $this->avanzar('2027-03-13T09:00');
        $this->leer($this->laura, $medidor, '1200', '2027-03-10T10:00')->assertSessionHasNoErrors();
        $this->assertSame(0, Operacion::query()->count(), 'Por debajo del hito no se genera trabajo.');

        $this->leer($this->laura, $medidor, '1260', '2027-03-13T08:00')->assertSessionHasNoErrors();
        $this->assertSame(EstadoLectura::Valida, $this->ultima()->estado);
        $ocurrencia = OcurrenciaMantenimiento::query()->sole();
        $orden = Operacion::query()->sole();
        $this->assertSame(['uso:c1:h1', 'uso', '1250.000', $this->ultima()->id, EstadoOcurrencia::Generada, EstadoOperacion::Borrador, $this->tablero->id],
            [$ocurrencia->clave_hito, $ocurrencia->criterio_alcanzado, (string) $ocurrencia->umbral_uso, (int) $ocurrencia->lectura_medidor_id,
                $ocurrencia->estado, $orden->estado, (int) $orden->activo_id]);

        // El programador, otra lectura del mismo hito o reprocesar efectos no crean otra orden.
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $this->leer($this->laura, $medidor, '1260.5', '2027-03-13T08:50')->assertSessionHasNoErrors();
        app(ProcesarEfectosLectura::class)->ejecutar($this->ultima()->id);
        $this->assertSame([1, 1], [Operacion::query()->count(), OcurrenciaMantenimiento::query()->count()]);

        // Crear la orden no reinicia el ciclo.
        $this->assertSame(1, CicloMantenimiento::query()->where('estado', EstadoCicloMantenimiento::Abierto->value)->sole()->numero);

        // Una lectura que supera dos hitos: el intermedio queda vencido sin orden (nada retroactivo) y se genera el actual.
        $this->avanzar('2027-04-10T09:00');
        $this->leer($this->laura, $medidor, '1800', '2027-04-09T08:00')->assertSessionHasNoErrors();
        $this->assertSame(['uso:c1:h2' => 'vencida', 'uso:c1:h3' => 'generada'],
            OcurrenciaMantenimiento::query()->where('hito', '>', 1)->orderBy('hito')->pluck('estado', 'clave_hito')->map->value->all());
        $this->assertSame(2, Operacion::query()->count());
    }

    public function test_la_recepcion_conforme_renueva_el_ciclo_con_la_lectura_de_la_intervencion(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $this->llegarAlPrimerHito($medidor);
        $orden = Operacion::query()->sole();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();

        $datos = ['tipo' => 'preventiva', 'resultado' => 'resuelta', 'ejecutor_id' => $this->pedro->id, 'inicio_real' => '2027-03-13T08:05',
            'fin_real' => '2027-03-13T08:35', 'diagnostico' => 'Rodamientos con lubricación insuficiente.', 'trabajo_realizado' => 'Engrase completo y cambio de filtro.'];
        // La lectura del medidor es obligatoria en una orden de plan por uso.
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $datos)->assertSessionHasErrors('lectura_valor');
        // Y coherente: un acumulado menor se rechaza sin registrar la intervención.
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $datos + ['lectura_valor' => '1100', 'lectura_medido_at' => '2027-03-13T08:40'])
            ->assertSessionHasErrors('lectura_valor');
        $this->assertSame(0, DB::table('intervenciones_mantenimiento')->count());
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), $datos + ['lectura_valor' => '1260.5', 'lectura_medido_at' => '2027-03-13T08:40'])
            ->assertSessionHasNoErrors();
        $lecturaIntervencion = $this->ultima();
        $this->assertSame(['intervencion', $orden->id], [$lecturaIntervencion->origen->value, (int) $lecturaIntervencion->operacion_id]);
        // Registrar la intervención tampoco reinicia el ciclo: solo la conformidad.
        $this->assertSame(1, CicloMantenimiento::query()->where('estado', 'abierto')->sole()->numero);

        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors(); // D-07 (Fase 6)

        $ciclos = CicloMantenimiento::query()->orderBy('numero')->get();
        $this->assertSame([EstadoCicloMantenimiento::Cerrado, EstadoCicloMantenimiento::Abierto], $ciclos->pluck('estado')->all());
        $this->assertSame(['intervencion', '1260.500', $lecturaIntervencion->id], [$ciclos[1]->origen, (string) $ciclos[1]->referencia_equivalente, (int) $ciclos[1]->lectura_referencia_id]);
        // El siguiente hito se cuenta desde la intervención conforme: 1260,5 + 250 = 1510,5.
        $this->avanzar('2027-03-20T09:00');
        $this->leer($this->laura, $medidor, '1400', '2027-03-20T08:00')->assertSessionHasNoErrors();
        $this->assertSame(1, Operacion::query()->count());
        $this->avanzar('2027-03-25T09:00');
        $this->leer($this->laura, $medidor, '1511', '2027-03-25T08:00')->assertSessionHasNoErrors();
        $this->assertSame(EstadoLectura::Valida, $this->ultima()->estado);
        $this->assertSame('uso:c2:h1', OcurrenciaMantenimiento::query()->orderByDesc('id')->first()->clave_hito);
    }

    public function test_lectura_de_intervencion_en_revision_deja_el_ciclo_pendiente_hasta_validarla(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $this->llegarAlPrimerHito($medidor);
        $orden = Operacion::query()->sole();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        // 30 h más en 40 min: incoherente, queda en revisión.
        $this->actingAs($this->pedro)->post(route('operaciones.intervencion.store', $orden), ['tipo' => 'preventiva', 'resultado' => 'resuelta',
            'ejecutor_id' => $this->pedro->id, 'inicio_real' => '2027-03-13T08:05', 'fin_real' => '2027-03-13T08:35',
            'diagnostico' => 'Rodamientos con lubricación insuficiente.', 'trabajo_realizado' => 'Engrase completo y cambio de filtro.',
            'lectura_valor' => '1290', 'lectura_medido_at' => '2027-03-13T08:40'])->assertSessionHasNoErrors();
        $lectura = $this->ultima();
        $this->assertSame(EstadoLectura::EnRevision, $lectura->estado);
        $orden->actividades()->update(['estado' => EstadoActividad::Completada->value, 'fecha_completada' => now()]);
        $this->actingAs($this->laura)->post(route('operaciones.recepciones.store', $orden), [])->assertSessionHasNoErrors();
        $recepcion = RecepcionOrden::query()->where('operacion_id', $orden->id)->sole();
        $this->actingAs($this->diego)->patch(route('operaciones.recepciones.decidir', [$orden, $recepcion]), ['decision' => 'conforme', 'declara_sin_incidencias' => '1'])->assertSessionHasNoErrors(); // D-07 (Fase 6)

        $vigente = CicloMantenimiento::query()->whereNotNull('abierto_plan_id')->sole();
        $this->assertSame([2, EstadoCicloMantenimiento::PendienteReferencia, null], [$vigente->numero, $vigente->estado, $vigente->referencia_equivalente]);
        $this->assertArrayHasKey('referencia', app(VigenciaPlan::class)->impedimentos($plan->fresh()));
        // Pendiente de referencia: no se genera trabajo por uso.
        $this->avanzar('2027-04-10T09:00');
        $this->leer($this->laura, $medidor, '1800', '2027-04-09T08:00')->assertSessionHasNoErrors();
        $this->assertSame(1, Operacion::query()->count());

        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'validar', 'motivo' => 'Confirmada con el horómetro'])->assertSessionHasNoErrors();
        $vigente->refresh();
        $this->assertSame([EstadoCicloMantenimiento::Abierto, '1290.000'], [$vigente->estado, (string) $vigente->referencia_equivalente]);
        // Ya validada, una lectura posterior evalúa el ciclo 2 (1800 ≥ 1290 + 2·250: hito 1 vencido, hito 2 genera).
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $this->assertSame(['uso:c2:h1' => 'vencida', 'uso:c2:h2' => 'generada'],
            OcurrenciaMantenimiento::query()->where('ciclo_mantenimiento_id', $vigente->id)->orderBy('hito')->pluck('estado', 'clave_hito')->map->value->all());
    }

    public function test_lo_que_ocurra_primero_no_duplica_el_hito_cuando_llega_el_segundo_criterio(): void
    {
        [$plan, $medidor] = $this->planActivo(['periodicidad' => 'tiempo_y_uso', 'combinacion' => 'lo_que_ocurra_primero',
            'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'uso_intervalo' => '300']);
        // Primero vence el tiempo (fecha de inicio dentro de la ventana de anticipación).
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $ocurrencia = OcurrenciaMantenimiento::query()->sole();
        $this->assertSame(['ciclo:c1:h1', 'tiempo', '2027-03-04'], [$ocurrencia->clave_hito, $ocurrencia->criterio_alcanzado, $ocurrencia->fecha_programada->toDateString()]);
        // Después el uso alcanza el mismo hito: no hay segunda orden.
        $this->avanzar('2027-03-20T09:00');
        $this->leer($this->laura, $medidor, '1310', '2027-03-19T08:00')->assertSessionHasNoErrors();
        $this->assertSame(EstadoLectura::Valida, $this->ultima()->estado);
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $this->assertSame([1, 1], [Operacion::query()->count(), OcurrenciaMantenimiento::query()->count()]);
    }

    public function test_independientes_mantiene_la_serie_por_fechas_y_los_hitos_de_uso_por_separado(): void
    {
        [$plan, $medidor] = $this->planActivo(['periodicidad' => 'tiempo_y_uso', 'combinacion' => 'independientes',
            'tiempo_intervalo' => '1', 'tiempo_unidad' => 'meses', 'uso_intervalo' => '250']);
        $this->assertSame('2027-03-04', $plan->proxima_fecha->toDateString());
        app(ProgramarMantenimiento::class)->ejecutar(CarbonImmutable::now(Operacion::ZONA));
        $this->llegarAlPrimerHito($medidor);
        $this->assertEqualsCanonicalizing(['tiempo:2027-03-04', 'uso:c1:h1'], OcurrenciaMantenimiento::query()->pluck('clave_hito')->all());
        $this->assertSame(2, Operacion::query()->count());
    }

    public function test_sustitucion_conserva_la_continuidad_del_uso_y_traslada_el_plan(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $this->avanzar('2027-03-05T09:00');
        // Diego (Supervisor del proceso) registra la sustitución; el Administrador y el Operador no.
        $datos = ['lectura_final' => '1090', 'medido_final_at' => '2027-03-05T08:00', 'lectura_inicial' => '5', 'instalado_at' => '2027-03-05T08:30',
            'nombre_nuevo' => 'Horómetro nuevo', 'motivo' => 'Horómetro averiado sustituido'];
        $this->actingAs($this->administrador)->post(route('medidores.sustituir', $medidor), $datos)->assertForbidden();
        $this->actingAs($this->pedro)->post(route('medidores.sustituir', $medidor), $datos)->assertForbidden();
        $this->actingAs($this->diego)->post(route('medidores.sustituir', $medidor), $datos)->assertSessionHasNoErrors();

        $nuevo = Medidor::query()->where('activo', true)->sole();
        $this->assertSame([$medidor->id, '5.000', '1090.000'], [(int) $nuevo->reemplaza_medidor_id, (string) $nuevo->base_valor, (string) $nuevo->base_acumulado]);
        $this->assertFalse($medidor->fresh()->activo);
        $this->assertSame($nuevo->id, (int) $plan->fresh()->medidor_id);
        $this->assertSame($nuevo->id, (int) CicloMantenimiento::query()->sole()->medidor_id);
        $inicial = LecturaMedidor::query()->where('medidor_id', $nuevo->id)->sole();
        $this->assertSame(['5.000', '1090.000'], [(string) $inicial->valor, (string) $inicial->valor_equivalente]);
        // El medidor retirado no admite lecturas; el nuevo continúa sin reinicio: 165 → 1090 + 160 = 1250 equivalentes (hito 1).
        $this->leer($this->laura, $medidor, '1200', '2027-03-05T08:40')->assertForbidden();
        $this->avanzar('2027-03-12T09:00');
        $this->leer($this->laura, $nuevo, '165', '2027-03-12T08:00')->assertSessionHasNoErrors();
        $this->assertSame('1250.000', (string) $this->ultima()->valor_equivalente);
        $this->assertSame('uso:c1:h1', OcurrenciaMantenimiento::query()->sole()->clave_hito);
    }

    public function test_alertas_de_condicion_deduplicadas_informativas_y_con_decision_humana(): void
    {
        $sensor = $this->medidor('temperatura', ['umbral_maximo' => '80', 'umbral_minimo' => '-5']);
        $estadoTecnico = $this->tablero->fresh()->estado_tecnico;
        $this->leer($this->laura, $sensor, '75.5', '2027-03-01T08:00')->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('alertas_condicion')->count());
        $this->leer($this->laura, $sensor, '85', '2027-03-01T08:10')->assertSessionHasNoErrors();
        $this->leer($this->laura, $sensor, '91', '2027-03-01T08:20')->assertSessionHasNoErrors();
        $alerta = AlertaCondicion::query()->sole();
        $this->assertSame(['sobre_maximo', 'abierta', 2, '80.000'], [$alerta->condicion->value, $alerta->estado->value, $alerta->lecturas_asociadas, (string) $alerta->umbral]);
        // Aviso interno a los Supervisores del proceso, una sola vez; nada externo, sin órdenes, tickets ni cambio de estado técnico.
        $this->assertSame(2, DB::table('notifications')->where('type', 'condicion.alerta')->count());
        $this->assertSame([0, 0], [Operacion::query()->count(), DB::table('tickets')->count()]);
        $this->assertSame($estadoTecnico, $this->tablero->fresh()->estado_tecnico);
        // Bajo el mínimo es otra condición.
        $this->leer($this->laura, $sensor, '-7', '2027-03-01T08:30')->assertSessionHasNoErrors();
        $this->assertSame(2, AlertaCondicion::query()->count());

        // Seguimiento y decisión: el Operador anota; decide el Supervisor del proceso; el Auditor solo consulta.
        $this->actingAs($this->pedro)->post(route('alertas-condicion.anotar', $alerta), ['texto' => 'Ventilador del cuarto apagado'])->assertSessionHasNoErrors();
        $this->actingAs($this->ana)->get(route('alertas-condicion.show', $alerta))->assertOk()->assertSee('Ventilador del cuarto apagado');
        $this->actingAs($this->ana)->patch(route('alertas-condicion.decidir', $alerta), ['decision' => 'descartar', 'motivo' => 'Sin riesgo'])->assertForbidden();
        $this->actingAs($this->pedro)->patch(route('alertas-condicion.decidir', $alerta), ['decision' => 'descartar', 'motivo' => 'Sin riesgo'])->assertForbidden();
        $this->actingAs($this->ajeno)->get(route('alertas-condicion.show', $alerta))->assertForbidden();
        // Vincular una orden de otro activo se rechaza (IDOR).
        $otro = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id]);
        $this->actingAs($this->diego)->patch(route('alertas-condicion.decidir', $alerta), ['decision' => 'orden', 'motivo' => 'Atendida con orden', 'vinculo_id' => $otro->id])
            ->assertSessionHasErrors('vinculo_id');
        $this->actingAs($this->diego)->patch(route('alertas-condicion.decidir', $alerta), ['decision' => 'descartar', 'motivo' => 'Ventilador reparado en sitio'])->assertSessionHasNoErrors();
        $this->assertSame('descartada', $alerta->fresh()->estado->value);
        // Tras la decisión, una nueva lectura fuera de rango abre otra alerta.
        $this->leer($this->laura, $sensor, '95', '2027-03-01T08:40')->assertSessionHasNoErrors();
        $this->assertSame(3, AlertaCondicion::query()->count());
    }

    public function test_lectura_pendiente_no_genera_alerta_hasta_validarse(): void
    {
        $sensor = $this->medidor('temperatura', ['umbral_maximo' => '80']);
        $this->leer($this->laura, $sensor, '99', '2027-02-20T08:00')->assertSessionHasNoErrors();
        $this->assertSame(0, DB::table('alertas_condicion')->count());
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $this->ultima()), ['decision' => 'validar', 'motivo' => 'Registro tardío verificado'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('alertas_condicion')->count());
    }

    public function test_correccion_auditable_y_lecturas_de_referencia_no_corregibles(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $referencia = LecturaMedidor::query()->sole();
        $this->actingAs($this->laura)->post(route('lecturas.corregir', $referencia), ['valor' => '1001', 'medido_at' => '2027-03-01T08:00', 'motivo' => 'Error de digitación'])
            ->assertSessionHasErrors('valor');
        $this->leer($this->pedro, $medidor, '1000.6', '2027-03-01T08:50')->assertForbidden();
        $this->leer($this->laura, $medidor, '1000.6', '2027-03-01T08:50')->assertSessionHasNoErrors();
        $original = $this->ultima();
        $this->assertSame(EstadoLectura::Valida, $original->estado);
        $this->actingAs($this->pedro)->post(route('lecturas.corregir', $original), ['valor' => '1000.4', 'medido_at' => '2027-03-01T08:50', 'motivo' => 'Error'])->assertForbidden();
        $this->actingAs($this->diego)->post(route('lecturas.corregir', $original), ['valor' => '1000.4', 'medido_at' => '2027-03-01T08:50', 'motivo' => 'Dígito mal leído'])->assertSessionHasNoErrors();
        $nueva = $this->ultima();
        $this->assertSame([EstadoLectura::Corregida, '1000.600'], [$original->fresh()->estado, (string) $original->fresh()->valor]);
        // Una lectura válida que no exigía revisión: la corrección se evalúa como cualquier lectura.
        $this->assertSame([$original->id, 'correccion', '1000.400', $this->diego->id, EstadoLectura::Valida, 'Dígito mal leído'],
            [(int) $nueva->corrige_lectura_id, $nueva->origen->value, (string) $nueva->valor, (int) $nueva->registrado_por_id, $nueva->estado, $nueva->motivo_correccion]);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'lectura_medidor.corregida')->count());
    }

    public function test_permisos_de_medidores_lecturas_y_visibilidad(): void
    {
        $horas = $this->variable('horas_funcionamiento');
        $datos = ['variable_medicion_id' => $horas->id, 'nombre' => 'Horómetro', 'instalado_at' => '2027-01-01T08:00'];
        foreach ([$this->pedro, $this->ana, $this->ajeno] as $actor) {
            $this->actingAs($actor)->post(route('medidores.store', $this->tablero), $datos)->assertForbidden();
        }
        $medidor = $this->medidor();
        // Un medidor vigente por variable; los umbrales solo en condición.
        $this->actingAs($this->laura)->post(route('medidores.store', $this->tablero), $datos)->assertSessionHasErrors('variable_medicion_id');
        $this->actingAs($this->laura)->put(route('medidores.update', $medidor), ['nombre' => 'Horómetro', 'umbral_maximo' => '5'])->assertSessionHasErrors('umbral_maximo');

        $this->actingAs($this->ana)->get(route('medicion.show', $this->tablero))->assertOk()->assertDontSee('Registrar lectura');
        $this->actingAs($this->ajeno)->get(route('medicion.show', $this->tablero))->assertForbidden();
        $this->actingAs($this->ajeno)->get(route('medidores.edit', $medidor))->assertForbidden();
        // El Operador sin una orden vigente sobre el activo no registra; tampoco el Administrador ni el Auditor.
        foreach ([$this->pedro, $this->administrador, $this->ana] as $actor) {
            $this->leer($actor, $medidor, '10', '2027-03-01T08:00')->assertForbidden();
        }
        $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id]);
        Actividad::factory()->en($orden, $this->pedro)->create();
        $this->leer($this->pedro, $medidor, '10', '2027-03-01T08:00')->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->get(route('medicion.show', $this->tablero))->assertOk()->assertSee('Medidor horas_funcionamiento');
        $this->actingAs($this->ajeno)->get(route('lecturas.show', $this->ultima()))->assertForbidden();
        // Un plan no admite el medidor de otro activo.
        $otroActivo = $this->activo($this->elec, $this->tablero->tipo, ['codigo' => 'GEN-02', 'nombre' => 'Generador 2']);
        $this->actingAs($this->laura)->post(route('planes.store'), ['codigo' => 'PM-X', 'nombre' => 'X', 'activo' => '0', 'proceso_id' => $this->elec->id,
            'activo_id' => $otroActivo->id, 'catalogo_actividad_id' => $this->plantillaId, 'responsable_id' => $this->laura->id, 'periodicidad' => 'uso',
            'uso_intervalo' => '250', 'uso_unidad' => 'horas_funcionamiento', 'medidor_id' => $medidor->id, 'fecha_inicio' => '2027-03-04'])->assertSessionHasErrors('medidor_id');
    }

    public function test_catalogo_de_variables_solo_administrador_y_unidades_en_uso_inmutables(): void
    {
        $this->actingAs($this->laura)->get(route('variables-medicion.index'))->assertForbidden();
        $this->actingAs($this->administrador)->get(route('variables-medicion.index'))->assertOk()->assertSee('horas_funcionamiento');
        $this->actingAs($this->administrador)->post(route('variables-medicion.store'), ['codigo' => 'caudal', 'nombre' => 'Caudal', 'unidad' => 'm³/h',
            'tipo' => 'condicion', 'decimales' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($this->administrador)->post(route('variables-medicion.store'), ['codigo' => 'caudal', 'nombre' => 'Caudal', 'unidad' => 'l/s',
            'tipo' => 'condicion', 'decimales' => '1'])->assertSessionHasErrors('codigo');

        $this->medidor();
        $horas = $this->variable('horas_funcionamiento');
        $this->actingAs($this->administrador)->put(route('variables-medicion.update', $horas), ['nombre' => 'Horas', 'unidad' => 'min', 'tipo' => 'uso_acumulado', 'decimales' => '1'])
            ->assertSessionHasErrors('unidad');
        $this->actingAs($this->administrador)->put(route('variables-medicion.update', $horas), ['codigo' => 'otro', 'nombre' => 'Horas', 'unidad' => 'h', 'tipo' => 'uso_acumulado', 'decimales' => '1'])
            ->assertSessionHasErrors('codigo');
        $this->assertSame(['horas_funcionamiento', 'h'], [$horas->fresh()->codigo, $horas->fresh()->unidad]);
        // Desactivar: no admite medidores nuevos de esa variable; no hay ruta de eliminación.
        $this->actingAs($this->administrador)->patch(route('variables-medicion.desactivar', $this->variable('kilometraje')))->assertSessionHasNoErrors();
        $this->actingAs($this->laura)->post(route('medidores.store', $this->tablero), ['variable_medicion_id' => $this->variable('kilometraje')->id,
            'nombre' => 'Odómetro', 'instalado_at' => '2027-01-01T08:00'])->assertSessionHasErrors('variable_medicion_id');
        $this->actingAs($this->administrador)->delete('/variables-medicion/'.$horas->id)->assertStatus(405);
    }

    public function test_pantallas_de_medicion_y_uso_se_muestran_con_sus_permisos(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $this->actingAs($this->laura)->get(route('planes.show', $plan))->assertOk()->assertSee('Programación por uso')->assertSee('Lectura inicial');
        $this->actingAs($this->ana)->get(route('planes.show', $plan))->assertOk()->assertDontSee('Aprobar referencia');
        $this->actingAs($this->laura)->get(route('medidores.edit', $medidor))->assertOk()->assertSee('Sustitución o reinicio del medidor');
        $this->actingAs($this->ana)->get(route('medidores.edit', $medidor))->assertOk()->assertDontSee('Registrar sustitución');
        $this->actingAs($this->laura)->get(route('lecturas.create', $medidor))->assertOk();
        $this->actingAs($this->laura)->get(route('lecturas.show', LecturaMedidor::query()->firstOrFail()))->assertOk();
        $this->actingAs($this->diego)->get(route('alertas-condicion.index'))->assertOk()->assertSee('No hay alertas');
        $this->actingAs($this->administrador)->get(route('variables-medicion.create'))->assertOk();
        $this->actingAs($this->administrador)->get(route('variables-medicion.edit', $this->variable('horas_funcionamiento')))->assertOk()->assertSee('está en uso');
        $this->actingAs($this->laura)->get(route('activos.show', $this->tablero))->assertOk()->assertSee('Medidores y lecturas');
        // El menú lateral exacto de la demostración no incluye estas pantallas: siguen disponibles con sus permisos.
        $this->actingAs($this->diego)->get(route('lecturas.revision'))->assertOk()->assertSee('Lecturas por revisar');
        $this->actingAs($this->diego)->get(route('alertas-condicion.index'))->assertOk();

        $this->llegarAlPrimerHito($medidor);
        $orden = Operacion::query()->sole();
        $this->autorizarAlcanceVigente($orden);
        $orden->forceFill(['estado' => EstadoOperacion::EnEjecucion])->save();
        $this->actingAs($this->pedro)->get(route('operaciones.intervencion.create', $orden))->assertOk()->assertSee('lectura_valor', false);
    }

    public function test_la_reversion_de_la_migracion_se_niega_con_historial_de_medicion(): void
    {
        $this->medidor();
        $migracion = require database_path('migrations/2027_12_01_000001_crear_medicion_y_uso_d03_d08.php');
        try {
            $migracion->down();
            $this->fail('La reversión debía negarse.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('medidores', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('ocurrencias_mantenimiento', 'clave_hito'));
        $this->assertSame(1, Medidor::query()->count());
    }

    /** Lectura registrada por Laura con más de 72 h de atraso: nace pendiente de revisión independiente. */
    private function lecturaAtrasada(Medidor $medidor, ?User $autor = null): LecturaMedidor
    {
        $this->leer($autor ?? $this->laura, $medidor, '900', '2027-02-25T08:00')->assertSessionHasNoErrors();
        $lectura = $this->ultima();
        $this->assertSame([EstadoLectura::EnRevision, ['atraso']], [$lectura->estado, $lectura->motivos_revision]);

        return $lectura;
    }

    private function correccion(User $actor, LecturaMedidor $lectura, string $medido = '2027-03-01T08:30')
    {
        return $this->actingAs($actor)->post(route('lecturas.corregir', $lectura), ['valor' => '905', 'medido_at' => $medido, 'motivo' => 'Valor transcrito con error']);
    }

    public function test_cr1_una_lectura_pendiente_no_se_corrige_para_retirarla_de_la_bandeja(): void
    {
        $lectura = $this->lecturaAtrasada($this->medidor());
        // Ni su autora ni otro Supervisor la corrigen directamente: primero se revisa.
        $this->correccion($this->laura, $lectura)->assertForbidden();
        $this->correccion($this->diego, $lectura)->assertForbidden();
        $this->actingAs($this->laura)->get(route('lecturas.show', $lectura))->assertOk()->assertDontSee('Registrar corrección')->assertSee('Pendiente de revisión independiente');
        $this->assertSame([1, EstadoLectura::EnRevision], [LecturaMedidor::query()->count(), $lectura->fresh()->estado]);
        $this->actingAs($this->diego)->get(route('lecturas.revision'))->assertOk()->assertSee('GEN-01');
    }

    public function test_cr1_devolucion_conserva_la_original_y_la_correccion_hereda_la_revision(): void
    {
        $medidor = $this->medidor();
        $lectura = $this->lecturaAtrasada($medidor);
        $this->actingAs($this->laura)->patch(route('lecturas.revisar', $lectura), ['decision' => 'devolver', 'motivo' => 'Valor dudoso'])->assertSessionHasErrors('decision');
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'devolver', 'motivo' => 'El valor no coincide con la bitácora'])->assertSessionHasNoErrors();
        $lectura->refresh();
        $this->assertSame([EstadoLectura::Devuelta, $this->diego->id, 'El valor no coincide con la bitácora'], [$lectura->estado, (int) $lectura->revisada_por_id, $lectura->motivo_decision]);
        $this->assertNull($lectura->efectos_at);
        $this->assertSame(1, DB::table('notifications')->where('type', 'lectura.devuelta')->where('notifiable_id', $this->laura->id)->count());
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'lectura_medidor.devuelta')->count());
        // Se decide una vez; una devuelta no es referencia válida ni la corrigen terceros sin facultad.
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'validar', 'motivo' => 'Cambio de opinión'])->assertForbidden();
        $plan = $this->planUso($medidor);
        $this->actingAs($this->laura)->post(route('planes.referencia', $plan), ['lectura_id' => $lectura->id])->assertSessionHasErrors('lectura_id');
        foreach ([$this->pedro, $this->ana, $this->administrador, $this->ajeno] as $actor) {
            $this->correccion($actor, $lectura)->assertForbidden();
        }

        // La autora registra la corrección con fecha dentro del plazo: la obligación de revisión se conserva.
        $this->correccion($this->laura, $lectura)->assertSessionHasNoErrors();
        $nueva = $this->ultima();
        $this->assertSame([EstadoLectura::EnRevision, ['revision_heredada', 'atraso'], $lectura->id, 'Valor transcrito con error'],
            [$nueva->estado, $nueva->motivos_revision, (int) $nueva->corrige_lectura_id, $nueva->motivo_correccion]);
        $lectura->refresh();
        $this->assertSame([EstadoLectura::Corregida, $this->diego->id, 'El valor no coincide con la bitácora', '900.000'],
            [$lectura->estado, (int) $lectura->revisada_por_id, $lectura->motivo_decision, (string) $lectura->valor]);
        // Reintento: sin duplicados.
        $this->correccion($this->laura, $lectura)->assertForbidden();
        $this->assertSame(2, LecturaMedidor::query()->count());
        // La original sigue en el historial y la corrección la revisa otro Supervisor, no su autora.
        $this->actingAs($this->ana)->get(route('lecturas.show', $lectura))->assertOk()->assertSee('Corregida (sustituida)')->assertSee('El valor no coincide con la bitácora')->assertSee('Lectura corregida');
        $this->actingAs($this->laura)->patch(route('lecturas.revisar', $nueva), ['decision' => 'validar', 'motivo' => 'Verificada'])->assertSessionHasErrors('decision');
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $nueva), ['decision' => 'validar', 'motivo' => 'Contrastada con la bitácora'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoLectura::Valida, $nueva->fresh()->estado);
        $this->assertSame(1, DB::table('eventos_auditoria')->where('accion', 'lectura_medidor.corregida')->count());
    }

    public function test_cr1_el_autor_de_la_original_no_aprueba_la_correccion_de_otro(): void
    {
        $marcos = User::factory()->rol('supervisor')->create(['name' => 'Marcos Paz', 'area_id' => $this->area->id]);
        $this->area->supervisores()->attach($marcos->id);
        $this->elec->usuarios()->attach($marcos, ['activo' => true]);
        $lectura = $this->lecturaAtrasada($this->medidor());
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'devolver', 'motivo' => 'Revisar el valor'])->assertSessionHasNoErrors();
        // Corrige el revisor (Supervisor del proceso): ni él ni la autora original pueden validar la corrección.
        $this->correccion($this->diego, $lectura)->assertSessionHasNoErrors();
        $nueva = $this->ultima();
        $this->assertSame(EstadoLectura::EnRevision, $nueva->estado);
        $this->actingAs($this->laura)->patch(route('lecturas.revisar', $nueva), ['decision' => 'validar', 'motivo' => 'Verificada'])->assertSessionHasErrors('decision');
        $this->assertFalse($this->laura->can('revisar', $nueva->fresh()));
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $nueva), ['decision' => 'validar', 'motivo' => 'Verificada'])->assertSessionHasErrors('decision');
        $this->actingAs($marcos)->patch(route('lecturas.revisar', $nueva), ['decision' => 'validar', 'motivo' => 'Revisión independiente'])->assertSessionHasNoErrors();
        $this->assertSame(EstadoLectura::Valida, $nueva->fresh()->estado);
    }

    public function test_cr1_la_correccion_de_una_lectura_validada_tras_revision_conserva_la_obligacion(): void
    {
        $lectura = $this->lecturaAtrasada($this->medidor());
        $this->actingAs($this->diego)->patch(route('lecturas.revisar', $lectura), ['decision' => 'validar', 'motivo' => 'Verificada en sitio'])->assertSessionHasNoErrors();
        $this->correccion($this->laura, $lectura->fresh())->assertSessionHasNoErrors();
        $nueva = $this->ultima();
        $this->assertSame([EstadoLectura::EnRevision, ['revision_heredada', 'atraso']], [$nueva->estado, $nueva->motivos_revision]);
        // La original conserva su validación independiente.
        $this->assertSame([EstadoLectura::Corregida, $this->diego->id, 'Verificada en sitio'],
            [$lectura->fresh()->estado, (int) $lectura->fresh()->revisada_por_id, $lectura->fresh()->motivo_decision]);
    }

    public function test_cr1_el_operador_autor_corrige_su_lectura_devuelta_y_sigue_en_revision(): void
    {
        $medidor = $this->medidor();
        $orden = Operacion::factory()->en($this->area, $this->laura)->create(['proceso_id' => $this->elec->id, 'activo_id' => $this->tablero->id]);
        Actividad::factory()->en($orden, $this->pedro)->create();
        $lectura = $this->lecturaAtrasada($medidor, $this->pedro);
        $this->correccion($this->pedro, $lectura)->assertForbidden();
        $this->actingAs($this->laura)->patch(route('lecturas.revisar', $lectura), ['decision' => 'devolver', 'motivo' => 'Confirma el horómetro'])->assertSessionHasNoErrors();
        $this->correccion($this->pedro, $lectura)->assertSessionHasNoErrors();
        $nueva = $this->ultima();
        $this->assertSame([EstadoLectura::EnRevision, $this->pedro->id], [$nueva->estado, (int) $nueva->registrado_por_id]);
        $this->assertNull($nueva->efectos_at);
    }

    /**
     * Fase 6, integración de B-01 (D-02): el Auditor consulta medición y mantenimiento solo de procesos con asignación
     * explícita vigente. La inactivación del proceso conserva el acceso histórico; la revocación lo retira de inmediato.
     */
    public function test_b01_auditor_consulta_medicion_y_mantenimiento_solo_con_asignacion_vigente(): void
    {
        [$plan, $medidor] = $this->planActivo();
        $lectura = $this->ultima();
        $sensor = $this->medidor('temperatura', ['umbral_maximo' => '80']);
        $this->leer($this->laura, $sensor, '91', '2027-03-01T08:20')->assertSessionHasNoErrors();
        $alerta = AlertaCondicion::query()->sole();
        $rutas = [
            route('activos.show', $this->tablero), route('medicion.show', $this->tablero), route('medidores.edit', $medidor),
            route('lecturas.show', $lectura), route('alertas-condicion.show', $alerta), route('planes.show', $plan),
        ];

        // Sin asignación: cada ruta directa se deniega y los listados no muestran el expediente.
        $sinAsignacion = User::factory()->rol('auditor')->create();
        foreach ($rutas as $ruta) {
            $this->actingAs($sinAsignacion)->get($ruta)->assertForbidden();
        }
        $this->actingAs($sinAsignacion)->get(route('alertas-condicion.index'))->assertOk()->assertDontSee('GEN-01');
        $this->actingAs($sinAsignacion)->get(route('planes.index'))->assertOk()->assertDontSee('PM-GEN-USO');
        // Asignado a otro proceso: tampoco.
        $otroProceso = $this->proceso(['codigo' => 'HID', 'area_id' => $this->area->id]);
        $otroProceso->usuarios()->attach($sinAsignacion, ['activo' => true]);
        $this->actingAs($sinAsignacion)->get(route('lecturas.show', $lectura))->assertForbidden();
        $this->actingAs($sinAsignacion)->get(route('planes.show', $plan))->assertForbidden();

        // Con asignación vigente: consulta, incluido el historial del plan, sin facultades de escritura.
        foreach ($rutas as $ruta) {
            $this->actingAs($this->ana)->get($ruta)->assertOk();
        }
        $this->actingAs($this->ana)->get(route('alertas-condicion.index'))->assertOk()->assertSee('GEN-01');
        $this->actingAs($this->ana)->post(route('lecturas.store', $medidor), ['valor' => '1100', 'medido_at' => '2027-03-01T08:50', 'token_envio' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->ana)->patch(route('alertas-condicion.decidir', $alerta), ['decision' => 'descartar', 'motivo' => 'Sin riesgo'])->assertForbidden();
        $this->actingAs($this->ana)->patch(route('planes.desactivar', $plan))->assertForbidden();

        // Proceso inactivo con la asignación activa: el acceso histórico se conserva.
        $this->elec->forceFill(['activo' => false])->save();
        foreach ($rutas as $ruta) {
            $this->actingAs($this->ana)->get($ruta)->assertOk();
        }

        // Revocación: el acceso desaparece en la siguiente solicitud.
        DB::table('proceso_usuario')->where('proceso_id', $this->elec->id)->where('user_id', $this->ana->id)->update(['activo' => false]);
        foreach ($rutas as $ruta) {
            $this->actingAs($this->ana)->get($ruta)->assertForbidden();
        }
        $this->actingAs($this->ana)->get(route('alertas-condicion.index'))->assertOk()->assertDontSee('GEN-01');
    }
}
