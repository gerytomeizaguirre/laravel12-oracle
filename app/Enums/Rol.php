<?php

namespace App\Enums;

enum Rol: string
{
    case Administrador = 'administrador';
    case Supervisor = 'supervisor';
    case Operador = 'operador';
    case Auditor = 'auditor';

    /** Permisos implementados hasta ahora, con su descripción para la interfaz. */
    public const PERMISOS = [
        'perfil.ver' => 'Consultar su perfil',
        'perfil.actualizar' => 'Actualizar sus datos de contacto',
        'perfil.contrasena' => 'Cambiar su contraseña',
        'usuarios.administrar' => 'Administrar usuarios, roles y estado de cuentas',
    ];

    public function etiqueta(): string
    {
        return ucfirst($this->value);
    }

    public function descripcion(): string
    {
        return match ($this) {
            self::Administrador => 'Administra usuarios, roles, catálogos y configuración global.',
            self::Supervisor => 'Planifica, asigna y supervisa operaciones de sus áreas a cargo.',
            self::Operador => 'Ejecuta actividades, registra avances y reporta incidencias.',
            self::Auditor => 'Consulta registros e informes sin modificar datos de negocio.',
        };
    }

    public function permite(string $permiso): bool
    {
        return match ($permiso) {
            'perfil.ver', 'perfil.actualizar', 'perfil.contrasena' => true,
            'usuarios.administrar' => $this === self::Administrador,
            default => false,
        };
    }

    /** @return array<string, string> */
    public function permisos(): array
    {
        return array_filter(self::PERMISOS, fn (string $permiso) => $this->permite($permiso), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }
}
