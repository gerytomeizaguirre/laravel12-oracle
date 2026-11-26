<?php

namespace App\Actions\Recursos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Models\Recurso;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * M9.1: registro centralizado del recurso. Autoriza, aplica ReglasRecurso y ValidarContextoRecurso aunque
 * se invoque sin Form Request, y no crea reservas ni ocupación: la disponibilidad depende solo de reservas
 * reales. El código lo indica quien registra (identificador institucional, único y permanente); los
 * recursos del M5 preliminar conservan su código generado. `token_envio` hace idempotente el doble envío.
 */
class CrearRecurso
{
    /** Atributos cuyo valor se registra en la auditoría (identificadores y estructura; nunca texto libre). */
    public const CON_VALORES = ['codigo', 'categoria', 'tipo', 'cantidad_total', 'estado', 'area_id', 'proceso_id', 'subarea_id', 'activo_id', 'version'];

    public function __construct(
        private RegistrarAuditoria $auditoria,
        private ValidarContextoRecurso $contexto,
    ) {}

    /** @param  array<string, mixed>  $datos  incluye codigo y token_envio */
    public function ejecutar(User $actor, array $datos): Recurso
    {
        Gate::forUser($actor)->authorize('create', Recurso::class);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $codigo = ReglasRecurso::codigo($datos['codigo'] ?? null);
        $atributos = ReglasRecurso::normalizar($datos);

        try {
            return DB::transaction(function () use ($actor, $token, $codigo, $atributos) {
                if ($previo = $this->previo($actor, $token)) {
                    return $previo;
                }
                if (Recurso::query()->where('codigo', $codigo)->exists()) {
                    throw ValidationException::withMessages(['codigo' => 'Ya existe un recurso con ese código. Usa otro identificador.']);
                }
                $contexto = $this->contexto->ejecutar($actor, $atributos['area_id'], $atributos['proceso_id'], $atributos['subarea_id'], $atributos['activo_id']);

                $recurso = (new Recurso)->forceFill(array_merge($atributos, $contexto, [
                    'codigo' => $codigo, 'token_envio' => $token, 'version' => 1, 'creado_por_id' => $actor->id,
                ]));
                $recurso->save();

                $valores = [];
                foreach (self::CON_VALORES as $campo) {
                    $valores[$campo] = ['antes' => null, 'despues' => $recurso->getAttributes()[$campo] ?? null];
                }
                $this->auditoria->registrarRecurso('recurso.creado', $recurso, $actor, array_keys($recurso->getAttributes()), $valores);

                return $recurso;
            });
        } catch (UniqueConstraintViolationException) {
            // Envío simultáneo con el mismo formulario o código ocupado entre la comprobación y la inserción.
            if ($previo = $this->previo($actor, $token)) {
                return $previo;
            }
            if ($atributos['activo_id'] !== null && Recurso::query()->where('activo_id', $atributos['activo_id'])->exists()) {
                throw ValidationException::withMessages(['activo_id' => 'Ese activo ya está representado por otro recurso.']);
            }
            throw ValidationException::withMessages(['codigo' => 'Ya existe un recurso con ese código. Usa otro identificador.']);
        }
    }

    private function previo(User $actor, string $token): ?Recurso
    {
        $previo = Recurso::query()->where('token_envio', $token)->first();
        if ($previo !== null && (int) $previo->creado_por_id !== (int) $actor->id) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
        }

        return $previo;
    }
}
