<?php

namespace App\Actions\Inventario;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoConteo;
use App\Enums\EstadoInfraestructura;
use App\Models\Almacen;
use App\Models\ConteoInventario;
use App\Models\InfraestructuraCritica;
use App\Models\LineaConteoInventario;
use App\Models\Material;
use App\Models\User;
use App\Policies\MaterialPolicy;
use App\Support\Inventario\Cantidades;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventario, etapa 2: conteo físico (toma de inventario).
 *
 * 1. Abrir: un custodio del área fija la existencia del sistema de cada material activo del área (o del almacén) que
 *    custodia. Solo un conteo vigente por área y almacén.
 * 2. Contar: se registran las cantidades contadas (se pueden corregir mientras está abierto) y se presenta.
 * 3. Aprobar: otro custodio, distinto de quien presentó, aprueba; cada diferencia (contado − existencia al abrir) se
 *    registra como ajuste enlazado al conteo. Los movimientos ocurridos después de abrir se conservan. También puede
 *    devolverlo para recontar, o anularlo sin ajustar nada.
 */
class GestionConteos
{
    public const MAX_LINEAS = 500;

    public function __construct(private RegistrarMovimientoMaterial $inventario, private RegistrarAuditoria $auditoria,
        private NotificarEvento $avisos) {}

