<?php

namespace App\Actions\Presupuestos;

use App\Actions\Seguridad\RegistrarAuditoria;
use App\Enums\EstadoCompromiso;
use App\Enums\EstadoContrato;
use App\Enums\EstadoVersionPresupuesto;
use App\Enums\TipoMovimientoCompromiso;
use App\Models\CompromisoPresupuestario;
use App\Models\Contrato;
use App\Models\MovimientoCompromiso;
use App\Models\Operacion;
use App\Models\PartidaPresupuesto;
use App\Models\Presupuesto;
use App\Models\User;
use App\Models\VersionPresupuesto;
use App\Queries\Presupuestos\DisponibilidadPresupuestaria;
use App\Support\Presupuestos\Dinero;
use Illuminate\Validation\ValidationException;

/**
 * M10.2: reglas comunes de compromisos. Orden de bloqueo (compatible con M5 y M10.1):
 * operación → presupuesto → versión autorizada (lectura; las aprobadas son inmutables) → contrato M8 →
 * compromiso objetivo → compromisos activos del presupuesto (suma) → solicitud de autorización.
 * Bloquear el presupuesto serializa toda operación que consume disponibilidad: dos activaciones simultáneas no
 * pueden superar el límite (en Percona por FOR UPDATE; SQLite serializa las escrituras).
 */
class ServicioCompromisos
{
    public function __construct(
        private BloquearPresupuesto $bloquear,
        private DisponibilidadPresupuestaria $disponibilidad,
        private RegistrarAuditoria $auditoria,
    ) {}

    /** @return array{0: Operacion, 1: Presupuesto} */
    public function bloquear(User $actor, Operacion $operacion): array
    {
        $operacion = $this->bloquear->orden($actor, $operacion);

        return [$operacion, $this->bloquear->presupuesto($operacion)->load('moneda:id,codigo')];
    }

    /** Compromiso de este presupuesto (un ID de otra orden responde 404). */
    public function compromiso(Presupuesto $presupuesto, int $id): CompromisoPresupuestario
    {
        return CompromisoPresupuestario::query()->whereKey($id)->where('presupuesto_id', $presupuesto->id)->lockForUpdate()->firstOrFail();
    }

    public function exigirVersionAutorizada(Presupuesto $presupuesto): VersionPresupuesto
    {
        return $this->disponibilidad->versionAutorizada((int) $presupuesto->id)
            ?? throw ValidationException::withMessages(['importe' => 'No hay una versión del presupuesto aprobada: el compromiso puede quedar propuesto, pero no activarse sin un límite autorizado.']);
    }

    /** Revalida con los compromisos activos bloqueados que $adicional cabe en lo autorizado. */
    public function exigirDisponible(Presupuesto $presupuesto, VersionPresupuesto $autorizada, string $adicional): void
    {
        $comprometido = $this->disponibilidad->comprometido((int) $presupuesto->id, true);
        $disponible = Dinero::restar($autorizada->total_estimado, $comprometido);
        if (Dinero::mayorQue($adicional, $disponible)) {
            $moneda = $presupuesto->moneda->codigo;
            throw ValidationException::withMessages(['importe' => "Presupuesto insuficiente: se solicitan {$moneda} ".Dinero::formatear($adicional)
                ." y el disponible es {$moneda} ".Dinero::formatear($disponible)." (autorizado en la versión {$autorizada->numero}: {$moneda} "
                .Dinero::formatear($autorizada->total_estimado).'). Para ampliarlo, presenta una nueva versión del presupuesto.']);
        }
    }

    /** La partida debe pertenecer a una versión aprobada de este presupuesto (las partidas no tienen límite propio). */
    public function exigirPartida(Presupuesto $presupuesto, ?int $partidaId): ?PartidaPresupuesto
    {
        if ($partidaId === null) {
            return null;
        }
        $partida = PartidaPresupuesto::query()->whereKey($partidaId)
            ->whereIn('version_presupuesto_id', VersionPresupuesto::query()->select('id')->where('presupuesto_id', $presupuesto->id)
                ->where('estado', EstadoVersionPresupuesto::Aprobada->value))->first();

        return $partida ?? throw ValidationException::withMessages(['partida_presupuesto_id' => 'Selecciona una partida de una versión aprobada de este presupuesto.']);
    }

