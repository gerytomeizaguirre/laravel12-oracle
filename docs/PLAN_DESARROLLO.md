# SIGO — Plan de transición y desarrollo incremental

**Fecha:** 24/11/2026  
**Estado:** propuesta para acordar con asesor. Sustituye el plan previo de cuatro semanas/25 pantallas, que ya no cubre mantenimiento, contratación y finanzas.

## 1. Principios de ejecución

- Preservar producción `main`, Oracle Cloud, Dploy, backups y SQLite local ya poblado durante rediseño.
- M1–M4 del SIGO anterior son base funcional, no deben reimplementarse innecesariamente.
- M5 anterior tiene modificaciones locales sin commit; no descartar ni trasladar a la rama nueva a ciegas.
- El alcance de 11 módulos no es equivalente a los antiguos números M1–M8. Usar **nombres** en discusiones con Codex para evitar ambigüedad.
- Ejecutar migraciones solamente con autorización expresa del responsable y respaldo previo. Hacer primero pruebas aisladas en memoria, y después en Percona 8.4 aislado para dependencias SQL.
- Los datos de ejemplo 8 procesos, 43 tipos de activos y 345 actividades sirven para ensayo de importación, nunca catálogos obligatorios.
- No prometer cuatro semanas sin estimar el rediseño y resolver decisiones críticas.

## 2. Preservación de ramas y documentos

**Commit estable informado en `feature/sigo`:** `87c949b` (M4). Verificar con Git antes de usarlo: la rama podría haber avanzado.

**Método seguro para separar trabajo sin tocar el árbol de M5 en Windows (opcional):**

```powershell
cd C:\Docker_php8\SIGO
# Inspeccionar antes de actuar; NO ejecutar reset/clean ni cambiar rama sobre cambios M5
 git status --short
 git log -1 --oneline
# Crear un worktree independiente desde el commit estable ya verificado
 git worktree add -b feature/sigo-reestructuracion ..\SIGO-reestructuracion 87c949b
# En la carpeta separada copiar exclusivamente docs/ desde este paquete y revisarlos
```

El comando propuesto requiere que no exista previamente la rama ni la carpeta de destino. También se puede conservar el trabajo actual y pedir a Codex que sugiera estrategia de rama; **no efectuar stash ni commits de WIP sin revisión de secretos y de archivos incluidos**. En ningún caso subir `.env`, SQLite, tokens, documentos de prueba sensibles ni los HTML/PNG originales de Stitch a Git.

## 3. Entregas por dependencia (sin plazos no sustentados)

| Etapa | Nombre | Resultado verificable | Dependencias |
|---|---|---|---|
| D0 | Aprobación y prototipos | Arquitectura, 103 RF, decisiones abiertas, maquetas UX-01–52 revisadas por bloques. | Asesor |
| D1 | Procesos/subáreas dinámicos | Alta de proceso sin deploy, filtros dependientes, inactivos solo en historial. | M1/M2 previos |
| D2 | Activos físicos y plantillas | Tipo/activo individual, ficha, lectura y catálogo con periodicidad estructurada. | D1 |
| D3 | Inicio «¿Qué va a trabajar hoy?» | Proceso → subárea opcional → activo opcional → actividad → acción; sin datos hardcoded. | D1–D2 |
| D4 | Órdenes y autorizaciones | Adaptar `operaciones`/`actividades`, presupuesto estimado, aprobación, corrección y recepción. | D3 y reglas aprobadas |
| D5 | Mantenimiento y tickets | Plan periódico idempotente, preventivo, correctivo desde ticket e historial por activo. | D2–D4 |
| D6 | Proyectos y contratación | Modalidad interna/externa/mixta real, contratos, hitos, entregables y recepción. | D4 |
| D7 | Economía operativa | Presupuesto aprobado, compromisos, gastos, pagos y conciliación, sin doble conteo. | D4, D6 |
| D8 | Recursos y reservas | Recuperar M5 antiguo revisado, cancelar/límites y concurrencia Percona real. | D4–D7 |
| D9 | Dashboard, reportes y transversales | Indicadores, PDF/XLSX, notificaciones internas, vista de auditoría, permisos. | D5–D8 |
| D10 | Pruebas integrales y publicación | Datos demo, permisos, migraciones, concurrencia, backup privado, deploy controlado. | Todo |

