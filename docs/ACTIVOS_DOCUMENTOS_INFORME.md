# Activos: documentos, cobertura preventiva e informe PDF

Brechas de «Activos e infraestructura» identificadas en el recorrido del tour de la plataforma de referencia: documentos
del activo (garantías, manuales), marca de «PMP faltante» e informes de activos. Migración nueva y aditiva:
`2028_12_12_000001_crear_documentos_activo`.

## 1. Documentos del activo

- `documentos_activo`: tipo, título, vencimiento opcional y archivo privado.
  - Tipos: garantía, manual, ficha técnica, certificado, plano u otro.
  - Archivos JPG, PNG o PDF de hasta 10 MB, validados por contenido, con nombre generado (`ArchivosPrivados`).
- **Subir y retirar**: quien administra activos, o un Supervisor del área del proceso del activo con ese proceso
  asignado (`ActivoPolicy::gestionarDocumentos`).
  - Un documento **no se borra**: se retira con motivo, y el archivo y su registro se conservan.
- **Consultar y descargar**: quien puede ver el activo (`ActivoPolicy::view`). La descarga se audita como las demás
  descargas privadas (`documento.descarga`, fuente `documentos_activo`).
- La ficha del activo marca la garantía o el certificado **vencido** o **por vencer** (60 días).
- **Auditoría**: entidad `documento_activo`, acciones `activo.documento_subido` y `activo.documento_retirado`. Sin
  contenido, ruta ni motivo.

## 2. Activos sin plan preventivo

Un activo habilitado está **cubierto** si tiene al menos uno de estos:

- un plan preventivo M6 activo propio;
- un plan activo de su proceso sin activo específico, de todo el proceso o de su subárea;
- un mantenimiento preventivo programado o en ejecución.

Si no tiene ninguno, se marca «Sin plan preventivo» (`CoberturaPreventiva`):

- en la lista de activos: contador, filtro «Plan preventivo» y marca por fila;
- en la ficha del activo: aviso.

Los activos inactivos no se marcan.

## 3. Informe PDF del activo

Botón «Informe PDF» en la ficha. Se genera al vuelo con dompdf, sin recursos remotos, y no se guarda ni se publica.

- **Contenido**:
  - ficha técnica y cobertura preventiva;
  - confiabilidad de los últimos 12 meses (correctivos, MTTR, fallas, horas fuera de servicio y MTBF), con el mismo
    cálculo que el informe M11 de confiabilidad;
  - documentos vigentes;
  - mantenimientos, indisponibilidad y tickets del período.
- **Alcance**: el de quien lo genera (visiblePara y Policies). **Sin importes.**
- Se audita como exportación (`reporte.exportado`, reporte `informe_activo`) y tiene el mismo límite de frecuencia
  que los informes.

## 4. Pruebas

`tests/Feature/Activos/DocumentosInformeActivoTest.php`:

- documentos privados con permisos por rol y área, archivo no admitido, vencido, descarga auditada, retiro con
  motivo que conserva el archivo, y auditoría sin la ruta;
- aviso «sin plan preventivo» en la lista, el filtro y la ficha, que desaparece al programar un preventivo;
- informe PDF real con alcance, auditado y sin importes.
