# Avance B-09 / D-06 integrado en Fase 6

Estado: integrado localmente con B-06/B-07 y validado con SQLite temporal; pendiente de ratificación normativa y certificación Percona 8.4. No se ha desplegado ni ejecutado la migración sobre datos persistentes.

## Circuito implementado

- El Administrador asigna o revoca designaciones contractuales de Gestor y Responsable a Supervisores activos, con área, proceso opcional explícito, vigencia, motivo e historial. Una designación de área solo opera sobre procesos efectivamente asignados; el ámbito vacío no confiere acceso global. La pérdida de rol, área o proceso revoca la facultad.
- El Gestor clasifica al proveedor como persona o empresa, registra evidencia privada y solicita homologación para procesos expresos. El Responsable designado para **cada** proceso decide con motivo. La misma persona que preparó el expediente no decide. La homologación corresponde a una versión del proveedor y caduca al cambiarla. Los proveedores históricos no se homologan por migración.
- El Gestor prepara contratos, versiones y documentos. El Responsable independiente formaliza la versión vigente tras comprobar partes activas y homologadas en el proceso de la orden, vigencia, documento de esa versión, verificación humana de firmas y huella SHA-256 del archivo privado. Si el contrato exige garantía, debe existir una garantía documentada, vigente y preparada por otra persona para esa versión. Cada adenda vuelve a borrador y exige nueva formalización; las verificaciones anteriores permanecen.
- La consulta del Auditor se limita a expedientes de sus procesos asignados conforme a B-01. Las descargas del proveedor tienen autorización separada y no se exponen los ámbitos de homologación ajenos en la ficha. El Administrador conserva consulta y gestión de designaciones, sin actos contractuales operativos.
- Las Actions contractuales bloquean modificaciones cuando existe un cierre financiero confirmado de la orden. El estado contractual no libera compromisos, no confirma recepciones técnicas y no acredita pagos ni extinción económica.

## Persistencia e integración

La migración aditiva `2028_03_02_000001_contratacion_independiente_d06.php` agrega designaciones y eventos, evidencia de proveedor, solicitudes y alcances de homologación, tipo y ámbito de proveedor, requisito de garantía por contrato, versión contractual de garantía y verificaciones de firma. Conserva las filas históricas y rehúsa una reversión que borre historia nueva.

Para D-17/D-18/D-26/D-27, finanzas deberá consultar la **versión formalizada** y su verificación de firma, las homologaciones vigentes por proceso, la garantía exigible y las recepciones/entregables M8. Ninguna de esas señales, por separado, extingue una obligación económica. La integración deberá revalidar la fotografía bajo los bloqueos financieros existentes; esta entrega no modifica `GestionGastos`, `GestionPagos`, `TramitarSolicitudPago`, `GestionCierreFinanciero`, `CerrarCompromiso`, `AjustarCompromiso` ni `ConciliacionEconomica`.

## Ratificación y certificación pendientes

1. Documentos mínimos por tipo de proveedor y variantes legales o procedimentales. Por ahora se exige evidencia privada de la versión para aprobar, sin presumir un catálogo legal universal.
2. Competencia institucional para homologaciones multiárea; técnicamente se exige designación competente en cada proceso y alcance explícito.
3. Facultades y vigencia normativas de las designaciones contractuales; el sistema utiliza el esquema acotado acordado para desarrollo.
4. Valor institucional de la evidencia firmada; la verificación registrada y SHA-256 no certifican por sí mismos una firma electrónica avanzada.
5. Integración de conformidad contractual con B-07/B-08 y ensayos de concurrencia, restricciones y migración sobre una instancia Percona 8.4 aislada. No habilitar cierre financiero contractual por esta entrega.

Regresión local: PHPUnit completo **1,706 pruebas y 26,439 aserciones**, PHP 8.4.28, SQLite temporal. Pint y `git diff --check` satisfactorios. Los escenarios M8 heredados usan ahora actores designados o fixtures históricos explícitos, sin conceder permisos contractuales al Administrador.

## Integración local B-09 con B-06/B-07

La integración desde `SIGO-b09` partió del mismo HEAD `91f92fd` y conservó los 45 cambios financieros locales. Se incorporaron 48 archivos sin solapamiento y se combinaron `RegistrarAuditoria`, `routes/web.php` y la prueba del orden de migraciones. Las migraciones `2028_03_01_*` preceden a `2028_03_02_000001`.

El circuito contractual aporta la versión formalizada, homologaciones por proceso, documento firmado verificado con SHA-256 y garantía de la versión exigible. D-17, D-18, D-26, D-27 y B8-5 todavía necesitan reglas y controles de finanzas: estos datos no liberan compromisos, no acreditan por sí solos conformidad contractual ni habilitan el cierre financiero de una orden con contrato. GestionCierreFinanciero y la conciliación siguen con sus bloqueos actuales.

Validación integrada local: 42 pruebas dirigidas/810 aserciones, 704 pruebas de módulos/15,710 aserciones y una regresión general de **1,726 pruebas/27,147 aserciones**. Sintaxis PHP de 91 archivos y Pint sobre archivos cambiados satisfactorios. Pint global detecta un formato preexistente en la migración histórica 2027_06_01_000001_crear_vinculos_ticket_proyecto_m85.php, fuera de esta integración. No se ejecutó Percona ni migraciones persistentes.

