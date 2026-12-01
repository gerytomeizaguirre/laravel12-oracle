# SIGO 1.1 — avance local B-12 y B-15

Base: `f9dd3e9`, rama `feature/sigo-11-b12-b15`. Integrada en `feature/sigo-11-fase6-integracion` con código en `09c5b80` (`INTEGRACION_B11_B15.md`); no desplegada. B-15 sigue **PARCIAL**.

## B-12: inactivación y trabajo previo

- El área conserva el bloqueo existente por integrantes activos u órdenes no terminales. La Action vuelve a autorizar dentro de la transacción; su bitácora registra actor, momento, cambio de estado y motivo validado.
- Proceso y subárea conservan sus relaciones y datos al inactivarse. El cambio exige un motivo de 10 a 1,000 caracteres y lo conserva en auditoría. Reactivar un hijo exige que su estructura superior esté activa y no reactiva asignaciones revocadas.
- Los procesos seleccionables para nuevas altas exigen área activa. La creación de subáreas y reservas nuevas vuelve a verificar vigencia organizativa en servidor; las reservas existentes mantienen su circuito de entrega y devolución.
- La vigencia de planes preventivos reconoce el área inactiva como impedimento. La generación de órdenes ya exige área activa; no se fabrican ocurrencias retroactivas.

**Límite:** la ampliación de D-01 que pausa la generación de planes continúa pendiente de ratificación formal; el código mantiene el bloqueo seguro mientras tanto. La atención de tickets anteriores a la inactivación corresponde a B-18 y no se altera aquí.

## B-15: documentos

- La evidencia de actividad nueva permite clasificación individual `operativa` u `operativa_sensible`, versión, enlace a la anterior, motivo y SHA-256. La migración es aditiva: las evidencias históricas quedan sin clasificación individual ni huella fabricada. Las nuevas versiones no sobrescriben archivos y sus filas están protegidas contra actualización y eliminación.
- Las descargas de las rutas privadas conocidas generan un evento mínimo `documento.descarga` tras una respuesta autorizada. El evento registra actor, fuente, identificador, versión o clasificación disponible, fecha y resultado; omite ruta, nombre y contenido del archivo. El controlador y la Policy del expediente siguen decidiendo el acceso.
- No se ha aplicado una reclasificación general a comprobantes, contratos firmados, proveedores, garantías o documentos históricos. Sus versiones e inmutabilidades de dominio permanecen vigentes. La clasificación inferida por tipo de ruta en la bitácora no equivale aún a clasificación individual ratificada.

**Límites:** D-10 no define qué tipos de evidencias operativas son sensibles ni destinatarios de avisos por nueva versión documental. No se emiten avisos de versión hasta concretar esas reglas. Falta extender clasificación individual y versionado controlado a cada familia documental aplicable, sin alterar la inmutabilidad económica y contractual. Las descargas denegadas continúan con su tratamiento de seguridad existente; `documento.descarga` registra las autorizadas.

## Integración y certificación

- Los cambios no alteran Actions financieras, contractuales ni los procedimientos B-11/B-13. La protección documental se aplica a través de las rutas existentes.
- Las migraciones se han ejecutado únicamente mediante PHPUnit sobre SQLite temporal. La sintaxis de triggers, restricciones y concurrencia requiere certificación posterior en Percona 8.4 aislado.
- No se han usado bases persistentes, almacenamiento privado persistente, Docker ni servicios externos.