    /**
     * Contrato M8 de la misma orden (vía su proyecto), en estado compatible y con la moneda del presupuesto. La suma de
     * compromisos propuestos y activos del contrato no supera su valor nominal (sin duplicar la asignación).
     */
    public function exigirContrato(Operacion $operacion, Presupuesto $presupuesto, int $contratoId, string $importe, ?int $excluir, bool $exigirFormalizado): Contrato
    {
        $contrato = Contrato::query()->with('proyecto:id,operacion_id')->lockForUpdate()->find($contratoId);
        if ($contrato === null || (int) $contrato->proyecto?->operacion_id !== (int) $operacion->id) {
            throw ValidationException::withMessages(['contrato_id' => 'El contrato no pertenece al proyecto de esta orden.']);
        }
        $borradorDocumentado = $exigirFormalizado && $contrato->estado === EstadoContrato::Borrador
            && $contrato->documentos()->where('version_contrato', $contrato->version)->where('tipo', 'contrato')->exists();
        $estados = $exigirFormalizado ? [EstadoContrato::Formalizado] : [EstadoContrato::Borrador, EstadoContrato::Formalizado];
        if (! in_array($contrato->estado, $estados, true) && ! $borradorDocumentado) {
            throw ValidationException::withMessages(['contrato_id' => $exigirFormalizado
                ? 'Para activar el compromiso, el contrato debe estar formalizado o tener el documento contractual de su versión borrador vigente.'
                : "El contrato está «{$contrato->estado->etiqueta()}»: no admite compromisos nuevos."]);
        }
        if (strtoupper((string) $contrato->moneda) !== (string) $presupuesto->moneda->codigo) {
            throw ValidationException::withMessages(['contrato_id' => "La moneda del contrato ({$contrato->moneda}) no coincide con la del presupuesto ({$presupuesto->moneda->codigo}): no se aplican conversiones."]);
        }
        $asignado = Dinero::sumar(CompromisoPresupuestario::query()->where('contrato_id', $contrato->id)
            ->whereIn('estado', [EstadoCompromiso::Propuesto->value, EstadoCompromiso::Activo->value,
                EstadoCompromiso::Cumplido->value])
            ->when($excluir !== null, fn ($q) => $q->whereKeyNot($excluir))->lockForUpdate()->toBase()->pluck('importe_vigente'));
        $libre = Dinero::restar($contrato->valor, $asignado);
        if (Dinero::mayorQue($importe, $libre)) {
            throw ValidationException::withMessages(['contrato_id' => "El contrato ya tiene {$contrato->moneda} ".Dinero::formatear($asignado).' asignados de un valor de '
                ."{$contrato->moneda} ".Dinero::formatear($contrato->valor).'; el compromiso no puede superar el saldo contractual ('.Dinero::formatear($libre).').']);
        }

        return $contrato;
    }

    /**
     * Idempotencia de una operación sobre un compromiso: el mismo token y contenido devuelve true (ya aplicada,
     * no se escribe nada); el mismo token con otro contenido o sobre otro compromiso se rechaza.
     */
    public function yaAplicada(?string $token, string $huella, int $compromisoId): bool
    {
        $token = self::token($token);
        if ($token === null) {
            return false;
        }
        $previo = MovimientoCompromiso::query()->where('token_envio', $token)->first(['compromiso_presupuestario_id', 'huella']);
        if ($previo === null) {
            return false;
        }
        if ((int) $previo->compromiso_presupuestario_id !== $compromisoId || ! hash_equals((string) $previo->huella, $huella)) {
            throw ValidationException::withMessages(['token_envio' => 'Este formulario ya fue utilizado para otra operación. Actualiza la página.']);
        }

        return true;
    }

    public function huella(TipoMovimientoCompromiso $tipo, int $compromisoId, array $contenido = []): string
    {
        return hash('sha256', json_encode([$tipo->value, $compromisoId, $contenido], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Registra el movimiento y su evento de auditoría (identificadores, estados e importes; nunca el motivo). */
    public function movimiento(User $actor, CompromisoPresupuestario $compromiso, TipoMovimientoCompromiso $tipo, string $importe, ?int $versionId,
        ?string $motivo, ?string $token, ?string $huella, array $campos, array $valores = []): MovimientoCompromiso
    {
        $movimiento = (new MovimientoCompromiso)->forceFill([
            'compromiso_presupuestario_id' => $compromiso->id, 'tipo' => $tipo, 'importe' => $importe,
            'importe_resultante' => (string) Dinero::normalizar($compromiso->importe_vigente), 'version_presupuesto_id' => $versionId,
            'motivo' => $motivo, 'actor_id' => $actor->id, 'token_envio' => self::token($token), 'huella' => $huella, 'created_at' => now(),
        ]);
        $movimiento->save();

        $this->auditoria->registrarCompromiso($tipo->evento(), $compromiso, $actor, $campos, $valores + [
            'operacion_id' => (int) $compromiso->operacion_id, 'movimiento_id' => $movimiento->id, 'importe' => $importe,
            'importe_vigente' => (string) Dinero::normalizar($compromiso->importe_vigente), 'version_autorizada_id' => $versionId,
        ]);

        return $movimiento;
    }

    /**
     * E2.3D (P6): identificador de envío normalizado (UUID en minúsculas). En Percona la columna usa utf8mb4_unicode_ci
     * (sin distinguir mayúsculas) y en SQLite se compara por bytes: normalizado, el mismo envío se reconoce igual en
     * ambos motores y nunca se guardan dos grafías del mismo UUID.
     */
    public static function token(?string $token): ?string
    {
        return $token === null ? null : strtolower($token);
    }

    public static function motivo(?string $motivo): string
    {
        $motivo = trim((string) $motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo (al menos 5 caracteres).']);
        }

        return $motivo;
    }

    public static function importe(mixed $valor, string $campo = 'importe'): string
    {
        return Dinero::monto($valor) ?? throw ValidationException::withMessages([$campo => 'Indica un importe mayor que cero, con hasta 13 enteros y 2 decimales (usa punto decimal, sin separadores de miles).']);
    }
}
