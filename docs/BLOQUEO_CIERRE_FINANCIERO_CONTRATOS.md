# Bloqueo del cierre financiero en órdenes con contratos

Fecha: 2026-12-04. Rama `feature/sigo-11-fase6-integracion`, HEAD `a083960` con cambios locales de las Etapas 1–3 sin commit.
Evidencia obtenida en un piloto local (SQLite aislado fuera del repositorio); no se consultó ni modificó `sigo-pruebas`, `sigo`
ni Oracle Cloud. Este documento describe el comportamiento observado; no cambia decisiones. La única corrección de código
derivada (consulta D-26, sección 4) está en el commit `bfff9d1`.

## 1. Resumen

Una orden central de proyecto **externo o mixto** no puede pasar a «Finalizada» con el código actual. La finalización exige un
cierre financiero M10 confirmado, y la conciliación económica marca la comprobación «Contratos» como **Bloqueado** siempre que la
orden tenga al menos un contrato vinculado. El bloqueo es intencionado: depende de decisiones institucionales no ratificadas
(D-05 sobre verificación formal de extinción de obligaciones; D-17, D-18, D-26 y D-27 sobre autoridad y actos contractuales).
Ninguna vía oficial de la aplicación lo levanta, y el piloto no intentó eludirlo.

Las órdenes sin contratos (proyectos internos, mantenimientos) no se ven afectadas por esta comprobación.

## 2. Cadena del bloqueo en el código

1. `CambiarEstadoOperacion` (`app/Actions/Operaciones/CambiarEstadoOperacion.php:96`) llama a `VerificarCierreOperacion::verificar`
   antes de pasar a `Finalizada`.
2. `VerificarCierreOperacion::incumplimientos` (`app/Actions/Operaciones/VerificarCierreOperacion.php:29`) exige la recepción técnica
   conforme y el cierre financiero confirmado por un conciliador designado e independiente.
3. La solicitud de cierre financiero solo se ofrece cuando la conciliación no tiene comprobaciones bloqueadas. La conciliación
   (`app/Queries/Presupuestos/ConciliacionEconomica.php`) produce dos bloqueos en una orden con contrato:
   - **Contratos** — `contratos()` (línea 480) devuelve `Bloqueado` para cualquier colección no vacía: «Cierre financiero pendiente
     de resolución contractual. El estado administrativo y un saldo de pago en cero no acreditan por sí solos que toda obligación
     esté extinguida; D-05 debe definir la verificación formal.» No hay condición que lo resuelva.
   - **Cobertura presupuestaria** — `cobertura()` (línea 353) bloquea cuando no hay presupuesto y existen «movimientos»; la llamada
     de la línea 261 cuenta un contrato como movimiento aunque no haya compromisos, gastos ni pagos. Este bloqueo sí es resoluble
     (presupuesto aprobado y compromiso del contrato), pero no basta por el punto anterior.
4. Confirmar el cierre (`OperacionPolicy::decidirCierreFinanciero`, `app/Policies/OperacionPolicy.php:301`) requiere una designación
   económica ordinaria de **conciliador**; el Administrador y el aprobador técnico no la tienen por su rol (no aplica la excepción
   de revisión que sí existe para facultades contractuales).

## 3. Escenario reproducido

Proyecto `PRY-2026-00006` (orden `OP-2026-00006`, área DEMO-C, proceso DEMO-OBRAS), modalidad **mixta**, todo por la interfaz y
las acciones oficiales con sesiones reales:

| Paso | Resultado |
|---|---|
| Justificación mixta, homologación del proveedor PRV-000001 y contrato `CTR-000009` (80 000 GTQ, formalizado, sin garantía) | Requisitos M8 cumplidos |
| Actividad M5, hito H01 con entregable interno (H01-E01) y externo (H01-E02) asignado por el contrato | Planificada |
| Autorización técnica (solicitada por el supervisor, aprobada por el aprobador del área) | Aprobada, huella vigente |
| Ejecución: tarea vinculada completada, actividad al 100 % y completada | Correcto |
| Presentación y verificación independiente de ambos entregables | Conformes |
| Recepción técnica M5 n.º 1 | Conforme; orden en «En revisión» |
| Designaciones económicas: gestor (supervisor del área) y conciliador (aprobador) | Registradas |
| Evaluación de la conciliación | **Bloqueado** |

Comprobaciones de la evaluación guardada:

| Comprobación | Estado |
|---|---|
| Cobertura presupuestaria | Bloqueado (contrato sin presupuesto) |
| Moneda, compromisos, gastos, pagos, evidencias | No aplica |
| **Contratos** | **Bloqueado** (resolución contractual pendiente, D-05) |
| Estado técnico | Correcto (recepción conforme vigente) |
| Autorización del cierre | Pendiente |

