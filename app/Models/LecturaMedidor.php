<?php

namespace App\Models;

use App\Enums\EstadoLectura;
use App\Enums\OrigenLectura;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * D-03 §2.3: lectura de un medidor. El valor y los instantes nunca se modifican ni se borran: una corrección crea otra
 * lectura (`corrige_lectura_id`) y la original pasa a «corregida». Solo cambian el estado y los datos de revisión.
 */
class LecturaMedidor extends Model
{
    protected $table = 'lecturas_medidor';

    protected $guarded = ['*'];

    /** Textos de las claves de revisión (la base guarda claves estables). */
    public const MOTIVOS = [
        'atraso' => 'Registrada más tarde que el plazo de revisión desde la medición.',
        'posterior_menor' => 'Supera a una lectura posterior ya registrada del mismo medidor.',
        'ritmo_imposible' => 'El incremento de horas supera el tiempo real transcurrido desde la lectura anterior.',
        'mismo_instante' => 'Existe otra lectura válida con el mismo instante de medición y distinto valor.',
        'revision_heredada' => 'Corrige una lectura que exigía revisión independiente: conserva esa obligación.',
    ];

    private const INMUTABLES = ['medidor_id', 'activo_id', 'valor', 'valor_equivalente', 'medido_at', 'registrado_at', 'registrado_por_id',
        'origen', 'operacion_id', 'intervencion_mantenimiento_id', 'corrige_lectura_id', 'motivo_correccion', 'observaciones', 'token_envio', 'huella_envio'];

    protected static function booted(): void
    {
        static::updating(function (self $lectura) {
            if ($lectura->isDirty(self::INMUTABLES)) {
                throw new LogicException('El valor y los datos de origen de una lectura son inmutables: registra una corrección.');
            }
        });
        static::deleting(fn () => throw new LogicException('Las lecturas no se eliminan.'));
    }

    protected function casts(): array
    {
        return [
            'estado' => EstadoLectura::class,
            'origen' => OrigenLectura::class,
            'valor' => 'decimal:3',
            'valor_equivalente' => 'decimal:3',
            'medido_at' => 'datetime',
            'registrado_at' => 'datetime',
            'revisada_at' => 'datetime',
            'efectos_at' => 'datetime',
            'motivos_revision' => 'array',
        ];
    }

    /** @return BelongsTo<Medidor, $this> */
    public function medidor(): BelongsTo
    {
        return $this->belongsTo(Medidor::class);
    }

    /** @return BelongsTo<Activo, $this> */
    public function activoMedido(): BelongsTo
    {
        return $this->belongsTo(Activo::class, 'activo_id');
    }

    /** @return BelongsTo<User, $this> */
    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por_id');
    }

    /** @return BelongsTo<User, $this> */
    public function revisadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisada_por_id');
    }

    /** @return BelongsTo<LecturaMedidor, $this> */
    public function corrige(): BelongsTo
    {
        return $this->belongsTo(LecturaMedidor::class, 'corrige_lectura_id');
    }

    /** @return HasOne<LecturaMedidor, $this> */
    public function correccion(): HasOne
    {
        return $this->hasOne(LecturaMedidor::class, 'corrige_lectura_id');
    }

    /** @return list<string> */
    public function textosMotivos(): array
    {
        return array_values(array_map(fn ($c) => self::MOTIVOS[$c] ?? 'Revisión requerida.', $this->motivos_revision ?? []));
    }

    /** Atraso entre medición y registro, en horas enteras. */
    public function horasAtraso(): int
    {
        return (int) floor($this->medido_at->diffInMinutes($this->registrado_at) / 60);
    }
}
