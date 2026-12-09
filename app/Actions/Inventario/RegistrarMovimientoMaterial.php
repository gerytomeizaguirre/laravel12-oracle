<?php

namespace App\Actions\Inventario;

use App\Actions\Notificaciones\NotificarEvento;
use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoProyectoInfraestructura;
use App\Enums\TipoMovimientoMaterial;
use App\Models\ConteoInventario;
use App\Models\LoteMaterial;
use App\Models\Mantenimiento;
use App\Models\Material;
use App\Models\MovimientoMaterial;
use App\Models\ProyectoInfraestructura;
use App\Models\TrasladoMaterial;
use App\Models\User;
use App\Support\Inventario\Cantidades;
use App\Support\Organizacion\AlcanceInfraestructura;
use App\Support\Presupuestos\Dinero;
use App\Support\Zona;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Inventario de consumo: único punto que cambia la existencia de un material. Cada movimiento bloquea la fila del
 * material, valida el saldo, guarda el movimiento inmutable con la existencia y el costo promedio resultantes, actualiza
 * el material y audita, todo en una transacción. `token_envio` hace idempotente el reenvío del mismo formulario.
 *
 * - Entrada y ajustes: quien custodia el material (MaterialPolicy::registrarMovimiento). La entrada valorada recalcula
 *   el costo promedio ponderado (D-30); sin costo se valora al promedio vigente. El ajuste exige motivo.
 * - Consumo y devolución: se autorizan con la política del mantenimiento (
 *   MantenimientoPolicy::ejecutar), con el contexto abierto y el material activo del área (y del proceso, si lo tiene)
 *   del trabajo. La devolución no supera lo consumido menos lo ya devuelto en ese mismo contexto.
 * - Etapa 2: traslados (GestionTraslados) y ajustes de conteo físico (GestionConteos) usan este mismo punto, enlazados
 *   al traslado o al conteo. En materiales con control de lotes, las entradas indican el lote (y su vencimiento), las
 *   salidas se reparten por FEFO (el consumo no toma lotes vencidos) y la devolución vuelve a los lotes consumidos.
 * - Al llegar al punto de reorden se avisa a los Supervisores del área custodia, después del commit.
 */
class RegistrarMovimientoMaterial
{
    public const PATRON_LOTE = '/^[A-Z0-9][A-Z0-9\/._-]{0,39}$/';

    public function __construct(private RegistrarAuditoria $auditoria, private NotificarEvento $avisos) {}

    /** @param  array<string, mixed>  $datos  cantidad, costo_unitario (opcional), referencia, lote, vence, token_envio */
    public function entrada(User $actor, Material $material, array $datos): MovimientoMaterial
    {
        $costo = $this->costo($datos['costo_unitario'] ?? null);

        return $this->registrar($actor, $material, TipoMovimientoMaterial::Entrada, $datos, ['costo' => $costo, 'lote' => $this->lote($datos, true)]);
    }

    /** @param  array<string, mixed>  $datos  sentido (suma|resta), cantidad, motivo, lote, vence, token_envio */
    public function ajuste(User $actor, Material $material, array $datos): MovimientoMaterial
    {
        $tipo = match ($datos['sentido'] ?? null) {
            'suma' => TipoMovimientoMaterial::AjusteEntrada,
            'resta' => TipoMovimientoMaterial::AjusteSalida,
            default => throw ValidationException::withMessages(['sentido' => 'Indica si el ajuste suma o resta existencia.']),
        };
        $motivo = is_string($datos['motivo'] ?? null) ? trim($datos['motivo']) : '';
        if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 1000) {
            throw ValidationException::withMessages(['motivo' => 'Explica el motivo del ajuste (de 10 a 1000 caracteres): conteo físico, merma, rotura…']);
        }