Una secuencia académica mínima demostrable debe priorizar D1–D7 y tablero simple; no reducir controles de autorización/costo para añadir decoración visual. Si la fecha es exigente, discutir un MVP por fases con el asesor **sin excluir los conceptos explícitos del caso**.

## 4. Pruebas de aceptación por fase

- **Configurar:** crear proceso/subárea/activo/plantilla desde UI; los selectores se actualizan sin cambio de código.
- **Navegar:** omitir subárea/activo cuando no aplican, y filtrar correctamente por proceso, permisos y estado.
- **Programar:** frecuencia semanal y por horas de uso; duplicado por doble ejecución de scheduler se rechaza.
- **Autorizar:** una orden sin aprobación requerida no inicia; devolución y nueva aprobación dejan historial.
- **Ejecutar:** Operador solo ve su trabajo; reprogramación documentada, evidencia privada.
- **Correctivo:** ticket genera intervención y conserva el enlace al activo y costo final.
- **Mixto:** proyecto con actor interno y proveedor; contrato y entregables se atribuyen correctamente.
- **Finanzas:** presupuesto 1000, gasto 700, pagos 400+300 → costo 700 y saldo por pagar 0, no 1400.
- **Reservar:** dos reservas paralelas no superan capacidad; recursos vencidos no se liberan sin acto explícito.
- **Cerrar:** recepción conforme, actividad terminada, reservas liberadas, incidencias atendidas y cierre financiero según política; cierre prematuro rechazado.
- **Consultar:** dashboard/Excel/PDF concuerdan con BD y con el alcance de usuario.

## 5. Fases técnicas de migración

1. Fotografiar esquema y filas actuales; backup SQLite consistente y privado; verificar que el árbol M5 sin commit está protegido.
2. Agregar tablas (`procesos`, `subareas`, `tipos_activo`, `activos`, `catalogo_actividades`, etc.) y FK nullable necesarias; no cambiar tablas antiguas destructivamente.
3. Introducir datos de demo mediante seeders/CLI sobre BD aislada; evitar importación directa ciega de Excel y duplicados.
4. Crear migraciones de backfill (si se autorizan) con capacidad de reejecución, trazabilidad y rollback seguro.
5. Mantener M1–M4 regression green; revisar cambios en Policies/listados/exportaciones.
6. Validar paralelismo en Percona 8.4, collation/acento, índices y fechas con criterios idénticos a SQLite.
7. Versionar código tras revisión; no introducir la rama nueva en `main` hasta aprobar deployment y plan de recuperación.
8. Preparar directorio persistente para evidencia y documentos privados, backup/restore, SMTP o log de pruebas, scheduler y Dploy solo en etapa autorizada.

## 6. Decisiones que bloquean implementación de ciertos procesos

- Frecuencias ambiguas, combinaciones «tiempo o uso», periodicidades importadas «por definir».
- Campos/árbol requerido para subáreas, tipos de activo y ficha técnica.
- Responsables de autorización, aprobación financiera y reglas de reautorización.
- Moneda, forma de registrar gastos/pagos parciales, cierre financiero.
- Recepción conforme de mantenimiento/proyectos, política de contrataciones y garantías.
- Catálogo inicial definitivo, si lo hay; los Excel no fijan ninguno.

## 7. Definición de terminado

Cada entrega debe incluir: código/migraciones aditivos, pruebas de negocio y permisos, interfaz basada en Stitch, migración revisada/respaldada, demostración con datos ficticios, auditoría sin secretos, consistencia con el esquema y documentación RF → pantalla → prueba. **El despliegue en Oracle es una fase independiente y todavía no está autorizado por estas especificaciones.**
