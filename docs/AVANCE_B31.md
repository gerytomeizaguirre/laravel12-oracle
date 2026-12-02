# B-31 — Tipo de proveedor: persona individual o empresa

Base: `6baf8eae8b60d645aadbd5370e4fa6806ba442a2`, rama `feature/sigo-11-b26-b31`, worktree `C:\Docker_php8\SIGO-b26-b31`. Desarrollo posterior a B-26 en el mismo worktree, sin commit ni migración persistente. Integrada en `feature/sigo-11-fase6-integracion` en la Ronda 0 (2026-12-01). **Estado: PARCIAL**: falta el flujo de regularización de los históricos acordado como opción B.

## Requisitos y estado anterior

Fuentes: `AUDITORIA_B19_B31_ETAPA_A.md` (fila B-31), `CIERRE_FUNCIONAL_SIGO_1_1.md` §3.2, `DECISIONES_D06_D12.md` §2.3–2.4 (A-06, RF-105).

- **Requisito:** el proveedor es una persona individual o una empresa, con tipo explícito. El tipo no se deduce de la razón social. Los proveedores no reciben cuentas de acceso ni un quinto rol, y los datos personales son mínimos (D-10).
- **Estado anterior (PARCIAL):**
  - la migración aditiva `2028_03_02_000001_contratacion_independiente_d06.php` ya incluía `proveedores.tipo` (nullable);
  - `ProveedorController` validaba `persona|empresa` como obligatorio, el formulario tenía el selector y cada versión guardaba el tipo;
  - `GestionHomologaciones::homologadoPara` ya exigía tipo no nulo.
- **Lo que pedía la auditoría:** la prueba existente solo usaba `empresa`. Faltaban el alta de una persona, los proveedores históricos sin tipo y el comportamiento de los flujos que consumen proveedores.

Hallazgos de esta revisión, además de la cobertura:

- `tipo` era una cadena libre en el modelo, sin enum ni etiquetas (AGENTS exige enums con etiquetas traducidas).
- El tipo no se mostraba en la ficha, el listado ni las partes del contrato.
- La bitácora omitía el cambio de tipo: `tipo` no figuraba en la lista permitida de `proveedor`, de modo que una actualización que solo cambiaba el tipo quedaba sin campo auditado.

No se repitió la migración ni se modificó el esquema.

## Cambios

| Archivo | Cambio |
|---|---|
| `app/Enums/TipoProveedor.php` | Nuevo enum `persona`/`empresa` con etiquetas «Persona individual» y «Empresa» |
| `app/Models/Proveedor.php` | Cast `tipo` → `TipoProveedor` (null en los históricos) |
| `app/Http/Controllers/Proyectos/ProveedorController.php` | `Rule::enum` (cerrado y sensible a mayúsculas) y mensajes en español |
| `app/Actions/Proyectos/GestionProveedores.php` | Comparación por valor estable del enum; la bitácora registra el tipo al crear y su antes/después al cambiar |
| `app/Actions/Seguridad/RegistrarAuditoria.php` | `tipo` en las listas permitidas de `proveedor` (campos y valores) |
| `resources/views/proveedores/formulario.blade.php` | Selector desde el enum sin valor por defecto, aviso para históricos sin tipo y etiqueta «Razón social o nombre completo» |
| `resources/views/proveedores/index.blade.php`, `resources/views/proveedores/show.blade.php` | Columna y dato «Tipo», o «Sin tipo registrado» |
| `resources/views/contratos/show.blade.php` | Tipo de cada parte externa |

Los flujos que consumen proveedores (partes del contrato, homologación, formalización, ejecutor externo, pagos y garantías) no distinguen entre los dos tipos, porque D-06 no define diferencias de trato. Siguen sin cambios.

## Seguridad

- Alta: solo un Supervisor con designación contractual de Gestor vigente en el área y el proceso. El Administrador, el Auditor, el Operador y el Supervisor sin designación reciben 403.
- Cambio de tipo:
  - exige designación vigente, motivo y la versión actual; una versión desactualizada se rechaza;
  - crea una versión N+1 que conserva la anterior;
  - reinicia la homologación, que está ligada a la versión.
- Un Supervisor de otra área que conoce el id no consulta ni edita la ficha. Con la designación revocada, no hay cambios.
- La bitácora solo registra la clasificación. Nombre, correo y teléfono de una persona no se copian como valores.
- Proveedores históricos sin tipo:
  - se conservan con `tipo` null y se muestran «Sin tipo registrado»;
  - no tienen alcance D-06, así que nadie los edita para asignarles un tipo;
  - pueden figurar en un contrato en borrador, pero sin homologación no se formalizan;
  - carecer de tipo no les concede ningún acto.

## Pruebas

