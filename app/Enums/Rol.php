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
        'operaciones.gestionar' => 'Crear, planificar y cerrar operaciones en sus áreas a cargo (solo Supervisor; B-30)',
        'operaciones.autorizar' => 'Decidir autorizaciones técnicas de órdenes, solo con designación explícita como aprobador del área',
        'actividades.consultar' => 'Consultar las actividades y tareas de su alcance',
        'actividades.gestionar' => 'Crear, asignar, editar y cancelar actividades y tareas en sus áreas a cargo (solo Supervisor; B-30)',
        'actividades.ejecutar' => 'Actualizar avance, completar tareas y aportar notas y evidencias de sus actividades',
        'recursos.consultar' => 'Consultar los recursos y reservas de su alcance',
        'recursos.gestionar' => 'Registrar y mantener recursos, reservar, entregar, liberar y cancelar reservas (solo Supervisor: en sus áreas a cargo; B-30)',
        'recursos.custodia' => 'Asignar o cambiar el área custodia de un recurso, como acto administrativo (solo Administrador; D-12 §3.4)',
        'mantenimiento.consultar' => 'Consultar planes de mantenimiento preventivo de procesos con acceso explícito',
        'mantenimiento.gestionar' => 'Crear, editar, activar y desactivar planes preventivos (solo Supervisor: procesos asignados de sus áreas a cargo; B-30)',
        'tickets.consultar' => 'Consultar tickets del alcance autorizado',
        'tickets.registrar' => 'Reportar fallas o solicitudes en procesos autorizados',
        'tickets.gestionar' => 'Clasificar y asignar tickets del área y proceso autorizados (solo Supervisor; B-22)',
        'tickets.atender' => 'Iniciar atención y registrar actuaciones en tickets asignados',
        'tickets.supervisar' => 'Registrar observaciones en tickets del área y proceso autorizados (solo Supervisor; B-22)',
        'proyectos.consultar' => 'Consultar proyectos del alcance autorizado (Operador: solo los que coordina)',
        'proyectos.gestionar' => 'Registrar proyectos, editar su alcance y planificarlos mientras la orden central está en borrador (solo Supervisor: en sus áreas a cargo; B-30)',
        'proveedores.consultar' => 'Consultar el catálogo institucional de proveedores',
        'proveedores.gestionar' => 'Registrar y mantener proveedores institucionales',
        'proveedores.regularizar' => 'Asignar área y proceso a proveedores históricos sin alcance, como acto administrativo (solo Administrador; B-31)',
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
            'proveedores.gestionar' => $this === self::Supervisor,
            // B-31 (opción B): acto administrativo de alcance; no concede tipo, homologación ni consulta de la ficha.
            'proveedores.regularizar' => $this === self::Administrador,
            // B-22 (D-07 §4.4.1, A-03): el triage y la observación de supervisión son del Supervisor del proceso; el
            // Administrador conserva la consulta (tickets.consultar).
            'tickets.gestionar' => $this === self::Supervisor,
            'tickets.atender' => $this === self::Operador,
            'tickets.supervisar' => $this === self::Supervisor,
            'usuarios.administrar', 'areas.administrar', 'procesos.administrar', 'activos.administrar',
            'catalogo.administrar' => $this === self::Administrador,
            // B-30 (D-02 §2.4, A-03): gestionar órdenes, actividades y tareas es operativo; el Administrador las consulta.
            'operaciones.gestionar', 'actividades.gestionar' => $this === self::Supervisor,
            // B-30 / D-12 §3.4 (decisión 5): registrar recursos físicos, definir planes preventivos, planificar proyectos y
            // mantener contratos son actos operativos o contractuales del Supervisor de su alcance. El Administrador conserva
            // solo la asignación del área custodia de M9 (recursos.custodia), como acto administrativo.
            'recursos.gestionar', 'mantenimiento.gestionar', 'proyectos.gestionar', 'contratos.gestionar' => $this === self::Supervisor,
            'recursos.custodia' => $this === self::Administrador,
            // M10.1/B-23: ni el Operador ni el Administrador consultan expedientes económicos por su rol.
            // Aprobar exige la facultad expresa y la independencia comprobadas por OperacionPolicy.
            'presupuestos.consultar' => $this === self::Supervisor || $this === self::Auditor,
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
