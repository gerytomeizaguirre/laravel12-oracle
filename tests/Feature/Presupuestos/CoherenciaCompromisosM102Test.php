<?php

namespace Tests\Feature\Presupuestos;

use App\Models\CompromisoPresupuestario;
use App\Models\MovimientoCompromiso;
use App\Models\Operacion;
use App\Models\VersionPresupuesto;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * M10.2 / E2.3D (P6): comparaciones exactas, pertenencia de cada compromiso a su orden, presupuesto y versión autorizada,
 * historial económico encadenado e idempotencia. En SQLite (BINARY) las comparaciones ya eran exactas; la migración de
 * M10.2 aplica la misma semántica en Percona (CAST … AS BINARY), verificada en una base desechable del laboratorio.
 */
class CoherenciaCompromisosM102Test extends TestCase
{
    use ContextoCompromisos, RefreshDatabase;

    private const COHERENCIA = 'el compromiso no es coherente con su orden, presupuesto o historial';

    private const HISTORIAL = 'el historial de compromisos no se modifica';

    private VersionPresupuesto $autorizada;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararPresupuestos();
        $this->autorizada = $this->autorizado('10000');
    }

    private function rechaza(callable $sentencia, ?string $mensaje = null): void
    {
        try {
            $sentencia();
            $this->fail('La base debió rechazar la sentencia.');
        } catch (QueryException $e) {
            if ($mensaje !== null) {
                $this->assertStringContainsString($mensaje, $e->getMessage());
            }
        }
    }

    private function fila(array $cambios = []): array
    {
        return $cambios + ['operacion_id' => $this->operacion->id, 'presupuesto_id' => $this->presupuesto()->id, 'concepto' => 'Directo',
            'moneda_id' => $this->moneda->id, 'importe_original' => '100.00', 'importe_vigente' => '100.00', 'estado' => 'propuesto',
            'responsable_id' => $this->laura->id, 'token_envio' => (string) Str::uuid(), 'huella_envio' => str_repeat('a', 64),
            'created_at' => now(), 'updated_at' => now()];
    }

    /** Otra orden con su presupuesto, una versión aprobada con una partida y una versión en borrador. */
    private function presupuestoAjeno(): array
    {
        $orden = Operacion::factory()->en($this->area, $this->laura)->create();
        $presupuestoId = DB::table('presupuestos')->insertGetId(['operacion_id' => $orden->id, 'moneda_id' => $this->moneda->id,
            'token_envio' => (string) Str::uuid(), 'huella_envio' => str_repeat('b', 64), 'creado_por_id' => $this->laura->id,
            'created_at' => now(), 'updated_at' => now()]);
        $version = fn (int $numero) => DB::table('versiones_presupuesto')->insertGetId(['presupuesto_id' => $presupuestoId, 'numero' => $numero,
            'estado' => 'borrador', 'total_estimado' => '500.00', 'creada_por_id' => $this->laura->id, 'created_at' => now(), 'updated_at' => now()]);
        $aprobada = $version(1);
        $partida = DB::table('partidas_presupuesto')->insertGetId(['version_presupuesto_id' => $aprobada, 'categoria_presupuestaria_id' => $this->materiales->id,
            'concepto' => 'Ajena', 'cantidad' => '1', 'precio_unitario' => '500', 'importe' => '500.00', 'orden' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('versiones_presupuesto')->where('id', $aprobada)->update(['estado' => 'presentada']);
        DB::table('versiones_presupuesto')->where('id', $aprobada)->update(['estado' => 'aprobada']);

        return ['operacion' => $orden->id, 'presupuesto' => $presupuestoId, 'aprobada' => $aprobada, 'partida' => $partida, 'borrador' => $version(2)];
    }

    public function test_alta_rechaza_compromisos_de_otra_orden_presupuesto_moneda_version_o_partida(): void
    {
        $ajeno = $this->presupuestoAjeno();
        $this->catalogo('moneda', 'XTT', 'Otra moneda de prueba');
        $otraMoneda = (int) DB::table('monedas')->where('codigo', 'XTT')->value('id');
        $borradorPropio = DB::table('versiones_presupuesto')->insertGetId(['presupuesto_id' => $this->presupuesto()->id, 'numero' => 99,
            'estado' => 'borrador', 'total_estimado' => '0', 'creada_por_id' => $this->laura->id, 'created_at' => now(), 'updated_at' => now()]);
        $partidaBorrador = DB::table('partidas_presupuesto')->insertGetId(['version_presupuesto_id' => $borradorPropio, 'categoria_presupuestaria_id' => $this->materiales->id,
            'concepto' => 'En borrador', 'cantidad' => '1', 'precio_unitario' => '10', 'importe' => '10.00', 'orden' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $activo = fn (int $version) => ['estado' => 'activo', 'version_autorizada_id' => $version, 'activado_at' => now()];

        foreach ([
            'presupuesto de otra orden' => ['presupuesto_id' => $ajeno['presupuesto']],
            'orden distinta de la del presupuesto' => ['operacion_id' => $ajeno['operacion']],
            'otra moneda' => ['moneda_id' => $otraMoneda],
            'versión aprobada de otro presupuesto' => $activo($ajeno['aprobada']),
            'versión propia sin aprobar' => $activo($borradorPropio),
            'partida de otro presupuesto' => ['partida_presupuesto_id' => $ajeno['partida']],
            'partida de una versión sin aprobar' => ['partida_presupuesto_id' => $partidaBorrador],
        ] as $caso => $cambios) {
            $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->insert($this->fila($cambios)), self::COHERENCIA);
        }
        $this->assertSame(0, CompromisoPresupuestario::query()->count());

        // Control: la misma fila con datos propios se admite.
        DB::table('compromisos_presupuestarios')->insert($this->fila($activo($this->autorizada->id)));
        $this->assertSame(1, CompromisoPresupuestario::query()->count());
    }

    public function test_alta_rechaza_un_contrato_de_un_proyecto_de_otra_orden(): void
    {
        $propia = $this->operacion;
        $contrato = $this->nuevoContrato($this->proyectoExterno(), '5000.00');
        $this->operacion = $propia;
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->insert($this->fila(['contrato_id' => $contrato->id, 'contrato_version' => $contrato->version])), self::COHERENCIA);
        // Contrato sin versión (o versión sin contrato): incoherente.
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->insert($this->fila(['contrato_version' => 1])));
        $this->assertSame(0, CompromisoPresupuestario::query()->count());
    }

    public static function estadosYTextosNoExactos(): array
    {
        return [
            'estado en mayúsculas' => [['estado' => 'ACTIVO']], 'estado con mayúscula inicial' => [['estado' => 'Activo']],
            'estado con espacio final' => [['estado' => 'cancelado ']], 'estado con tilde' => [['estado' => 'cancelàdo']],
            'token en mayúsculas' => ['token'], 'concepto sin tilde' => [['concepto' => 'Reparacion de bomba']],
            'concepto en mayúsculas' => [['concepto' => 'REPARACIÓN DE BOMBA']], 'referencia con espacio final' => [['referencia' => 'OC-77 ']],
            'referencia a nulo' => [['referencia' => null]], 'versión autorizada a nulo' => [['version_autorizada_id' => null]],
            'moneda' => ['moneda'], 'código' => [['codigo' => 'com-2026-00001']],
        ];
    }

    #[DataProvider('estadosYTextosNoExactos')]
    public function test_compromiso_activo_no_admite_variantes_de_estado_ni_de_identidad(array|string $cambio): void
    {
        $c = $this->compromisoActivo('3000', ['concepto' => 'Reparación de bomba', 'referencia' => 'OC-77']);
        $fila = DB::table('compromisos_presupuestarios')->where('id', $c->id)->first();
        $cambio = match ($cambio) {
            'token' => ['token_envio' => strtoupper($fila->token_envio)],
            'moneda' => ['moneda_id' => $this->moneda->id + 1000],
            default => $cambio,
        };
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $c->id)->update($cambio));
        $this->assertEquals($fila, DB::table('compromisos_presupuestarios')->where('id', $c->id)->first());
    }

    public function test_alta_y_movimiento_con_estado_o_tipo_no_exactos_se_rechazan(): void
    {
        foreach (['PROPUESTO', 'Propuesto', 'propuesto ', ''] as $estado) {
            $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->insert($this->fila(['estado' => $estado])));
        }
        $c = $this->compromisoPropuesto('100');
        foreach (['Activacion', 'ACTIVACION', 'activacion ', 'activación'] as $tipo) {
            $this->rechaza(fn () => DB::table('movimientos_compromiso')->insert(['compromiso_presupuestario_id' => $c->id, 'tipo' => $tipo,
                'importe' => '100', 'importe_resultante' => '100', 'version_presupuesto_id' => $this->autorizada->id, 'actor_id' => $this->laura->id, 'created_at' => now()]));
        }
        $this->assertSame(1, MovimientoCompromiso::query()->where('compromiso_presupuestario_id', $c->id)->count());
    }

    public function test_el_saldo_vigente_solo_cambia_en_ajustes_de_activos_o_al_cerrar(): void
    {
        $propuesto = $this->compromisoPropuesto('500');
        // Propuesto: su saldo es su importe original (CHECK) y no puede activarse sin versión ni fecha de activación.
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $propuesto->id)->update(['importe_vigente' => '400']));
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $propuesto->id)->update(['estado' => 'activo']));
        // Cierre sin actor, fecha o motivo: rechazado.
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $propuesto->id)->update(['estado' => 'cancelado', 'importe_vigente' => '0']));
        // Liberar exige haber estado activo.
        $this->rechaza(fn () => DB::table('compromisos_presupuestarios')->where('id', $propuesto->id)->update(['estado' => 'liberado', 'importe_vigente' => '0',
            'cerrado_at' => now(), 'cerrado_por_id' => $this->laura->id, 'motivo_cierre' => 'Sin motivo real']));
        $this->assertSame('propuesto', $propuesto->fresh()->estado->value);
    }

    public function test_historial_encadenado_tras_operaciones_reales_y_movimientos_incoherentes_rechazados(): void
    {
        $c = $this->compromisoActivo('1000.00');
        $this->ajustarCompromiso($c, 'incremento', '250.50')->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c, 'reduccion', '100.10')->assertSessionHasNoErrors();
        $this->flushSession();
        $this->assertSame('1150.40', (string) Dinero::normalizar($c->fresh()->importe_vigente));

        $base = ['compromiso_presupuestario_id' => $c->id, 'version_presupuesto_id' => $this->autorizada->id, 'actor_id' => $this->laura->id, 'created_at' => now()];
        $ajeno = $this->presupuestoAjeno();
        foreach ([
            'segunda creación' => ['tipo' => 'creacion', 'importe' => '1000', 'importe_resultante' => '1150.40'],
            'resultante distinto del saldo' => ['tipo' => 'incremento', 'importe' => '10', 'importe_resultante' => '1160.40'],
            'incremento que no encadena' => ['tipo' => 'incremento', 'importe' => '10', 'importe_resultante' => '1150.40'],
            'reducción que no encadena' => ['tipo' => 'reduccion', 'importe' => '10', 'importe_resultante' => '1150.40'],
            'versión de otro presupuesto' => ['tipo' => 'vinculo_contrato', 'importe' => '0', 'importe_resultante' => '1150.40', 'version_presupuesto_id' => $ajeno['aprobada']],
            'versión sin aprobar' => ['tipo' => 'vinculo_contrato', 'importe' => '0', 'importe_resultante' => '1150.40', 'version_presupuesto_id' => $ajeno['borrador']],
            'liberación de un activo' => ['tipo' => 'liberacion', 'importe' => '1150.40', 'importe_resultante' => '0'],
            'activación repetida sin versión' => ['tipo' => 'activacion', 'importe' => '1150.40', 'importe_resultante' => '1150.40', 'version_presupuesto_id' => null],
            'vínculo sin contrato' => ['tipo' => 'vinculo_contrato', 'importe' => '0', 'importe_resultante' => '1150.40'],
        ] as $caso => $movimiento) {
            $this->rechaza(fn () => DB::table('movimientos_compromiso')->insert($movimiento + $base), self::COHERENCIA);
        }

        $this->cerrarCompromiso($c)->assertSessionHasNoErrors();
        $this->assertHistorialEncadenado($c->id, ['creacion', 'activacion', 'incremento', 'reduccion', 'cancelacion']);
    }

    public function test_cancelar_un_propuesto_encadena_con_su_creacion(): void
    {
        $c = $this->compromisoPropuesto('80.35');
        $this->cerrarCompromiso($c)->assertSessionHasNoErrors();
        $this->assertHistorialEncadenado($c->id, ['creacion', 'cancelacion']);
        $this->assertNull(MovimientoCompromiso::query()->where('compromiso_presupuestario_id', $c->id)->where('tipo', 'cancelacion')->value('version_presupuesto_id'));
    }

    public function test_idempotencia_con_el_mismo_token_aunque_cambien_las_mayusculas(): void
    {
        $token = (string) Str::uuid();
        $this->registrarCompromiso('400', ['token_envio' => $token])->assertSessionHasNoErrors();
        $this->registrarCompromiso('400', ['token_envio' => strtoupper($token)])->assertSessionHasNoErrors();
        $this->assertSame(1, CompromisoPresupuestario::query()->count());
        $c = $this->ultimoCompromiso();
        $this->assertSame($token, $c->token_envio);

        $activacion = (string) Str::uuid();
        $this->activarCompromiso($c, null, $activacion)->assertSessionHasNoErrors();
        $this->activarCompromiso($c, null, strtoupper($activacion))->assertSessionHasNoErrors();
        $ajuste = (string) Str::uuid();
        $this->ajustarCompromiso($c, 'incremento', '50', null, $ajuste)->assertSessionHasNoErrors();
        $this->ajustarCompromiso($c, 'incremento', '50', null, strtoupper($ajuste))->assertSessionHasNoErrors();
        $this->flushSession();

        $this->assertSame('450.00', (string) Dinero::normalizar($c->fresh()->importe_vigente));
        $this->assertSame([$activacion, $ajuste], MovimientoCompromiso::query()->where('compromiso_presupuestario_id', $c->id)->whereNotNull('token_envio')
            ->orderBy('id')->pluck('token_envio')->all());
        $this->assertHistorialEncadenado($c->id, ['creacion', 'activacion', 'incremento']);
    }

    public function test_el_mismo_token_con_otro_contenido_u_otro_compromiso_se_rechaza(): void
    {
        $a = $this->compromisoActivo('300');
        $b = $this->compromisoActivo('200');
        $token = (string) Str::uuid();
        $this->ajustarCompromiso($a, 'incremento', '10', null, $token)->assertSessionHasNoErrors();
        $this->flushSession();
        $this->ajustarCompromiso($a, 'incremento', '11', null, strtoupper($token))->assertSessionHasErrors('token_envio', null, 'compromiso');
        $this->flushSession();
        $this->ajustarCompromiso($b, 'incremento', '10', null, $token)->assertSessionHasErrors('token_envio', null, 'compromiso');
        $this->flushSession();
        $this->cerrarCompromiso($b, 'cancelacion', null, $token)->assertSessionHasErrors('token_envio', null, 'compromiso');

        $this->assertSame(['310.00', '200.00'], [(string) Dinero::normalizar($a->fresh()->importe_vigente), (string) Dinero::normalizar($b->fresh()->importe_vigente)]);
        $this->assertSame(1, MovimientoCompromiso::query()->whereRaw('lower(token_envio) = ?', [$token])->count());
    }

    public function test_un_id_de_compromiso_de_otra_orden_responde_no_encontrado(): void
    {
        $ajeno = $this->presupuestoAjeno();
        DB::table('compromisos_presupuestarios')->insert($this->fila(['operacion_id' => $ajeno['operacion'], 'presupuesto_id' => $ajeno['presupuesto']]));
        $id = (int) DB::table('compromisos_presupuestarios')->max('id');
        $this->activarCompromiso(CompromisoPresupuestario::query()->findOrFail($id))->assertNotFound();
        $this->assertSame('propuesto', DB::table('compromisos_presupuestarios')->where('id', $id)->value('estado'));
    }

    /** Reconstruye el saldo desde el primer movimiento: cada resultante encadena con el anterior y el último es el vigente. */
    private function assertHistorialEncadenado(int $compromisoId, array $tipos): void
    {
        $movimientos = MovimientoCompromiso::query()->where('compromiso_presupuestario_id', $compromisoId)->orderBy('id')->get();
        $this->assertSame($tipos, $movimientos->map(fn ($m) => $m->tipo->value)->all());
        $saldo = null;
        foreach ($movimientos as $m) {
            $esperado = match ($m->tipo->value) {
                'creacion' => (string) Dinero::normalizar($m->importe),
                'activacion', 'vinculo_contrato' => $saldo,
                'incremento' => Dinero::sumar([$saldo, $m->importe]),
                'reduccion' => Dinero::restar($saldo, $m->importe),
                'liberacion', 'cancelacion' => '0.00',
            };
            if (in_array($m->tipo->value, ['liberacion', 'cancelacion', 'activacion'], true)) {
                $this->assertSame($saldo, (string) Dinero::normalizar($m->importe), "importe de {$m->tipo->value}");
            }
            $this->assertSame($esperado, (string) Dinero::normalizar($m->importe_resultante), "resultante de {$m->tipo->value}");
            $saldo = $esperado;
        }
        $this->assertSame($saldo, (string) Dinero::normalizar(CompromisoPresupuestario::query()->findOrFail($compromisoId)->importe_vigente));
    }
}
