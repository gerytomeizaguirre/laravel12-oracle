<?php

namespace App\Actions\Presupuestos;

use App\Enums\EstadoCompromiso;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Operacion;
use App\Models\Presupuesto;
use App\Models\User;
use App\Queries\Presupuestos\GastosReales;
use App\Support\Presupuestos\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * M10.2: incrementa (con disponible y saldo contractual suficientes) o reduce un compromiso activo. El importe
 * original no cambia; cada ajuste es un movimiento con su importe resultante. Reducir a cero se hace liberando.
 *
 * D-14: la reducción devuelve saldo a la disponibilidad (liberación parcial) y no tiene entrada directa: la solicita el
 * gestor y la autoriza un aprobador independiente (GestionCierreCompromiso), que invoca reducir(). El incremento,
 * que consume disponibilidad, sigue siendo directo.
 *
 * B-07: D-13 extiende la liberación parcial a compromisos sin contrato con gastos, solo por el saldo no ejecutado ni
 * reservado por borradores (vigente − confirmados − borradores) y con vigente resultante positivo. D-16: sobre un
 * compromiso cumplido cuyo gasto se anuló, la misma solicitud libera parte del remanente como «liberación
 * complementaria» y el compromiso sigue cumplido. La evidencia la exige GestionCierreCompromiso (D-11, provisional).
 */
class AjustarCompromiso
{
    public function __construct(private ServicioCompromisos $servicio, private GastosReales $gastos) {}

