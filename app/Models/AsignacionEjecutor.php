<?php

namespace App\Models;

use App\Casts\FechaCalendario;
use App\Enums\TipoEjecucion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * M8.3: quién debe ejecutar un entregable. Interna: usuario institucional. Externa: proveedor parte de un contrato del
 * mismo proyecto (sin inventar personas: el contrato identifica a la empresa). La fila es inmutable salvo el retiro,
 * que la desactiva conservando la historia; reasignar es retirar y crear otra.
 */
class AsignacionEjecutor extends Model
{
    protected $table = 'asignaciones_ejecutor';

    protected $fillable = [];

    private const RETIRO = ['activa', 'clave_activa', 'motivo_retiro', 'retirada_por_id', 'retirada_at', 'updated_at'];

    protected static function booted(): void
    {
        static::saving(function (self $asignacion): void {
            // Misma regla que la base (CHECK en MySQL/Percona, disparadores en SQLite): nunca se mezclan usuario interno y proveedor externo.
            $interna = $asignacion->tipo === TipoEjecucion::Interna;
            $valida = $interna
                ? $asignacion->usuario_id !== null && $asignacion->proveedor_id === null && $asignacion->contrato_id === null
                : $asignacion->usuario_id === null && $asignacion->proveedor_id !== null && $asignacion->contrato_id !== null;
            if (! $valida) {
                throw new LogicException('Una asignación interna identifica solo a un usuario; una externa, solo a un proveedor con su contrato.');
            }
        });
        static::updating(function (self $asignacion): void {
            if (array_diff(array_keys($asignacion->getDirty()), self::RETIRO) !== [] || $asignacion->getRawOriginal('activa') == false) {
                throw new LogicException('Las asignaciones no se modifican: se retiran y, si corresponde, se registra otra.');
            }
        });
        static::deleting(fn () => throw new LogicException('Las asignaciones se conservan para su historial.'));
    }

    protected function casts(): array
    {
        return [
            'tipo' => TipoEjecucion::class, 'activa' => 'boolean', 'retirada_at' => 'datetime',
            'fecha_inicio' => FechaCalendario::class, 'fecha_fin' => FechaCalendario::class,
        ];
    }

    public static function clave(EntregableProyecto|int $entregable, TipoEjecucion $tipo, int $ejecutorId, ?int $contratoId = null): string
    {
        $id = $entregable instanceof EntregableProyecto ? $entregable->id : $entregable;

        return $tipo === TipoEjecucion::Interna ? "e{$id}:u{$ejecutorId}" : "e{$id}:p{$ejecutorId}:c{$contratoId}";
    }

    public function entregable(): BelongsTo
    {
        return $this->belongsTo(EntregableProyecto::class, 'entregable_id');
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por_id');
    }

    public function ejecutor(): string
    {
        return $this->tipo === TipoEjecucion::Interna
            ? (string) $this->usuario?->name
            : $this->proveedor?->razon_social.' · '.$this->contrato?->codigo;
    }
}
