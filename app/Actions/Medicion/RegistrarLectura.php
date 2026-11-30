<?php

namespace App\Actions\Medicion;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoLectura;
use App\Enums\OrigenLectura;
use App\Enums\TipoVariableMedicion;
use App\Models\LecturaMedidor;
use App\Models\Medidor;
use App\Models\User;
use App\Queries\Medicion\FacultadesMedicion;
use App\Support\Medicion\Medida;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * D-03 §2.3–2.4: registra una lectura con trazabilidad (quién, cuándo se midió y cuándo se registró). Nunca modifica
 * lecturas anteriores. Una lectura válida produce sus efectos (programación por uso y alertas de condición) después
 * del commit; una lectura pendiente de revisión no tiene efectos y avisa a los Supervisores del proceso.
 *
 * Idempotencia: `token_envio` único por envío del formulario. Un reenvío idéntico devuelve la lectura ya registrada;
 * el mismo token con otro contenido se rechaza.
 */
class RegistrarLectura
{
    public function __construct(
        private CoherenciaLectura $coherencia,
        private RegistrarAuditoria $auditoria,
        private NotificarEvento $avisos,
        private FacultadesMedicion $facultades,
        private ProcesarEfectosLectura $efectos,
    ) {}

    /**
     * @param  array{valor: mixed, medido_at: ?string, observaciones?: ?string, token_envio?: ?string}  $datos
     * @param  bool  $autorizada  true cuando la acción que llama ya autorizó al actor (p. ej., la intervención)
     */
    public function ejecutar(User $actor, Medidor $medidor, array $datos, OrigenLectura $origen = OrigenLectura::Manual,
        ?int $operacionId = null, ?int $intervencionId = null, bool $autorizada = false): LecturaMedidor
    {
        $token = isset($datos['token_envio']) && $datos['token_envio'] !== '' ? (string) $datos['token_envio'] : null;
        $observaciones = isset($datos['observaciones']) && trim((string) $datos['observaciones']) !== '' ? trim((string) $datos['observaciones']) : null;
        $huella = hash('sha256', implode('|', [$medidor->id, (string) $datos['valor'], (string) $datos['medido_at'], (string) $observaciones]));
        if ($token !== null && ($previa = $this->reenvio($actor, $token, $huella)) !== null) {
            return $previa;
        }

        try {
            $lectura = DB::transaction(function () use ($actor, $medidor, $datos, $origen, $operacionId, $intervencionId, $autorizada, $token, $huella, $observaciones) {
                $medidor = Medidor::query()->with(['variable', 'activoMedido'])->lockForUpdate()->findOrFail($medidor->id);
                if (! $autorizada) {
                    Gate::forUser($actor)->authorize('registrarLectura', $medidor);
                }
                if (! $medidor->activo) {
                    throw ValidationException::withMessages(['medidor_id' => 'El medidor está retirado: no admite lecturas nuevas.']);
                }
                if (! $medidor->variable->activo) {
                    throw ValidationException::withMessages(['medidor_id' => 'La variable de medición está desactivada en el catálogo.']);
                }

                return $this->insertar($actor, $medidor, $datos['valor'], $datos['medido_at'] ?? null, $origen, $operacionId, $intervencionId, $observaciones, $token, $huella);
            });
        } catch (UniqueConstraintViolationException $error) {
            if ($token !== null && ($previa = $this->reenvio($actor, $token, $huella)) !== null) {
                return $previa;
            }
            throw $error;
        }
        $this->efectos->despuesDelCommit($lectura);

        return $lectura;
    }

