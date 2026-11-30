<?php

namespace Tests\Feature\Presupuestos;

use App\Actions\Presupuestos\GestionarDesignacionEconomica;
use App\Actions\Proyectos\GestionarDesignacionContractual;
use App\Enums\EstadoContrato;
use App\Enums\FacultadContractual;
use App\Enums\FacultadEconomica;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Gasto;
use App\Models\Operacion;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\SolicitudAnulacionGasto;
use App\Models\SolicitudCierreCompromiso;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Presupuestos\DisponibilidadPresupuestaria;
use App\Support\Presupuestos\Dinero;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * M10.2: sobre ContextoPresupuestos. Laura (supervisora de la orden) registra y gestiona compromisos; Sofía
 * (aprobadora designada) decide versiones. Importes en XTS, sin conversiones.
 */
trait ContextoCompromisos
{
    use ContextoPresupuestos;

    protected function designarContractual(User $usuario, FacultadContractual $facultad): void
    {
        app(GestionarDesignacionContractual::class)->designar($this->admin, [
            'user_id' => $usuario->id, 'facultad' => $facultad->value,
            'area_id' => $this->area->id, 'proceso_id' => $this->procesoOrden->id,
            'vigente_desde' => now()->format('Y-m-d H:i:s'),
            'vigente_hasta' => now()->addYear()->format('Y-m-d H:i:s'),
            'motivo' => 'Designación contractual del escenario de regresión.',
        ]);
    }

    /** Presupuesto aprobado con una sola partida por $total. */
    protected function autorizado(string $total = '10000'): VersionPresupuesto
    {
        return $this->aprobado([$total]);
    }

    /** Nueva versión con su única partida a $total, presentada; aprobada si $aprobar. */
    protected function versionCon(string $total, bool $aprobar = true): TestResponse|VersionPresupuesto
    {
        $this->nuevaVersion()->assertSessionHasNoErrors();
        $version = $this->vigente();
        $partida = $version->partidas()->firstOrFail();
        $this->actingAs($this->laura)->put(route('operaciones.presupuesto.partidas.update', [$this->operacion, $version->id, $partida->id]), [
            'categoria_presupuestaria_id' => $partida->categoria_presupuestaria_id, 'concepto' => $partida->concepto, 'cantidad' => '1', 'precio_unitario' => $total,
        ])->assertSessionHasNoErrors();
        $this->presentar()->assertSessionHasNoErrors();
        $this->flushSession();
        if (! $aprobar) {
            return $this->vigente();
        }

        return $this->decidir($this->sofia, 'aprobada');
    }

