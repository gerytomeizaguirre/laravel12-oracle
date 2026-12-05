<?php

namespace App\Enums;

/** Documentos del activo: clase del archivo. La garantía y el certificado pueden tener vencimiento. */
enum TipoDocumentoActivo: string
{
    case Garantia = 'garantia';
    case Manual = 'manual';
    case FichaTecnica = 'ficha_tecnica';
    case Certificado = 'certificado';
    case Plano = 'plano';
    case Otro = 'otro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Garantia => 'Garantía',
            self::Manual => 'Manual',
            self::FichaTecnica => 'Ficha técnica',
            self::Certificado => 'Certificado',
            self::Plano => 'Plano',
            self::Otro => 'Otro',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