## Consolidación local (2026-11-30)

El código y las pruebas de B-06, B-07 y B-09 quedaron en el commit `af7a616` de `feature/sigo-11-fase6-integracion`; esta documentación va en el commit siguiente. No hubo push, merge, rebase ni despliegue, ni se ejecutaron migraciones persistentes.

- **Respaldo permanente:** `C:\Docker_php8\SIGO-respaldos\integracion-b09-fase6-20261130-1443`.
  - Copia verificada del respaldo temporal: 2267 archivos idénticos por SHA-256.
  - Conserva `b09-manifest.csv` (51 archivos) y `fase6-manifest.csv` (45 archivos), ambos verificados en destino.
  - Incluye el árbol de `91f92fd`, el ensayo integrado y `MANIFIESTO-RESPALDO.sha256`.
  - Sin `.env`, credenciales, bases de datos, dependencias ni archivos ignorados.
- **Correspondencia con la versión validada:**
  - el código consolidado es el que superó la regresión integrada de 1,726 pruebas;
  - respecto del ensayo integrado solo cambian dos documentos y un fin de línea (CRLF/LF) en `HistorialMovimientosReservaE22Test.php`.

### Diferencia de aserciones entre la regresión financiera y la integrada

| Regresión | Pruebas | Aserciones |
|---|---|---|
| Solo finanzas (B-06/B-07) | 1,718 | 27,347 |
| Integrada (B-06/B-07 + B-09) | 1,726 | 27,147 |

Se ejecutó la suite completa en ambos estados con registro JUnit y se compararon prueba por prueba:
- **No desapareció ninguna prueba.** Hay 8 nuevas, las de `ContratacionIndependienteD06Test`, con 51 aserciones.
- **77 pruebas cambian su número de aserciones; el saldo neto es −251.**
- **Origen del descenso.** B-09 retira al Administrador de los actos contractuales. Por eso los ayudantes `ContextoCompromisos::nuevoProveedor()` y `nuevoContrato()` ya no crean proveedores ni contratos por HTTP como Administrador:
  - antes, cada contrato formalizado sumaba hasta cuatro aserciones de preparación (`assertSessionHasNoErrors`);
  - ahora usan *fixtures* históricos explícitos, anteriores a D-06 y sin homologación ficticia, o actores designados.
- **Pruebas afectadas por ese cambio:**
  - `IntegridadReportesTest`: −104 (13 pruebas × 2 contratos × 4);
  - `IntegridadPanelM111Test`: −72 (9 × 2 × 4);
  - `ContratosCompromisosM102Test`: −53;
  - `PreparacionBandejaM85Test`: −20;
  - `PagosM104Test`: −13; `ConciliacionM105Test`: −8;
  - `CoherenciaCompromisosM102Test`, `PagosIntegridadM104Test`, `GastosM103Test` y `FotografiaFinancieraE23C2Test`: −4 cada una;
  - en conjunto −286, que con los +35 de M8 da el saldo de −251.
- **Aumentos.** Las pruebas M8 `ContratosM82Test`, `CronogramaM83Test` y `RecepcionGarantiasM84Test` suman +35, porque ahora comprueban las designaciones y la homologación.
- **Cobertura.** No se perdió cobertura relevante: las aserciones retiradas validaban la preparación del escenario, no el comportamiento probado. El alta y la formalización de contratos por HTTP siguen cubiertas por M8 y D-06, con los actores designados correctos. Balance: 27,347 − 251 + 51 = 27,147.

### Incidencia registrada aparte: Pint global sobre una migración histórica

- `vendor/bin/pint --test` sobre todo el proyecto señala `database/migrations/2027_06_01_000001_crear_vinculos_ticket_proyecto_m85.php` (reglas `class_definition`, `single_quote`, `braces_position` y `statement_indentation`).
- **Es preexistente:** el archivo no cambia desde `d9f2daf` y la observación se reproduce en `91f92fd`.
- **Queda fuera de esta integración:** Pint sobre los archivos cambiados es satisfactorio.
- **No se modifica:** es una migración histórica. Corregir su formato requiere un encargo propio, revisado como cambio sin efecto funcional.

### Decisiones e institucionalidad que siguen abiertas

- **D-17** (conformidad contractual) y **D-18** (liberación contractual): sin implementar. El estado contractual no libera compromisos ni acredita la conformidad.
- **D-20 a D-25** (reapertura, ajustes poscierre y órdenes canceladas): sin implementar. Tras un cierre confirmado, las correcciones siguen bloqueadas.
- **D-26 y D-27** (conciliación de órdenes con contrato y declaración de «sin obligaciones imputables»): sin implementar. B8-5 mantiene su bloqueo.
- **Criterios institucionales de contratación aún no ratificados:**
  - documentos mínimos por tipo de proveedor;
  - competencia para homologaciones multiárea;
  - facultades y vigencia normativas de las designaciones;
  - valor institucional de la evidencia firmada.
- **Provisionales en finanzas:** D-11 (regla de evidencia) y la decisión técnica D-15 (`docs/DISENO_PENDIENTES_B06_B08.md` §9.3).
- **Certificaciones Percona 8.4:** pendientes para las tres migraciones nuevas.