`tests/Feature/Proyectos/TipoProveedorB31Test.php` (6 pruebas):

1. Alta de una persona y de una empresa por HTTP: valor guardado, cast, versión, bitácora sin datos personales, ficha y listado.
2. Tipo obligatorio, cerrado y sensible a mayúsculas. La razón social no lo determina (una «S. A.» de persona y una «Juan Pérez» de empresa) y el alta no tiene valor por defecto.
3. Cambio de tipo: exige motivo, crea versión, registra antes/después en la bitácora y reinicia la homologación. Si no hay cambios, no se crea versión; una versión desactualizada se rechaza.
4. Una persona individual recorre documento privado, homologación, contrato y formalización, y aparece con su tipo entre las partes.
5. Histórico sin tipo: conservado, mostrado sin deducir y sin edición posible para nadie; un contrato que lo incluye no se formaliza.
6. Permisos: alta denegada a cuatro perfiles, ficha ajena protegida, designación revocada y Administrador sin facultad contractual.

Las pruebas existentes `ContratacionIndependienteD06Test`, `ContratosM82Test`, `ContratosCompromisosM102Test` y `ColacionesE23DTest` se ejecutaron sin cambios con el cast nuevo.

## Requisitos pendientes y decisiones

- **Proveedores sin tipo:** el responsable eligió la **opción B** (2026-12-01; ver más abajo). El flujo todavía **no está programado**. Hoy los históricos no tienen área ni proceso y ningún gestor puede editarlos.
- **Datos mínimos de una persona (D-10):** documentos exigibles por tipo y tratamiento de los datos personales. La ficha conserva el aviso «La institución debe ratificar los documentos mínimos exigibles para cada tipo de proveedor».
- **Restricción en base de datos:** no se añadió un CHECK de valores en la columna, porque en SQLite exigiría reconstruir la tabla. La validación cerrada vive en la solicitud y en el cast del modelo. Un CHECK en Percona requiere una migración revisada aparte.

**Estado propuesto: PARCIAL.** Están implementados y probados los criterios de la matriz y de la auditoría: alta de persona y de empresa, tipo no inferido, cobertura de los históricos y de los flujos que consumen proveedores. Se definió también el tratamiento técnico de los registros existentes: se conservan sin tipo, sin deducirlo y sin facultades.

No se declara completa porque la matriz incluía el «tratamiento de los registros existentes» entre lo pendiente, y hoy ningún usuario puede asignar el tipo a un proveedor histórico.

## Integración (Ronda 0, 2026-12-01)

Integrada en `feature/sigo-11-fase6-integracion` sin commit: los archivos auditados se aplicaron con hashes idénticos a los del worktree `SIGO-b26-b31`.

**Estado: PARCIAL.** Lo integrado está implementado y probado. Falta el flujo de regularización de los proveedores históricos.

## Acuerdo funcional: opción B para los proveedores históricos

Confirmado por el responsable del proyecto el 2026-12-01. Es un acuerdo funcional, **no ratificado formalmente** por el asesor.

1. El Administrador solo puede asignar área y proceso a los proveedores históricos que no tienen alcance.
2. Esa asignación es un acto administrativo auditado, limitado a preparar la regularización.
3. El Administrador no determina ni modifica el tipo de proveedor.
4. Un Supervisor con designación contractual de Gestor vigente en ese alcance fija el tipo (persona individual o empresa), mediante la edición versionada que ya existe.
5. El tipo no se deduce del nombre.
6. La actualización conserva versiones, motivo, responsable y bitácora.
7. Cambiar el tipo exige la homologación correspondiente; hoy la homologación se reinicia porque está ligada a la versión.
8. No se formalizan contratos con proveedores que no cumplan los requisitos aplicables; hoy `GestionHomologaciones::homologadoPara` exige un tipo no nulo.

Los puntos 4 a 8 ya funcionan una vez que el proveedor tiene alcance.

**Trabajo pendiente, que requiere una autorización posterior:**
- Action, Form Request, Policy y ruta para que el Administrador asigne área y proceso **solo** a proveedores con `area_id` y `proceso_id` nulos, con motivo, auditoría y sin tocar el tipo ni los datos de contacto.
- Pruebas de los cuatro roles, IDOR, proveedores que ya tienen alcance (rechazados), idempotencia y bitácora.

No se programó en la Ronda 0. Los documentos mínimos por tipo siguen sujetos a definición institucional (D-06 §8) y no se inventan.

## Certificaciones Percona 8.4

- Lectura y escritura del cast con la colación de `proveedores.tipo` (sensibilidad a mayúsculas: el enum exige minúsculas exactas).
- Restricción CHECK opcional sobre `tipo` mediante una migración revisada, si se decide endurecer el esquema.