    public function ejecutar(User $actor, Operacion $operacion, int $compromisoId, TipoMovimientoCompromiso $tipo, mixed $importe, ?string $motivo, ?string $token): CompromisoPresupuestario
    {
        if ($tipo === TipoMovimientoCompromiso::Reduccion) {
            throw ValidationException::withMessages(['tipo' => 'La reducción requiere la autorización de un aprobador económico independiente: solicítala desde el compromiso.']);
        }
        if ($tipo !== TipoMovimientoCompromiso::Incremento) {
            throw ValidationException::withMessages(['tipo' => 'Elige incrementar o reducir.']);
        }
        $importe = ServicioCompromisos::importe($importe);
        $motivo = ServicioCompromisos::motivo($motivo);

        try {
            return DB::transaction(function () use ($actor, $operacion, $compromisoId, $tipo, $importe, $motivo, $token) {
                [$operacion, $presupuesto] = $this->servicio->bloquear($actor, $operacion);
                $previo = CompromisoPresupuestario::query()->whereKey($compromisoId)->where('presupuesto_id', $presupuesto->id)->firstOrFail();
                $huella = $this->servicio->huella($tipo, (int) $previo->id, [$importe, $motivo]);
                if ($this->servicio->yaAplicada($token, $huella, (int) $previo->id)) {
                    return $previo;
                }
                $incremento = $tipo === TipoMovimientoCompromiso::Incremento && $previo->estado === EstadoCompromiso::Activo;
                $autorizada = $incremento ? $this->servicio->exigirVersionAutorizada($presupuesto) : null;
                if ($incremento && $previo->contrato_id !== null) {
                    $this->servicio->exigirContrato($operacion, $presupuesto, (int) $previo->contrato_id,
                        Dinero::sumar([$previo->importe_vigente, $importe]), (int) $previo->id, true);
                }
                $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
                if ($compromiso->estado !== EstadoCompromiso::Activo) {
                    throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: solo se ajusta uno activo."]);
                }
                $antes = (string) Dinero::normalizar($compromiso->importe_vigente);
                $this->servicio->exigirDisponible($presupuesto, $autorizada, $importe);
                $despues = Dinero::sumar([$antes, $importe]);
                if (Dinero::excedeMaximo($despues)) {
                    throw ValidationException::withMessages(['importe' => 'El compromiso superaría el máximo admitido.']);
                }

                $cambios = ['importe_vigente' => $despues, 'updated_at' => now()];
                if ($autorizada !== null) {
                    $cambios['version_autorizada_id'] = $autorizada->id;
                }
                $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', EstadoCompromiso::Activo->value)
                    ->toBase()->update($cambios);
                if ($afectadas !== 1) {
                    throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se ajustaba. Actualiza la página.']);
                }
                $compromiso->refresh();
                $this->servicio->movimiento($actor, $compromiso, $tipo, $importe, $autorizada?->id ?? $compromiso->version_autorizada_id, $motivo, $token, $huella,
                    ['importe_vigente', 'motivo'], ['importe_anterior' => $antes]);

                return $compromiso;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Esta operación ya fue enviada. Actualiza la página.']);
        }
    }

    /** Reglas de la reducción (al solicitar y al autorizar, con el compromiso bloqueado). Devuelve el vigente resultante. */
    public function exigirReducible(CompromisoPresupuestario $compromiso, string $importe): string
    {
        if (! in_array($compromiso->estado, [EstadoCompromiso::Activo, EstadoCompromiso::Cumplido], true)) {
            throw ValidationException::withMessages(['estado' => "El compromiso {$compromiso->codigo} está «{$compromiso->estado->etiqueta()}»: solo se reduce uno activo o, para liberar su remanente, uno cumplido."]);
        }
        if ($compromiso->contrato_id !== null) {
            throw ValidationException::withMessages(['importe' => 'Un compromiso contractual no puede reducirse solo con un motivo. Falta una decisión institucional verificable sobre la obligación y su importe.']);
        }
        $antes = (string) Dinero::normalizar($compromiso->importe_vigente);
        $confirmado = $this->gastos->totalCompromiso($compromiso->id, true);
        $remanente = Dinero::restar($antes, Dinero::sumar([$confirmado, $this->gastos->borradoresCompromiso($compromiso->id, true)]));
        if ($compromiso->estado === EstadoCompromiso::Cumplido && ! Dinero::esPositivo($confirmado)) {
            throw ValidationException::withMessages(['importe' => 'El compromiso cumplido ya no tiene gasto confirmado: su remanente se libera por completo con «Liberar».']);
        }
        if (! Dinero::mayorQue($antes, $importe)) {
            throw ValidationException::withMessages(['importe' => 'La reducción debe ser menor que el importe vigente ('.Dinero::formatear($antes).'). Para liberar todo el saldo usa «Liberar».']);
        }
        if (Dinero::mayorQue($importe, $remanente)) {
            throw ValidationException::withMessages(['importe' => 'La reducción supera el saldo no ejecutado ni reservado por gastos en borrador ('
                .Dinero::formatear(Dinero::esPositivo($remanente) ? $remanente : '0.00').').']);
        }

        return Dinero::restar($antes, $importe);
    }

    /**
     * D-14: aplica una reducción ya autorizada. Requiere la operación, el presupuesto y el compromiso bloqueados por
     * GestionCierreCompromiso::autorizar; quien autoriza es el actor del movimiento.
     */
    public function reducir(User $actor, Presupuesto $presupuesto, int $compromisoId, string $importe, string $motivo, ?string $token): CompromisoPresupuestario
    {
        $compromiso = $this->servicio->compromiso($presupuesto, $compromisoId);
        // D-16: en un cumplido es una liberación complementaria (el estado y la declaración de cumplimiento se conservan).
        $tipo = $compromiso->estado === EstadoCompromiso::Cumplido ? TipoMovimientoCompromiso::LiberacionComplementaria : TipoMovimientoCompromiso::Reduccion;
        $huella = $this->servicio->huella($tipo, (int) $compromiso->id, [$importe, $motivo]);
        if ($this->servicio->yaAplicada($token, $huella, (int) $compromiso->id)) {
            return $compromiso;
        }
        $antes = (string) Dinero::normalizar($compromiso->importe_vigente);
        $despues = $this->exigirReducible($compromiso, $importe);
        $afectadas = CompromisoPresupuestario::query()->whereKey($compromiso->id)->where('estado', $compromiso->estado->value)
            ->toBase()->update(['importe_vigente' => $despues, 'updated_at' => now()]);
        if ($afectadas !== 1) {
            throw ValidationException::withMessages(['estado' => 'El compromiso cambió mientras se ajustaba. Actualiza la página.']);
        }
        $compromiso->refresh();
        $this->servicio->movimiento($actor, $compromiso, $tipo, $importe, $compromiso->version_autorizada_id,
            $motivo, $token, $huella, ['importe_vigente', 'motivo'], ['importe_anterior' => $antes]);

        return $compromiso;
    }
}