    protected function registrarCompromiso(string $importe, array $datos = [], ?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.store', $this->operacion), $datos + [
                'concepto' => 'Adquisición de materiales', 'importe' => $importe, 'token_envio' => (string) Str::uuid(), 'formulario' => 'crear',
            ]);
    }

    protected function ultimoCompromiso(): CompromisoPresupuestario
    {
        return CompromisoPresupuestario::query()->latest('id')->firstOrFail();
    }

    protected function compromisoPropuesto(string $importe, array $datos = []): CompromisoPresupuestario
    {
        $this->registrarCompromiso($importe, $datos)->assertSessionHasNoErrors();
        $this->flushSession();

        return $this->ultimoCompromiso();
    }

    protected function activarCompromiso(CompromisoPresupuestario $compromiso, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.activar', [$this->operacion, $compromiso->id]), ['token_envio' => $token ?? (string) Str::uuid()]);
    }

    protected function compromisoActivo(string $importe, array $datos = []): CompromisoPresupuestario
    {
        $compromiso = $this->compromisoPropuesto($importe, $datos);
        $this->activarCompromiso($compromiso)->assertSessionHasNoErrors();
        $this->flushSession();

        return $compromiso->fresh();
    }

    /** D-14: una reducción se solicita y, si queda abierta, la autoriza Sofía (aprobadora designada); el incremento es directo. */
    protected function ajustarCompromiso(CompromisoPresupuestario $compromiso, string $tipo, string $importe, ?User $actor = null, ?string $token = null, string $motivo = 'Ajuste del alcance contratado'): TestResponse
    {
        $respuesta = $this->solicitarAjusteCompromiso($compromiso, $tipo, $importe, $actor, $token, $motivo);
        $solicitud = $tipo === 'reduccion' ? SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->first() : null;
        if ($solicitud === null || $solicitud->solicitado_por_id === $this->sofia->id) {
            return $respuesta;
        }
        $this->flushSession();

        return $this->autorizarCierreCompromiso($compromiso, $solicitud);
    }

    protected function solicitarAjusteCompromiso(CompromisoPresupuestario $compromiso, string $tipo, string $importe, ?User $actor = null, ?string $token = null, string $motivo = 'Ajuste del alcance contratado'): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.ajustar', [$this->operacion, $compromiso->id]), [
                'tipo' => $tipo, 'importe' => $importe, 'motivo' => $motivo, 'token_envio' => $token ?? (string) Str::uuid(),
            ]);
    }

    /**
     * D-14: solicitud del gestor y, si queda abierta, autorización de Sofía (aprobadora designada). Devuelve la respuesta
     * de la autorización cuando la hubo (sus errores son los de las reglas de cierre) o la de la solicitud.
     */
    protected function cerrarCompromiso(CompromisoPresupuestario $compromiso, string $tipo = 'cancelacion', ?User $actor = null, ?string $token = null, string $motivo = 'La obligación se anuló formalmente'): TestResponse
    {
        $respuesta = $this->solicitarCierreCompromiso($compromiso, $tipo, $actor, $token, $motivo);
        $solicitud = SolicitudCierreCompromiso::query()->where('abierta_compromiso_presupuestario_id', $compromiso->id)->first();
        if ($solicitud === null || $solicitud->solicitado_por_id === $this->sofia->id) {
            return $respuesta;
        }
        $this->flushSession();

        return $this->autorizarCierreCompromiso($compromiso, $solicitud);
    }

    protected function solicitarCierreCompromiso(CompromisoPresupuestario $compromiso, string $tipo = 'cancelacion', ?User $actor = null, ?string $token = null, string $motivo = 'La obligación se anuló formalmente'): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.cerrar', [$this->operacion, $compromiso->id]), [
                'tipo' => $tipo, 'motivo' => $motivo, 'token_envio' => $token ?? (string) Str::uuid(),
            ]);
    }

    protected function autorizarCierreCompromiso(CompromisoPresupuestario $compromiso, SolicitudCierreCompromiso $solicitud, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->sofia)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.cierres.autorizar', [$this->operacion, $compromiso->id, $solicitud->id]), [
                'token_envio' => $token ?? (string) Str::uuid(),
            ]);
    }

    /**
     * D-08 y D-08-bis: solicitud de anulación del gestor y, si queda abierta, autorización de una revisora independiente
     * (Conciliadora designada que no registró, editó, adjuntó ni confirmó el gasto). Sofía confirma los gastos del
     * escenario, por lo que queda excluida de autorizar su anulación.
     */
    protected function anularGasto(Gasto $gasto, string $motivo = 'Registrado por error en la orden', ?User $actor = null, ?string $token = null): TestResponse
    {
        $this->revisoraAnulaciones();
        $respuesta = $this->solicitarAnulacionGasto($gasto, $motivo, $actor, $token);
        $solicitud = SolicitudAnulacionGasto::query()->where('abierta_gasto_id', $gasto->id)->first();
        if ($solicitud === null || $solicitud->solicitado_por_id === $this->revisoraAnulaciones()->id) {
            return $respuesta;
        }
        $this->flushSession();

        return $this->autorizarAnulacionGasto($gasto, $solicitud);
    }

    protected function solicitarAnulacionGasto(Gasto $gasto, string $motivo = 'Registrado por error en la orden', ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->post(route('operaciones.presupuesto.gastos.anular', [$this->operacion, $gasto]), [
            'token_envio' => $token ?? (string) Str::uuid(), 'motivo_anulacion' => $motivo,
        ]);
    }

    /** Conciliadora designada del área y del proceso de la orden, ajena a los gastos del escenario (se crea una sola vez). */
    protected function revisoraAnulaciones(): User
    {
        $revisora = User::query()->where('email', 'revisora.anulaciones@sigo.test')->first();
        if ($revisora !== null) {
            return $revisora;
        }
        $revisora = User::factory()->rol('supervisor')->create(['name' => 'Rebeca Revisora', 'email' => 'revisora.anulaciones@sigo.test']);
        $this->area->supervisores()->attach($revisora->id);
        $this->procesoOrden->usuarios()->attach($revisora, ['activo' => true]);
        app(GestionarDesignacionEconomica::class)->designar($this->admin, [
            'user_id' => $revisora->id, 'facultad' => FacultadEconomica::Conciliador->value, 'area_id' => $this->area->id,
            'proceso_id' => $this->procesoOrden->id, 'excepcional' => false,
            'vigente_desde' => now()->format('Y-m-d H:i:s'), 'motivo' => 'Revisora independiente de anulaciones del escenario.',
        ]);

        return $revisora;
    }

    protected function autorizarAnulacionGasto(Gasto $gasto, SolicitudAnulacionGasto $solicitud, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->revisoraAnulaciones())->post(route('operaciones.presupuesto.gastos.anulaciones.autorizar', [$this->operacion, $gasto, $solicitud->id]), [
            'token_envio' => $token ?? (string) Str::uuid(),
        ]);
    }

    protected function vincularContrato(CompromisoPresupuestario $compromiso, Contrato $contrato, ?User $actor = null, ?string $token = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.contrato', [$this->operacion, $compromiso->id]), [
                'contrato_id' => $contrato->id, 'token_envio' => $token ?? (string) Str::uuid(),
            ]);
    }

    /** @return array{estimado: string, autorizado: ?string, comprometido: string, disponible: ?string} */
    protected function resumenEconomico(): array
    {
        $resumen = app(DisponibilidadPresupuestaria::class)->resumen($this->presupuesto());
        unset($resumen['version_autorizada']);

        return $resumen;
    }

    protected function assertMontos(string $comprometido, ?string $disponible): void
    {
        $resumen = $this->resumenEconomico();
        $this->assertTrue(Dinero::iguales($resumen['comprometido'], $comprometido), "Comprometido {$resumen['comprometido']} ≠ {$comprometido}");
        if ($disponible === null) {
            $this->assertNull($resumen['disponible']);
        } else {
            $this->assertTrue(Dinero::iguales($resumen['disponible'], $disponible), "Disponible {$resumen['disponible']} ≠ {$disponible}");
        }
    }

    /** Proyecto externo (con su orden central) y la orden pasa a ser la del proyecto. */
    protected function proyectoExterno(): Proyecto
    {
        Storage::fake('privado');
        $this->actingAs($this->laura)->post(route('proyectos.store'), [
            'nombre' => 'Modernización de tableros '.Str::random(4), 'objetivo' => 'Sustituir protecciones obsoletas del tablero principal.',
            'alcance' => 'Ingeniería, sustitución de interruptores y pruebas.', 'modalidad' => 'externa',
            'proceso_id' => $this->procesoOrden->id, 'subarea_id' => '', 'activo_id' => '', 'supervisor_id' => $this->laura->id,
            'coordinador_id' => '', 'prioridad' => 'media', 'fecha_inicio' => now()->addDays(10)->toDateString(), 'fecha_limite' => now()->addDays(60)->toDateString(),
            'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $proyecto = Proyecto::query()->latest('id')->firstOrFail();
        $this->operacion = Operacion::query()->findOrFail($proyecto->operacion_id);
        $this->flushSession();

        return $proyecto;
    }

    protected function nuevoProveedor(): Proveedor
    {
        // Fixture histórico M8: anterior a D-06, sin homologación ficticia.
        $nombre = 'Servicios Técnicos Norte '.Str::random(4);
        $proveedor = (new Proveedor)->forceFill([
            'razon_social' => $nombre, 'razon_clave' => mb_strtolower($nombre),
            'contacto_comercial' => 'Oficina comercial', 'correo' => 'contacto@ejemplo.test',
            'telefono' => '2222-2222', 'token_envio' => (string) Str::uuid(),
            'creado_por_id' => $this->admin->id, 'activo' => true, 'version' => 1,
        ]);
        $proveedor->save();
        $proveedor->forceFill(['codigo' => sprintf('PRV-%06d', $proveedor->id)])->save();
        $proveedor->versiones()->forceCreate([
            'version' => 1, 'datos' => $proveedor->only(['codigo', 'razon_social', 'activo']),
            'registrada_por_id' => $this->admin->id, 'created_at' => now(),
        ]);

        return $proveedor;
    }

    protected function nuevoContrato(Proyecto $proyecto, string $valor = '20000.00', string $moneda = 'XTS', bool $formalizar = true): Contrato
    {
        $proveedor = $this->nuevoProveedor();
        // Los escenarios M10 consumen contratos M8 ya registrados; D-06 no inventa homologaciones retroactivas.
        $referencia = 'REF-'.Str::random(6);
        $contrato = (new Contrato)->forceFill([
            'token_envio' => (string) Str::uuid(), 'proyecto_id' => $proyecto->id,
            'referencia' => $referencia, 'referencia_clave' => mb_strtolower($referencia),
            'objeto' => 'Montaje eléctrico', 'alcance' => 'Montaje y pruebas del tablero.',
            'valor' => $valor, 'moneda' => $moneda,
            'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addYear()->toDateString(),
            'fecha_formalizacion' => $formalizar ? now()->subDay()->toDateString() : null,
            'formalizado_por_id' => $formalizar ? $this->admin->id : null,
            'formalizado_at' => $formalizar ? now() : null,
            'creado_por_id' => $this->admin->id, 'estado' => $formalizar ? EstadoContrato::Formalizado : EstadoContrato::Borrador,
            'version' => $formalizar ? 2 : 1,
        ]);
        $contrato->save();
        $contrato->forceFill(['codigo' => sprintf('CTR-%06d', $contrato->id)])->save();
        $contrato->proveedores()->attach($proveedor->id, ['created_at' => now()]);
        $contrato->versiones()->forceCreate([
            'version' => $contrato->version, 'datos' => $contrato->only(['codigo', 'proyecto_id', 'valor', 'moneda', 'estado']),
            'registrada_por_id' => $this->admin->id, 'created_at' => now(),
        ]);
        $this->flushSession();

        return $contrato;
    }

    protected function cancelarOrden(?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección']);
    }
}