    /**
     * Inserta dentro de una transacción en curso, con el medidor ya bloqueado.
     *
     * @param  list<string>  $motivosHeredados  CR-1: obligación de revisión independiente que hereda una corrección
     */
    public function insertar(User $actor, Medidor $medidor, mixed $valor, ?string $medidoLocal, OrigenLectura $origen, ?int $operacionId,
        ?int $intervencionId, ?string $observaciones, ?string $token = null, ?string $huella = null, ?int $corrige = null,
        ?CarbonImmutable $medidoUtc = null, ?string $motivoCorreccion = null, array $motivosHeredados = []): LecturaMedidor
    {
        $normalizado = Medida::valor($valor, $medidor->variable->tipo === TipoVariableMedicion::Condicion);
        if ($normalizado === null) {
            throw ValidationException::withMessages(['valor' => $medidor->variable->tipo === TipoVariableMedicion::Condicion
                ? 'Indica un número con hasta 3 decimales (punto decimal).' : 'Indica un número cero o positivo con hasta 3 decimales (punto decimal).']);
        }
        $medido = $medidoUtc ?? Medida::instante($medidoLocal);
        if ($medido === null) {
            throw ValidationException::withMessages(['medido_at' => 'Indica la fecha y hora de la medición.']);
        }
        $registrado = CarbonImmutable::now()->utc();
        [$estado, $motivos] = $this->coherencia->evaluar($medidor, $normalizado, $medido, $registrado);
        if ($motivosHeredados !== []) {
            // La obligación no se pierde aunque la nueva fecha de medición o de registro quede dentro del plazo.
            $motivos = array_values(array_unique([...$motivos, ...$motivosHeredados]));
            $estado = EstadoLectura::EnRevision;
        }

        $lectura = (new LecturaMedidor)->forceFill([
            'medidor_id' => $medidor->id, 'activo_id' => $medidor->activo_id, 'valor' => $normalizado,
            'valor_equivalente' => $medidor->esUso() ? $medidor->equivalente($normalizado) : null,
            'medido_at' => $medido, 'registrado_at' => $registrado, 'registrado_por_id' => $actor->id, 'origen' => $origen,
            'operacion_id' => $operacionId, 'intervencion_mantenimiento_id' => $intervencionId, 'estado' => $estado,
            'motivos_revision' => $motivos ?: null, 'corrige_lectura_id' => $corrige, 'motivo_correccion' => $motivoCorreccion, 'observaciones' => $observaciones,
            'token_envio' => $token, 'huella_envio' => $token ? $huella : null,
        ]);
        $lectura->save();

        $this->auditoria->registrarMedicion('lectura_medidor.registrada', 'lectura_medidor', $lectura->id, $actor,
            ['medidor_id', 'valor', 'medido_at', 'estado', ...($motivos ? ['motivos_revision'] : []), ...($observaciones ? ['observaciones'] : [])], [
                'medidor_id' => $medidor->id, 'activo_id' => $medidor->activo_id, 'lectura_id' => $lectura->id, 'valor' => $normalizado,
                'valor_equivalente' => $lectura->getAttributes()['valor_equivalente'], 'medido_at' => $medido->format('Y-m-d H:i:s'),
                'estado' => $estado->value, 'motivos_revision' => $motivos, 'origen' => $origen->value, 'corrige_lectura_id' => $corrige,
                'operacion_id' => $operacionId, 'intervencion_id' => $intervencionId,
            ]);

        if ($estado === EstadoLectura::EnRevision) {
            $this->avisos->despuesDelCommit('lectura.revision', 'lectura_medidor', $lectura->id, 'en_revision',
                $this->facultades->idsSupervisores($medidor->activoMedido->proceso, $actor), $actor,
                'Lectura pendiente de revisión', "Lectura de {$medidor->variable->nombre} del activo {$medidor->activoMedido->codigo} pendiente de revisión independiente.");
        }

        return $lectura;
    }

    private function reenvio(User $actor, string $token, string $huella): ?LecturaMedidor
    {
        $previa = LecturaMedidor::query()->where('token_envio', $token)->first();
        if ($previa === null) {
            return null;
        }
        if ((int) $previa->registrado_por_id !== $actor->id || $previa->huella_envio !== $huella) {
            throw ValidationException::withMessages(['valor' => 'Este formulario ya se usó para registrar otra lectura. Actualiza la página y vuelve a intentarlo.']);
        }

        return $previa;
    }
}