    /** @param  array<string, mixed>  $datos  infraestructura_id, almacen_id (opcional), token_envio */
    public function abrir(User $actor, array $datos): ConteoInventario
    {
        Gate::forUser($actor)->authorize('create', ConteoInventario::class);
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $id = fn (string $campo): ?int => is_string($datos[$campo] ?? null) && ctype_digit($datos[$campo]) ? (int) $datos[$campo]
            : (is_int($datos[$campo] ?? null) ? $datos[$campo] : null);

        try {
            return DB::transaction(function () use ($actor, $token, $id) {
                $previo = ConteoInventario::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->creado_por_id === $actor->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
                }
                $infraestructura = InfraestructuraCritica::query()->whereKey($id('infraestructura_id') ?? 0)
                    ->where('estado', '!=', EstadoInfraestructura::DadaDeBaja->value)->lockForUpdate()->first();
                if ($infraestructura === null || ! MaterialPolicy::gestionaInfraestructura($actor, (int) $infraestructura->id)) {
                    throw ValidationException::withMessages(['infraestructura_id' => 'Selecciona una infraestructura vigente que tengas a cargo.']);
                }
                $almacenId = $id('almacen_id');
                if ($almacenId !== null && ! Almacen::query()->whereKey($almacenId)->where('infraestructura_id', $infraestructura->id)->where('activo', true)->exists()) {
                    throw ValidationException::withMessages(['almacen_id' => 'Selecciona un almacén activo de la infraestructura, o cuenta su inventario completo.']);
                }
                if (ConteoInventario::query()->where('infraestructura_id', $infraestructura->id)->where('almacen_id', $almacenId)
                    ->whereIn('estado', [EstadoConteo::Abierto->value, EstadoConteo::Presentado->value])->exists()) {
                    throw ValidationException::withMessages(['infraestructura_id' => 'Ya hay un conteo en curso para esa infraestructura y almacén: termínalo o anúlalo antes.']);
                }
                $materiales = Material::query()->where('infraestructura_id', $infraestructura->id)->where('activo', true)
                    ->when($almacenId !== null, fn ($q) => $q->where('almacen_id', $almacenId))->orderBy('codigo')->lockForUpdate()->get()
                    ->filter(fn (Material $m) => $actor->can('registrarMovimiento', $m))->values();
                if ($materiales->isEmpty()) {
                    throw ValidationException::withMessages(['infraestructura_id' => 'No hay materiales activos que custodies en esa infraestructura o almacén.']);
                }
                if ($materiales->count() > self::MAX_LINEAS) {
                    throw ValidationException::withMessages(['almacen_id' => 'Más de '.self::MAX_LINEAS.' materiales: cuenta por almacén.']);
                }
                $conteo = (new ConteoInventario)->forceFill(['infraestructura_id' => $infraestructura->id, 'almacen_id' => $almacenId, 'estado' => EstadoConteo::Abierto,
                    'creado_por_id' => $actor->id, 'version' => 1, 'token_envio' => $token]);
                $conteo->save();
                $conteo->forceFill(['codigo' => sprintf('CI-%d-%06d', now(Zona::ZONA)->year, $conteo->id)])->save();
                foreach ($materiales as $m) {
                    (new LineaConteoInventario)->forceFill(['conteo_inventario_id' => $conteo->id, 'material_id' => $m->id,
                        'existencia_sistema' => (string) Cantidades::de($m->existencia)])->save();
                }
                $this->auditoria->registrarInventario('conteo.abierto', $conteo, $actor, ['codigo', 'infraestructura_id', 'almacen_id', 'lineas', 'estado'], [
                    'codigo' => ['antes' => null, 'despues' => $conteo->codigo], 'infraestructura_id' => ['antes' => null, 'despues' => $infraestructura->id],
                    'almacen_id' => ['antes' => null, 'despues' => $almacenId], 'estado' => ['antes' => null, 'despues' => 'abierto'],
                    'lineas' => ['antes' => null, 'despues' => $materiales->count()],
                ]);

                return $conteo;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página para ver el resultado.']);
        }
    }

    /** @param  array<string, mixed>  $datos  cantidades[linea_id], version */
    public function registrar(User $actor, ConteoInventario $conteo, array $datos): ConteoInventario
    {
        return DB::transaction(function () use ($actor, $conteo, $datos) {
            $conteo = ConteoInventario::query()->with('lineas')->lockForUpdate()->findOrFail($conteo->id);
            Gate::forUser($actor)->authorize('contar', $conteo);
            $this->version($conteo, $datos);
            $cantidades = is_array($datos['cantidades'] ?? null) ? $datos['cantidades'] : [];
            $registradas = 0;
            foreach ($conteo->lineas as $linea) {
                if (! array_key_exists($linea->id, $cantidades)) {
                    continue;
                }
                $valor = is_string($cantidades[$linea->id]) || is_int($cantidades[$linea->id]) ? trim((string) $cantidades[$linea->id]) : '';
                $contada = $valor === '' ? null : (preg_match('/^0+(\.0{1,3})?$/', $valor) ? '0.000' : Dinero::cantidad($valor));
                if ($valor !== '' && $contada === null) {
                    throw ValidationException::withMessages(["cantidades.{$linea->id}" => 'Usa una cantidad con punto decimal y hasta 3 decimales (0 si no hay).']);
                }
                $linea->forceFill(['cantidad_contada' => $contada])->save();
                $registradas++;
            }
            $conteo->forceFill(['version' => $conteo->version + 1])->save();
            $this->auditoria->registrarInventario('conteo.registrado', $conteo, $actor, ['cantidades', 'version'], [
                'lineas' => ['antes' => null, 'despues' => $registradas], 'version' => ['antes' => $conteo->version - 1, 'despues' => $conteo->version],
            ]);

            return $conteo;
        });
    }

    public function presentar(User $actor, ConteoInventario $conteo): ConteoInventario
    {
        return DB::transaction(function () use ($actor, $conteo) {
            $conteo = ConteoInventario::query()->with('lineas')->lockForUpdate()->findOrFail($conteo->id);
            Gate::forUser($actor)->authorize('contar', $conteo);
            if ($conteo->lineas->contains(fn (LineaConteoInventario $l) => $l->cantidad_contada === null)) {
                throw ValidationException::withMessages(['cantidades' => 'Registra la cantidad contada de todos los materiales (0 si no hay) antes de presentar.']);
            }
            $conteo->forceFill(['estado' => EstadoConteo::Presentado, 'presentado_por_id' => $actor->id, 'presentado_at' => now(),
                'motivo' => null, 'version' => $conteo->version + 1])->save();
            $this->auditoria->registrarInventario('conteo.presentado', $conteo, $actor, ['estado'], ['estado' => ['antes' => 'abierto', 'despues' => 'presentado']]);
            $infraestructura = InfraestructuraCritica::query()->find($conteo->infraestructura_id);
            $supervisor = $infraestructura ? app(AlcanceInfraestructura::class)->supervisorEnFunciones($infraestructura) : null;
            $this->avisos->despuesDelCommit('conteo.presentado', 'conteo_inventario', (int) $conteo->id, 'presentado:'.$conteo->version,
                $supervisor && $supervisor->id !== $actor->id ? [$supervisor->id] : [], $actor,
                "Conteo {$conteo->codigo} por aprobar", 'Revisa las diferencias del conteo físico y apruébalo o devuélvelo.');

            return $conteo;
        });
    }

    /** Ajusta cada diferencia (contado − existencia al abrir) con un movimiento enlazado al conteo. */
    public function aprobar(User $actor, ConteoInventario $conteo): ConteoInventario
    {
        return DB::transaction(function () use ($actor, $conteo) {
            $conteo = ConteoInventario::query()->with('lineas.material')->lockForUpdate()->findOrFail($conteo->id);
            Gate::forUser($actor)->authorize('aprobar', $conteo);
            $ajustes = 0;
            foreach ($conteo->lineas as $linea) {
                $diferencia = $linea->diferencia();
                if ($diferencia === null || (string) Cantidades::de($diferencia) === '0.000') {
                    continue;
                }
                $suma = Cantidades::mayorQue($diferencia, 0);
                $cantidad = $suma ? (string) Cantidades::de($diferencia) : (string) Cantidades::de($diferencia)->negated();
                try {
                    $movimiento = $this->inventario->ajusteConteo($actor, $linea->material, $conteo, $suma, $cantidad);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(['conteo' => "{$linea->material->codigo}: ".collect($e->errors())->flatten()->first()
                        .' Devuelve el conteo para recontar ese material.']);
                }
                $linea->forceFill(['movimiento_material_id' => $movimiento->id])->save();
                $ajustes++;
            }
            $conteo->forceFill(['estado' => EstadoConteo::Aprobado, 'decidido_por_id' => $actor->id, 'decidido_at' => now(),
                'version' => $conteo->version + 1])->save();
            $this->auditoria->registrarInventario('conteo.aprobado', $conteo, $actor, ['estado', 'ajustes'], [
                'estado' => ['antes' => 'presentado', 'despues' => 'aprobado'], 'ajustes' => ['antes' => null, 'despues' => $ajustes],
            ]);

            return $conteo;
        });
    }

    /** Devolver (presentado → abierto, para recontar) o anular (sin ajustes). */
    public function cerrarSinAjustar(User $actor, ConteoInventario $conteo, string $accion, ?string $motivo): ConteoInventario
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo' => 'Explica el motivo (de 10 a 1000 caracteres).']);
        }

