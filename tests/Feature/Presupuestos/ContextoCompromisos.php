<?php

namespace Tests\Feature\Presupuestos;

use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\Operacion;
use App\Models\Proveedor;
use App\Models\Proyecto;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Presupuestos\DisponibilidadPresupuestaria;
use App\Support\Presupuestos\Dinero;
use Illuminate\Http\UploadedFile;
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

    protected function ajustarCompromiso(CompromisoPresupuestario $compromiso, string $tipo, string $importe, ?User $actor = null, ?string $token = null, string $motivo = 'Ajuste del alcance contratado'): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.ajustar', [$this->operacion, $compromiso->id]), [
                'tipo' => $tipo, 'importe' => $importe, 'motivo' => $motivo, 'token_envio' => $token ?? (string) Str::uuid(),
            ]);
    }

    protected function cerrarCompromiso(CompromisoPresupuestario $compromiso, string $tipo = 'cancelacion', ?User $actor = null, ?string $token = null, string $motivo = 'La obligación se anuló formalmente'): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.presupuesto.show', $this->operacion))
            ->post(route('operaciones.presupuesto.compromisos.cerrar', [$this->operacion, $compromiso->id]), [
                'tipo' => $tipo, 'motivo' => $motivo, 'token_envio' => $token ?? (string) Str::uuid(),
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
        $this->actingAs($this->admin)->post(route('proveedores.store'), [
            'razon_social' => 'Servicios Técnicos Norte '.Str::random(4), 'contacto_comercial' => 'Oficina comercial', 'correo' => 'contacto@ejemplo.test',
            'telefono' => '2222-2222', 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();

        return Proveedor::query()->latest('id')->firstOrFail();
    }

    protected function nuevoContrato(Proyecto $proyecto, string $valor = '20000.00', string $moneda = 'XTS', bool $formalizar = true): Contrato
    {
        $proveedor = $this->nuevoProveedor();
        $this->actingAs($this->admin)->post(route('contratos.store', $proyecto), [
            'referencia' => 'REF-'.Str::random(6), 'objeto' => 'Montaje eléctrico', 'alcance' => 'Montaje y pruebas del tablero.',
            'valor' => $valor, 'moneda' => $moneda, 'fecha_inicio' => now()->subDay()->toDateString(), 'fecha_vencimiento' => now()->addYear()->toDateString(),
            'proveedor_ids' => [$proveedor->id], 'token_envio' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        $contrato = Contrato::query()->latest('id')->firstOrFail();
        if ($formalizar) {
            $this->post(route('contratos.documentos.store', $contrato), ['version' => $contrato->version, 'token_envio' => (string) Str::uuid(),
                'tipo' => 'contrato', 'archivo' => UploadedFile::fake()->create('contrato.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
            $this->patch(route('contratos.estado', $contrato), ['version' => $contrato->version, 'estado' => 'formalizado',
                'fecha_formalizacion' => now()->subDay()->toDateString(), 'motivo' => 'Firmado por las partes'])->assertSessionHasNoErrors();
        }
        $this->flushSession();

        return $contrato->fresh();
    }

    protected function cancelarOrden(?User $actor = null): TestResponse
    {
        return $this->actingAs($actor ?? $this->laura)->from(route('operaciones.show', $this->operacion))
            ->patch(route('operaciones.estado', $this->operacion), ['estado' => 'cancelada', 'motivo' => 'Suspensión por decisión de la dirección']);
    }
}