Incumplimiento que queda para finalizar: «Control financiero (M10): falta el cierre financiero confirmado por un conciliador
designado e independiente».

La orden queda en **En revisión** de forma indefinida. Desde ahí solo puede volver a ejecución o cancelarse.

## 4. Hallazgo adicional en la consulta D-26 (informativa)

La consulta `ObligacionesContractuales` (`app/Queries/Proyectos/ObligacionesContractuales.php`) es solo informativa y no cambia la
comprobación «Contratos». Aun así, en el piloto devolvió `decisiones_m8` vacío y el motivo «D-17: no hay conformidad M8
inequívoca de entregables para este contrato y versión», aunque H01-E02 fue declarado conforme sobre la versión vigente del contrato.

Causa (código anterior a `bfff9d1`): `conformidadesM8()` (línea 98) exige a la vez que la presentación sea de la versión con firma verificada
(`max(version_contrato)` de las verificaciones, línea 100) y de la versión actual del contrato (línea 117). Al formalizar,
`GestionContratos::cambiarEstado` registra la verificación de firma sobre la versión preparada (línea 192) e incrementa después la
versión del contrato (línea 203). En el piloto: verificación en la versión 1, contrato y presentación en la versión 2. Con ese
orden, ninguna presentación posterior a la formalización puede cumplir ambas igualdades.

Impacto: solo la información mostrada en «Obligaciones contractuales (consulta D-26)». No es la causa del bloqueo.

**Corregido en `bfff9d1` (2026-12-04).** `conformidadesM8()` toma como versión formalizada la siguiente a la de la verificación
de firma (`max(version_contrato) + 1`), la misma convención que `Contrato::acreditado()`. Pruebas:

- Nueva `RecepcionGarantiasM84Test::test_d26_reconoce_conformidad_m8_sobre_la_version_formalizada_por_el_flujo_real`: formaliza
  con `GestionContratos`, presenta y verifica por HTTP; fallaba antes de la corrección y pasa después.
- `ObligacionesContractualesD17D27Test` e `IntegracionContratosCierreFase6Test` insertaban la verificación sobre la versión actual,
  un estado que la formalización real no produce; ahora la registran sobre la versión preparada (y su fila en `versiones_contrato`).

Con la corrección, el piloto muestra la decisión de H01-E02 y desaparece el motivo D-17. La comprobación «Contratos» de la
conciliación sigue bloqueada: la consulta es informativa y D-17, D-18, D-26 y D-27 siguen sin ratificar.

## 5. Qué haría falta para cerrar una orden con contrato

- Ratificar D-05 (verificación formal de que las obligaciones contractuales están extinguidas) y D-17, D-18, D-26 y D-27
  (autoridad de conformidad contractual, actos extintivos y declaración de ausencia de obligaciones). Véanse
  `docs/AVANCE_D17_D18_D26_D27.md` y `docs/DISENO_PENDIENTES_B06_B08.md` §11–§12.
- Implementar después la condición que sustituya el `Bloqueado` incondicional de `ConciliacionEconomica::contratos()`.
- Para cada orden: presupuesto aprobado y compromiso activo que cubra el contrato (también lo exige `GestionContratos` al
  formalizar cuando existe presupuesto), y designaciones económicas de gestor y conciliador distintos.

Mientras tanto, los proyectos externos y mixtos pueden ejecutarse, recibirse técnicamente y quedar en revisión, pero no finalizar.

## 6. Evidencia local

Fuera del repositorio, en el directorio local del piloto `SIGO-local\` (no versionado):

- `sigo-local.sqlite`: estado actual del piloto (orden en revisión, conciliación bloqueada).
- `respaldos\sigo-local.piloto-mixto-en-revision-designaciones-20261204.sqlite`: copia de ese estado.
- `respaldos\`: un respaldo antes y después de cada paso del piloto (contrato, planificación, autorización, ejecución,
  entregables, recepción y designaciones).
- `archivos\`: documentos privados del piloto; todos son PDF ficticios marcados «SIN VALIDEZ JURÍDICA NI FIRMA REAL».

Auditoría relevante en esa base: `operacion.recepcion_solicitada` (#243), `operacion.recepcion_decidida` (#246),
`usuario.designacion_economica_designada` (#249, #250) y `conciliacion.evaluada` (#253).

## 7. Límites

- Comprobado en SQLite local con datos de demostración; no certificado en Percona 8.4 ni en `sigo-pruebas`.
- Las referencias de línea corresponden al árbol de trabajo de la fecha; las pruebas ejecutadas se citan en la sección 4.
- La única corrección de código es la de la sección 4; no se modificaron migraciones ni configuración.
