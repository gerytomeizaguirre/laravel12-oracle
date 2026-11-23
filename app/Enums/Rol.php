<?php

namespace App\Enums;

enum Rol: string
{
    case Administrador = 'administrador';
    case Supervisor = 'supervisor';
    case Operador = 'operador';
    case Auditor = 'auditor';

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }

    public function permite(string $permiso): bool
    {
        return match ($permiso) {
            'perfil.ver', 'perfil.actualizar', 'perfil.contrasena' => true,
            'usuarios.administrar' => $this === self::Administrador,
            default => false,
        };
    }
}