        return $this->registrar($actor, $material, $tipo, $datos, ['motivo' => $motivo, 'lote' => $tipo->suma() ? $this->lote($datos, false) : null]);
    }

    /**
     * Plan v4: el contexto es un mantenimiento o un proyecto de infraestructura. En un proyecto de infraestructura nueva
     * el material sale del inventario de origen ($infraestructuraOrigen: una infraestructura que gestiona su Supervisor).
     *
     * @param  array<string, mixed>  $datos  cantidad, token_envio
     */
    public function consumo(User $actor, Material $material, Mantenimiento|ProyectoInfraestructura $contexto, array $datos, ?int $infraestructuraOrigen = null): MovimientoMaterial
    {
        return $this->registrar($actor, $material, TipoMovimientoMaterial::Consumo, $datos, ['contexto' => $contexto, 'origen' => $infraestructuraOrigen]);
    }

    /** @param  array<string, mixed>  $datos  cantidad, token_envio */
    public function devolucion(User $actor, Material $material, Mantenimiento|ProyectoInfraestructura $contexto, array $datos, ?int $infraestructuraOrigen = null, bool $cierre = false): MovimientoMaterial
    {
        return $this->registrar($actor, $material, TipoMovimientoMaterial::Devolucion, $datos, ['contexto' => $contexto, 'origen' => $infraestructuraOrigen, 'cierre' => $cierre]);
    }

    /** Columna de movimientos_material que guarda el contexto. */
    public static function columnaContexto(Mantenimiento|ProyectoInfraestructura $contexto): string
    {
        return $contexto instanceof Mantenimiento ? 'mantenimiento_id' : 'proyecto_infraestructura_id';
    }

    /** Salida del origen al enviar un traslado (dentro de la transacción de GestionTraslados). */
    public function trasladoSalida(User $actor, Material $origen, TrasladoMaterial $traslado, string $cantidad): MovimientoMaterial
    {
        return $this->registrar($actor, $origen, TipoMovimientoMaterial::TrasladoSalida, ['cantidad' => $cantidad, 'token_envio' => (string) Str::uuid(),
            'referencia' => $traslado->codigo], ['traslado' => $traslado]);
    }

    /**
     * Entrada al recibir (en el destino) o al cancelar (de vuelta al origen), al costo del envío y con sus mismos lotes.
     *
     * @param  list<array{lote: string, vence: ?string, cantidad: string}>|null  $lotes
     */
    public function trasladoEntrada(User $actor, Material $material, TrasladoMaterial $traslado, string $cantidad, ?string $costo, ?array $lotes): MovimientoMaterial
    {
        return $this->registrar($actor, $material, TipoMovimientoMaterial::TrasladoEntrada, ['cantidad' => $cantidad,
            'token_envio' => (string) Str::uuid(), 'referencia' => $traslado->codigo], ['traslado' => $traslado, 'costo' => $costo, 'costoInterno' => true, 'lotes' => $lotes]);
    }

    /** Ajuste que deja la existencia en lo contado al aprobar un conteo físico (dentro de la transacción de GestionConteos). */
    public function ajusteConteo(User $actor, Material $material, ConteoInventario $conteo, bool $suma, string $cantidad): MovimientoMaterial
    {
        return $this->registrar($actor, $material, $suma ? TipoMovimientoMaterial::AjusteEntrada : TipoMovimientoMaterial::AjusteSalida,
            ['cantidad' => $cantidad, 'token_envio' => (string) Str::uuid(), 'referencia' => $conteo->codigo], [
                'conteo' => $conteo, 'motivo' => "Conteo físico {$conteo->codigo} aprobado.",
                // Sobrante en un material con lotes: entra a un lote con el código del conteo, sin vencimiento.
                'lote' => $suma ? ['lote' => (string) $conteo->codigo, 'vence' => null] : null,
            ]);
    }

    /** Cantidad neta usada (consumo − devolución) de un material en un contexto. */
    public static function netoEnContexto(int $materialId, Mantenimiento|ProyectoInfraestructura $contexto): string
    {
        $columna = self::columnaContexto($contexto);
        $filas = MovimientoMaterial::query()->where('material_id', $materialId)->where($columna, $contexto->getKey())
            ->whereIn('tipo', [TipoMovimientoMaterial::Consumo->value, TipoMovimientoMaterial::Devolucion->value])
            ->get(['tipo', 'cantidad']);
        $neto = '0.000';
        foreach ($filas as $fila) {
            $neto = $fila->tipo === TipoMovimientoMaterial::Consumo ? Cantidades::sumar($neto, $fila->cantidad) : Cantidades::restar($neto, $fila->cantidad);
        }

        return $neto;
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  array{costo?: ?string, costoInterno?: bool, motivo?: ?string, contexto?: Mantenimiento|ProyectoInfraestructura|null, origen?: ?int,
     *     traslado?: ?TrasladoMaterial, conteo?: ?ConteoInventario, lote?: ?array{lote: ?string, vence: ?string},
     *     lotes?: ?list<array{lote: string, vence: ?string, cantidad: string}>}  $o
     */
    private function registrar(User $actor, Material $material, TipoMovimientoMaterial $tipo, array $datos, array $o = []): MovimientoMaterial
    {
        $token = is_string($datos['token_envio'] ?? null) && Str::isUuid($datos['token_envio']) ? strtolower($datos['token_envio'])
            : throw ValidationException::withMessages(['token_envio' => 'El formulario no es válido. Actualiza la página e inténtalo de nuevo.']);
        $cantidad = Dinero::cantidad($datos['cantidad'] ?? null)
            ?? throw ValidationException::withMessages(['cantidad' => 'Indica una cantidad mayor que cero, con punto decimal y hasta 3 decimales.']);
        $referencia = is_string($datos['referencia'] ?? null) && trim($datos['referencia']) !== '' ? trim($datos['referencia']) : null;
        if ($referencia !== null && mb_strlen($referencia) > 100) {
            throw ValidationException::withMessages(['referencia' => 'La referencia admite hasta 100 caracteres.']);
        }
        $costo = $o['costo'] ?? null;
        $motivo = $o['motivo'] ?? null;
        $contexto = $o['contexto'] ?? null;

        try {
            return DB::transaction(function () use ($actor, $material, $tipo, $token, $cantidad, $costo, $motivo, $referencia, $contexto, $o) {
                $previo = MovimientoMaterial::query()->where('token_envio', $token)->first();
                if ($previo !== null) {
                    return (int) $previo->actor_id === $actor->id && (int) $previo->material_id === (int) $material->id ? $previo
                        : throw ValidationException::withMessages(['token_envio' => 'Este envío ya se utilizó. Actualiza la página e inténtalo de nuevo.']);
                }
                $material = Material::query()->lockForUpdate()->findOrFail($material->id);
                if ($contexto === null) {
                    Gate::forUser($actor)->authorize('registrarMovimiento', $material);
                    // B-23: quien no ve costos (Administrador, Operador) no los introduce; su entrada se valora al promedio.
                    if ($costo !== null && empty($o['costoInterno']) && ! $actor->can('verCostos', $material)) {
                        throw ValidationException::withMessages(['costo_unitario' => 'No tienes acceso a los costos del inventario: registra la entrada sin costo.']);
                    }
                } else {
                    // C-2: la devolución automática del cierre ya está autorizada por quien cierra el trabajo.
                    $contexto = ! empty($o['cierre']) ? $contexto::query()->lockForUpdate()->findOrFail($contexto->getKey())
                        : $this->validarContexto($actor, $material, $contexto, $o['origen'] ?? null);
                }
                if (! $material->activo) {
                    throw ValidationException::withMessages(['cantidad' => 'El material está inactivo y no admite movimientos.']);
                }

                $existencia = (string) Cantidades::de($material->existencia);
                if ($tipo->suma()) {
                    $resultante = Cantidades::sumar($existencia, $cantidad);
                    if (Cantidades::mayorQue($resultante, Cantidades::MAXIMA)) {
                        throw ValidationException::withMessages(['cantidad' => 'La existencia resultante supera el máximo admitido.']);
                    }
                } else {
                    if (Cantidades::mayorQue($cantidad, $existencia)) {
                        throw ValidationException::withMessages(['cantidad' => 'No hay existencia suficiente: quedan '.$material->cantidadConUnidad($existencia).'.']);
                    }
                    $resultante = Cantidades::restar($existencia, $cantidad);
                }
                if ($tipo === TipoMovimientoMaterial::Devolucion && Cantidades::mayorQue($cantidad, self::netoEnContexto((int) $material->id, $contexto))) {
                    throw ValidationException::withMessages(['cantidad' => 'Solo puedes devolver lo consumido en este trabajo que aún no se devolvió ('
                        .$material->cantidadConUnidad(self::netoEnContexto((int) $material->id, $contexto)).').']);
                }
                $reparto = $material->controla_lotes ? $this->repartoLotes($material, $tipo, $cantidad, $o, $contexto) : [];

                $promedioAnterior = $material->costo_promedio === null ? null : (string) Cantidades::costo($material->costo_promedio);
                $promedio = $tipo->valorada() && $costo !== null
                    ? Cantidades::promedio($existencia, $promedioAnterior, $cantidad, $costo) : $promedioAnterior;
                $costoMovimiento = $costo ?? $promedioAnterior;

                $movimiento = (new MovimientoMaterial)->forceFill([
                    'material_id' => $material->id, 'tipo' => $tipo, 'cantidad' => $cantidad, 'existencia_resultante' => $resultante,
                    'costo_unitario' => $costoMovimiento, 'costo_promedio_resultante' => $promedio,
                    'mantenimiento_id' => $contexto instanceof Mantenimiento ? $contexto->id : null,
                    'proyecto_infraestructura_id' => $contexto instanceof ProyectoInfraestructura ? $contexto->id : null,
                    'traslado_material_id' => ($o['traslado'] ?? null)?->id, 'conteo_inventario_id' => ($o['conteo'] ?? null)?->id,
                    'referencia' => $referencia, 'motivo' => $motivo, 'actor_id' => $actor->id, 'token_envio' => $token,
                ]);
                $movimiento->save();
                foreach ($reparto as [$lote, $parte]) {
                    $lote->forceFill(['existencia' => $tipo->suma() ? Cantidades::sumar($lote->existencia, $parte) : Cantidades::restar($lote->existencia, $parte)])->save();
                    DB::table('movimiento_lote')->insert(['movimiento_material_id' => $movimiento->id, 'lote_material_id' => $lote->id, 'cantidad' => $parte]);
                }
                $estabaSobreReorden = $material->punto_reorden !== null && Cantidades::mayorQue($existencia, $material->punto_reorden);
                $material->forceFill(['existencia' => $resultante, 'costo_promedio' => $promedio])->save();

                $this->auditoria->registrarMaterial('material.movimiento', $material, $actor,
                    array_values(array_filter(['movimiento', 'tipo', 'cantidad', $costo !== null ? 'costo_unitario' : null,
                        $contexto instanceof Mantenimiento ? 'mantenimiento_id' : null,
                        $contexto instanceof ProyectoInfraestructura ? 'proyecto_id' : null,
                        $referencia !== null ? 'referencia' : null, $motivo !== null ? 'motivo' : null, $reparto !== [] ? 'lotes' : null,
                        isset($o['traslado']) ? 'traslado' : null, isset($o['conteo']) ? 'conteo' : null])),
                    array_filter([
                        'movimiento_id' => ['antes' => null, 'despues' => $movimiento->id],
                        'tipo' => ['antes' => null, 'despues' => $tipo->value],
                        'cantidad' => ['antes' => null, 'despues' => $cantidad],
                        'existencia_resultante' => ['antes' => $existencia, 'despues' => $resultante],
                        'mantenimiento_id' => $contexto instanceof Mantenimiento ? ['antes' => null, 'despues' => $contexto->id] : null,
                        'proyecto_id' => $contexto instanceof ProyectoInfraestructura ? ['antes' => null, 'despues' => $contexto->id] : null,
                        'traslado_id' => isset($o['traslado']) ? ['antes' => null, 'despues' => $o['traslado']->id] : null,
                        'conteo_id' => isset($o['conteo']) ? ['antes' => null, 'despues' => $o['conteo']->id] : null,
                    ]));

                if ($estabaSobreReorden && $material->bajoReorden()) {
                    $this->avisos->despuesDelCommit('material.reorden', 'material', (int) $material->id, 'reorden:'.$movimiento->id,
                        app(AlcanceInfraestructura::class)->idsSupervisores($material->infraestructura_id), $actor,
                        "Reponer {$material->codigo}",
                        "{$material->nombre}: quedan {$material->cantidadConUnidad($resultante)} (punto de reorden {$material->cantidadConUnidad($material->punto_reorden)}).");
                }

                return $movimiento;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token_envio' => 'Este envío ya se registró. Actualiza la página para ver el resultado.']);
        }
    }

    /**
     * Reparto del movimiento entre lotes, con las filas de lote bloqueadas.
     *
     * @param  array<string, mixed>  $o
     * @return list<array{0: LoteMaterial, 1: string}>
     */
    private function repartoLotes(Material $material, TipoMovimientoMaterial $tipo, string $cantidad, array $o, Mantenimiento|ProyectoInfraestructura|null $contexto): array
    {
        if ($tipo->suma() && $tipo !== TipoMovimientoMaterial::Devolucion) {
            $partes = $o['lotes'] ?? (isset($o['lote']['lote']) ? [['lote' => $o['lote']['lote'], 'vence' => $o['lote']['vence'], 'cantidad' => $cantidad]] : null);
            if ($partes === null || $partes === []) {
                throw ValidationException::withMessages(['lote' => 'Este material controla lotes: indica el lote (y su vencimiento, si tiene).']);
            }
            $reparto = [];
            foreach ($partes as $parte) {
                $lote = LoteMaterial::query()->where('material_id', $material->id)->where('lote', $parte['lote'])->lockForUpdate()->first();
                if ($lote === null) {
                    $lote = (new LoteMaterial)->forceFill(['material_id' => $material->id, 'lote' => $parte['lote'], 'vence' => $parte['vence'], 'existencia' => '0.000']);
                    $lote->save();
                } elseif ($parte['vence'] !== null && $lote->vence?->toDateString() !== $parte['vence']) {
                    throw ValidationException::withMessages(['vence' => "El lote {$parte['lote']} ya existe con otro vencimiento ("
                        .($lote->vence?->format('d/m/Y') ?? 'sin fecha').'). Revisa el lote o su fecha.']);
                }
                $reparto[] = [$lote, (string) Cantidades::de($parte['cantidad'])];
            }

            return $reparto;
        }

        if ($tipo === TipoMovimientoMaterial::Devolucion) {
            // Vuelve a los lotes de los que salió lo consumido en este trabajo (neto por lote).
            $columna = self::columnaContexto($contexto);
            $netos = DB::table('movimiento_lote')->join('movimientos_material', 'movimientos_material.id', '=', 'movimiento_lote.movimiento_material_id')
                ->where('movimientos_material.material_id', $material->id)->where("movimientos_material.{$columna}", $contexto->getKey())
                ->whereIn('movimientos_material.tipo', [TipoMovimientoMaterial::Consumo->value, TipoMovimientoMaterial::Devolucion->value])
                ->get(['movimiento_lote.lote_material_id', 'movimiento_lote.cantidad', 'movimientos_material.tipo'])
                ->groupBy('lote_material_id')->map(fn ($filas) => $filas->reduce(fn ($neto, $f) => $f->tipo === TipoMovimientoMaterial::Consumo->value
                    ? Cantidades::sumar($neto, $f->cantidad) : Cantidades::restar($neto, $f->cantidad), '0.000'));
            $lotes = LoteMaterial::query()->whereIn('id', $netos->keys())->orderByRaw('vence is null')->orderByDesc('vence')->orderByDesc('id')->lockForUpdate()->get();

            return $this->asignar($lotes, $cantidad, fn (LoteMaterial $l) => (string) $netos[$l->id], 'No se encontraron los lotes consumidos en este trabajo.');
        }

        // Salidas: FEFO. El consumo no usa lotes vencidos.
        $hoy = now(Zona::ZONA)->toDateString();
        $lotes = LoteMaterial::query()->where('material_id', $material->id)->where('existencia', '>', 0)
            ->when($tipo === TipoMovimientoMaterial::Consumo, fn ($q) => $q->where(fn ($v) => $v->whereNull('vence')->orWhere('vence', '>=', $hoy)))
            ->orderByRaw('vence is null')->orderBy('vence')->orderBy('id')->lockForUpdate()->get();

        return $this->asignar($lotes, $cantidad, fn (LoteMaterial $l) => (string) Cantidades::de($l->existencia),
            $tipo === TipoMovimientoMaterial::Consumo ? 'No hay existencia suficiente en lotes disponibles y sin vencer.' : 'La existencia por lotes no alcanza.');
    }

    /**
     * @param  iterable<LoteMaterial>  $lotes
     * @param  callable(LoteMaterial): string  $disponible
     * @return list<array{0: LoteMaterial, 1: string}>
     */
    private function asignar(iterable $lotes, string $cantidad, callable $disponible, string $mensaje): array
    {
        $pendiente = $cantidad;
        $reparto = [];
        foreach ($lotes as $lote) {
            if (! Cantidades::mayorQue($pendiente, 0)) {
                break;
            }
            $hay = $disponible($lote);
            if (! Cantidades::mayorQue($hay, 0)) {
                continue;
            }
            $parte = Cantidades::mayorQue($hay, $pendiente) ? $pendiente : $hay;
            $reparto[] = [$lote, (string) Cantidades::de($parte)];
            $pendiente = Cantidades::restar($pendiente, $parte);
        }
        if (Cantidades::mayorQue($pendiente, 0)) {
            throw ValidationException::withMessages(['cantidad' => $mensaje]);
        }

        return $reparto;
    }

    /**
     * Lote y vencimiento del formulario (solo se usan si el material controla lotes).
     *
     * @param  array<string, mixed>  $datos
     * @return array{lote: ?string, vence: ?string}
     */
    public function lote(array $datos, bool $rechazarVencido): array
    {
        $lote = is_string($datos['lote'] ?? null) && trim($datos['lote']) !== '' ? mb_strtoupper(trim($datos['lote'])) : null;
        if ($lote !== null && ! preg_match(self::PATRON_LOTE, $lote)) {
            throw ValidationException::withMessages(['lote' => 'El lote admite hasta 40 letras, cifras, guiones, puntos o barras.']);
        }
        $vence = is_string($datos['vence'] ?? null) && trim($datos['vence']) !== '' ? trim($datos['vence']) : null;
        if ($vence !== null && (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $vence) || ! checkdate((int) substr($vence, 5, 2), (int) substr($vence, 8, 2), (int) substr($vence, 0, 4)))) {
            throw ValidationException::withMessages(['vence' => 'Indica una fecha de vencimiento válida.']);
        }
        if ($vence !== null && $rechazarVencido && $vence < now(Zona::ZONA)->toDateString()) {
            throw ValidationException::withMessages(['vence' => 'El lote ya está vencido: no se recibe.']);
        }

        return ['lote' => $lote, 'vence' => $vence];
    }

    /**
     * Reautoriza el contexto con bloqueo y comprueba que el material le pertenece. Proyecto (plan v4): en ejecución, lo
     * mueve su Supervisor (entrega y devolución de solicitudes); el material es del inventario de su infraestructura o,
     * si es de infraestructura nueva, del inventario de origen, que debe gestionar el Supervisor del proyecto.
     */
    private function validarContexto(User $actor, Material $material, Mantenimiento|ProyectoInfraestructura $contexto, ?int $origen = null): Mantenimiento|ProyectoInfraestructura
    {
        if ($contexto instanceof ProyectoInfraestructura) {
            $proyecto = ProyectoInfraestructura::query()->lockForUpdate()->findOrFail($contexto->id);
            if ($proyecto->estado !== EstadoProyectoInfraestructura::EnEjecucion || ! $actor->puedeAcceder() || (int) $proyecto->supervisor_id !== $actor->id) {
                throw new AuthorizationException('Solo el Supervisor del proyecto en ejecución mueve sus materiales.');
            }
            $infraestructura = $proyecto->infraestructura_id !== null ? (int) $proyecto->infraestructura_id : $origen;
            $gestiona = $infraestructura !== null && ($proyecto->infraestructura_id !== null
                || app(AlcanceInfraestructura::class)->gestiona(User::query()->findOrFail($proyecto->supervisor_id), $infraestructura));
            if (! $gestiona || ! Material::query()->whereKey($material->id)->utilizablesEn($infraestructura)->exists()) {
                throw ValidationException::withMessages(['material_id' => 'Selecciona un material activo del inventario de origen de este proyecto.']);
            }

            return $proyecto;
        }
        $contexto = Mantenimiento::query()->with('activo')->lockForUpdate()->findOrFail($contexto->id);
        Gate::forUser($actor)->authorize('ejecutar', $contexto);
        $pertenece = Material::query()->whereKey($material->id)->utilizablesEn($contexto->infraestructuraId())->exists();
        if (! $pertenece) {
            throw ValidationException::withMessages(['material_id' => 'Selecciona un material activo del inventario de la infraestructura de este trabajo.']);
        }

        return $contexto;
    }

    private function costo(mixed $valor): ?string
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return null;
        }

        return Dinero::precio($valor) ?? throw ValidationException::withMessages(['costo_unitario' => 'Usa un costo unitario con punto decimal y hasta 4 decimales (por ejemplo, 125.50).']);
    }
}