        return DB::transaction(function () use ($actor, $conteo, $accion, $motivo) {
            $conteo = ConteoInventario::query()->lockForUpdate()->findOrFail($conteo->id);
            Gate::forUser($actor)->authorize($accion === 'devolver' ? 'aprobar' : 'anular', $conteo);
            $antes = $conteo->estado->value;
            $conteo->forceFill($accion === 'devolver'
                ? ['estado' => EstadoConteo::Abierto, 'presentado_por_id' => null, 'presentado_at' => null, 'motivo' => $motivo, 'version' => $conteo->version + 1]
                : ['estado' => EstadoConteo::Anulado, 'decidido_por_id' => $actor->id, 'decidido_at' => now(), 'motivo' => $motivo, 'version' => $conteo->version + 1])->save();
            $this->auditoria->registrarInventario($accion === 'devolver' ? 'conteo.devuelto' : 'conteo.anulado', $conteo, $actor, ['estado', 'motivo'], [
                'estado' => ['antes' => $antes, 'despues' => $conteo->estado->value],
            ]);

            return $conteo;
        });
    }

    /** @param  array<string, mixed>  $datos */
    private function version(ConteoInventario $conteo, array $datos): void
    {
        if ((string) ($datos['version'] ?? '') !== (string) $conteo->version) {
            throw ValidationException::withMessages(['version' => 'Otra persona registró cantidades mientras contabas. Revisa los datos actuales.']);
        }
    }
}
