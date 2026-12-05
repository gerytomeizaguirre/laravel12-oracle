# Verificación en 2 pasos

Brecha de seguridad identificada al comparar SIGO con la plataforma de referencia, que ofrece «verificación en 2 pasos»
como complemento. **D-35, adoptada provisionalmente y pendiente de ratificar.** Migración nueva y aditiva sobre `users`:
`2028_12_11_000001_agregar_verificacion_dos_pasos`. Sin dependencias nuevas, sin SMS ni servicios externos.

## 1. Método

- **TOTP** (RFC 6238 sobre RFC 4226): HMAC-SHA1, 6 dígitos, intervalos de 30 segundos y tolerancia de ±1 intervalo.
  - Es compatible con Google Authenticator, Microsoft Authenticator, Aegis y otras aplicaciones similares.
  - Implementación propia en `App\Support\Seguridad\Totp`, verificada con los vectores del RFC.
- **Secreto**: 160 bits aleatorios, **cifrado** con la clave de la aplicación (`encrypted`).
  - El código QR de alta (`otpauth://`) se genera en el servidor con el codificador propio (`CodificadorQr`): el
    secreto nunca sale a un servicio externo.
- **Sin reutilización**: un código ya aceptado no vuelve a servir (se guarda el último intervalo usado).
- **8 códigos de recuperación** de un solo uso, con el formato `XXXX-XXXX`:
  - se muestran una sola vez y se guardan solo sus hashes, además cifrados;
  - usar uno lo consume y queda auditado.

## 2. Activación y gestión (Mi perfil → Verificación en 2 pasos)

- **Activar**: se genera un secreto pendiente, se escanea el QR o se escribe la clave, y se confirma con un código
  válido más la **contraseña actual**. Entonces se entregan los códigos de recuperación.
- **Regenerar códigos** y **desactivar**: exigen la contraseña y un código vigente o de recuperación.
- **Restablecer**, por pérdida del teléfono: lo hace **un Administrador sobre otra cuenta, nunca la propia**, con
  motivo, desde la ficha del usuario. La persona deberá activarla de nuevo.
- La ficha del usuario muestra si la verificación está activa.

## 3. Inicio de sesión

- La contraseña se valida **sin abrir la sesión**. Si la cuenta tiene la verificación activa, se pide el código en
  `/iniciar-sesion/verificacion`. La sesión, el evento de acceso y sus avisos ocurren solo después del segundo paso.
- El desafío **caduca a los 5 minutos** y admite **5 intentos fallidos por cuenta** (luego 5 minutos de espera).
  Cada fallo se audita como `acceso.dos_pasos_fallido`.
- «Recordar sesión» se respeta después del segundo paso.

## 4. Obligatoriedad por rol

- `config/seguridad.php` → `dos_pasos.obligatoria_para`: lista de roles que deben activarla.
- **Hoy está vacía**: la verificación es voluntaria para todos, hasta que la institución decida a quién exigirla. Se
  recomienda empezar por los Administradores.
- Con un rol en la lista, el middleware `dos.pasos` solo deja abrir la página de verificación y cerrar sesión hasta
  activarla.

## 5. Auditoría

- Acciones sobre la cuenta (`usuario`):
  - `seguridad.dos_pasos_activada`;
  - `seguridad.dos_pasos_desactivada`;
  - `seguridad.dos_pasos_codigos_regenerados`;
  - `seguridad.dos_pasos_recuperacion_usada`;
  - `seguridad.dos_pasos_restablecida` (con el actor Administrador);
  - `acceso.dos_pasos_fallido`.
- `acceso.iniciado` indica si hubo segundo paso.
- **Nunca** se auditan el secreto, los códigos ni el motivo.

## 6. Fuera de esta etapa

- Llaves de seguridad (WebAuthn o passkeys) y envío de códigos por correo o SMS: no se proponen.
- Recordar un dispositivo de confianza: no se implementa; cada inicio de sesión pide el código.

## 7. Pruebas

`tests/Feature/Seguridad/VerificacionDosPasosTest.php`:

- vectores del RFC 6238;
- activación con contraseña y código, secreto cifrado y no expuesto ni auditado;
- segundo paso sin abrir la sesión antes, código no reutilizable, recuperación de un solo uso y caducidad;
- límite de intentos;
- desactivar, regenerar y restablecer (solo otro Administrador);
- obligatoriedad por rol.
