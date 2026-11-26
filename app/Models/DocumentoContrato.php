<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DocumentoContrato extends Model
{
    protected $table = 'documentos_contrato';

    public const DISCO = 'privado';

    public $timestamps = false;

    protected $fillable = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El documento histórico no se modifica.'));
        static::deleting(fn () => throw new LogicException('El documento histórico no se elimina.'));
    }

    public function contrato(): BelongsTo
    {
        return $this->belongsTo(Contrato::class);
    }
}
