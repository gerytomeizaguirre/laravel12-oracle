<?php

/*
 * Ajustes temporales para la revisión del asesor. No son decisiones institucionales: B-30 reserva la gestión de tareas,
 * mantenimientos y proyectos al Supervisor del área, y B-23 y las facultades contractuales reservan contratos y
 * proveedores al gestor designado. Mientras un valor sea true, el Administrador activo también puede gestionar ese
 * módulo desde la interfaz, con auditoría a su nombre. Poner false para volver a la regla aprobada.
 */
return [
    'administrador_gestiona_tareas' => true,
    'administrador_gestiona_mantenimientos' => true,
    // Incluye la orden central del proyecto (crearla y editarla mientras esté en borrador).
    'administrador_gestiona_proyectos' => true,
    // Contratos y proveedores: el Administrador actúa como gestor y responsable contractual y ve los valores.
    'administrador_gestiona_contratacion' => true,
    // Inventario de consumo: registrar materiales, entradas, ajustes y mínimos (D-31 reserva la custodia al Supervisor).
    'administrador_gestiona_inventario' => true,
];
