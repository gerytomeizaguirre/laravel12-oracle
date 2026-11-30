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
        'areas.consultar' => 'Consultar las áreas de su alcance',
        'areas.administrar' => 'Administrar áreas, responsables y supervisores',
        'procesos.consultar' => 'Consultar procesos y subáreas con acceso explícito',
        'procesos.administrar' => 'Administrar procesos, subáreas y sus accesos',
        'activos.consultar' => 'Consultar activos y equipos de procesos con acceso explícito',
        'activos.administrar' => 'Administrar tipos de activo, su aplicabilidad y los activos',
        'catalogo.consultar' => 'Consultar plantillas del catálogo de actividades aplicables a procesos con acceso explícito',
        'catalogo.administrar' => 'Administrar el catálogo de actividades, sus versiones, periodicidad y aplicabilidad',
        'operaciones.consultar' => 'Consultar las operaciones de su alcance',
        'operaciones.gestionar' => 'Crear, planificar y cerrar operaciones (Supervisor: en sus áreas a cargo)',
        'operaciones.autorizar' => 'Decidir autorizaciones técnicas de órdenes, solo con designación explícita como aprobador del área',
        'actividades.consultar' => 'Consultar las actividades y tareas de su alcance',
        'actividades.gestionar' => 'Crear, asignar, editar y cancelar actividades y tareas (Supervisor: en sus áreas a cargo)',
        'actividades.ejecutar' => 'Actualizar avance, completar tareas y aportar notas y evidencias de sus actividades',
        'recursos.consultar' => 'Consultar los recursos y reservas de su alcance',
        'recursos.gestionar' => 'Registrar recursos, reservar, entregar, liberar y cancelar reservas (Supervisor: en sus áreas a cargo)',
        'mantenimiento.consultar' => 'Consultar planes de mantenimiento preventivo de procesos con acceso explícito',
        'mantenimiento.gestionar' => 'Crear, editar, activar y desactivar planes preventivos (Supervisor: procesos asignados de sus áreas a cargo)',
        'tickets.consultar' => 'Consultar tickets del alcance autorizado',
        'tickets.registrar' => 'Reportar fallas o solicitudes en procesos autorizados',
        'tickets.gestionar' => 'Clasificar y asignar tickets del área y proceso autorizados',
        'tickets.atender' => 'Iniciar atención y registrar actuaciones en tickets asignados',
        'tickets.supervisar' => 'Registrar observaciones en tickets del área y proceso autorizados',
        'proyectos.consultar' => 'Consultar proyectos del alcance autorizado (Operador: solo los que coordina)',
        'proyectos.gestionar' => 'Registrar proyectos y editar su alcance mientras la orden central está en borrador (Supervisor: en sus áreas a cargo)',
        'proveedores.consultar' => 'Consultar el catálogo institucional de proveedores',
        'proveedores.gestionar' => 'Registrar y mantener proveedores institucionales',
        'contratos.consultar' => 'Consultar contratos de proyectos dentro del alcance',
        'contratos.gestionar' => 'Registrar y mantener contratos de proyectos autorizados',
        'presupuestos.consultar' => 'Consultar presupuestos de las órdenes de su alcance',
        'presupuestos.gestionar' => 'Preparar, versionar y presentar presupuestos de órdenes (Supervisor: en sus áreas a cargo)',
        'presupuestos.administrar' => 'Administrar monedas y categorías presupuestarias',
        // Fase 5 (mejora 2): inspecciones dinámicas. Reglas provisionales pendientes de ratificar.
        'inspecciones.consultar' => 'Consultar inspecciones de procesos con acceso explícito (Operador: las propias)',
        'inspecciones.registrar' => 'Registrar y confirmar inspecciones en procesos con acceso explícito',
        'inspecciones.administrar' => 'Administrar plantillas de inspección y sus versiones',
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
            // El alcance concreto de cada rol se aplica en Area::scopeVisiblePara y Operacion::scopeVisiblePara.
            'perfil.ver', 'perfil.actualizar', 'perfil.contrasena', 'areas.consultar', 'operaciones.consultar', 'actividades.consultar',
            'recursos.consultar', 'procesos.consultar', 'activos.consultar', 'catalogo.consultar', 'mantenimiento.consultar',
            'tickets.consultar', 'proyectos.consultar' => true,
            'tickets.registrar' => $this !== self::Auditor,
            'proveedores.consultar', 'contratos.consultar' => $this !== self::Operador,
            'proveedores.gestionar' => $this === self::Administrador,
            'tickets.gestionar' => $this === self::Administrador || $this === self::Supervisor,
            'tickets.atender' => $this === self::Operador,
            'tickets.supervisar' => $this === self::Administrador || $this === self::Supervisor,
            'usuarios.administrar', 'areas.administrar', 'procesos.administrar', 'activos.administrar',
            'catalogo.administrar' => $this === self::Administrador,
            'operaciones.gestionar', 'actividades.gestionar', 'recursos.gestionar',
            'mantenimiento.gestionar', 'proyectos.gestionar', 'contratos.gestionar' => $this === self::Administrador || $this === self::Supervisor,
            // M10.1: el Operador no consulta importes (regla restrictiva pendiente de ratificar, D-05). Aprobar no es
            // un permiso propio: reutiliza operaciones.autorizar con designación explícita (OperacionPolicy).
            'presupuestos.consultar' => $this !== self::Operador,
            // D-04: ser Administrador no concede gestión económica; la designación se valida por orden.
            'presupuestos.gestionar' => $this === self::Supervisor,
            'presupuestos.administrar' => $this === self::Administrador,
            // M5.3: el permiso habilita la capacidad, pero solo se ejerce con designación explícita en el área
            // (OperacionPolicy::decidirAutorizacion). Ser Administrador no concede aprobación (ARQUITECTURA §7).
            'operaciones.autorizar' => $this === self::Supervisor,
            // El alcance (solo sus actividades) se aplica en ActividadPolicy.
            'actividades.ejecutar' => $this === self::Operador,
            // Fase 5: quien inspecciona trabaja en el proceso; Administrador y Auditor no registran inspecciones.
            'inspecciones.consultar' => true,
            'inspecciones.registrar' => $this === self::Supervisor || $this === self::Operador,
            'inspecciones.administrar' => $this === self::Administrador,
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
