<?php

namespace App\Enums;

/**
 * B-31 (D-06 §2.3–2.4, A-06): tipo explícito del proveedor. Se elige al registrarlo; nunca se deduce de la razón
 * social ni de otros datos. Los proveedores anteriores a D-06 pueden no tenerlo (null): se muestran «sin tipo
 * registrado» y no se les asigna uno automáticamente. Ningún tipo crea cuentas de acceso ni roles.
 */
enum TipoProveedor: string
{
    case Persona = 'persona';
    case Empresa = 'empresa';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Persona => 'Persona individual',
            self::Empresa => 'Empresa',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
