# Lista de revisión de seguridad de los PR

La parte 11 revisa cada PR con esta lista antes de que el líder lo fusione. Quien abre el PR puede pasársela antes a Claude: *"Revisa mi código con docs/REVISION-SEGURIDAD.md"*.

Si un punto no se cumple, se comenta en el PR con el archivo y la línea, y se arregla en la misma rama.

## 1. Base de datos

- [ ] **Todas** las consultas usan `prepare()` + `execute([...])` con `?` o `:nombre`. Ningún dato que venga del usuario (cuerpo, URL, cabeceras, ni siquiera el id de la ruta) se mete dentro del texto SQL con `.` o `"{$...}"`.
- [ ] Lo que no se puede poner con `?` (nombre de columna para ordenar, `ASC`/`DESC`) sale de una lista fija del código, nunca del usuario tal cual.
- [ ] `LIMIT` y `OFFSET` van como enteros (`(int)`) o con `bindValue(..., PDO::PARAM_INT)`.
- [ ] Donde el Java bloquea filas (`FOR UPDATE`): subir jerseys, votar y enviar avisos, el PHP también, dentro de una transacción.
- [ ] Las horas se guardan y comparan en UTC.

## 2. Sesión y rol en cada ruta

- [ ] Cada ruta que no está en la lista de públicas llama a `usuarioActual()` (o `exigirRol('ADMIN')`) **antes** de hacer nada.
- [ ] Rutas públicas (las únicas sin sesión, como en `SeguridadConfig.java`): `/api/auth/registro`, `/api/auth/login`, `/api/auth/google`, `/api/auth/verificar`, `/api/auth/reenviar-verificacion`, `/api/auth/olvide-password`, `/api/auth/restablecer-password`, `GET /api/fase`, `GET /api/resultados` y `GET /api/jerseys` (la galería, no `/mios`).
- [ ] Todo `/api/admin/**`, `/api/jurado/**` y `/api/ranking/**` llama a `exigirRol('ADMIN')`.
- [ ] Sin sesión → `401 NO_AUTENTICADO`; con sesión y sin rol → `403 SIN_PERMISO`.
- [ ] Nada se decide con un id que mande el cliente si debe ser el del usuario: el usuario es siempre el de `usuarioActual()`, no un `usuarioId` del cuerpo.
- [ ] Al tocar algo "mío" (mis jerseys, mi voto, mi cuenta) se comprueba que es del usuario de la sesión.

## 3. Límites y CAPTCHA (parte 11)

- [ ] Las rutas de la tabla de [parte-11-seguridad.md](parte-11-seguridad.md) llaman a `comprobarLimite(...)` con la acción correcta, lo primero y antes de abrir una transacción.
- [ ] `POST /api/auth/registro` llama a `verificarCaptcha(...)` después del límite y antes de crear nada.
- [ ] La IP se saca con `ipRealCliente()`, nunca leyendo `X-Forwarded-For` o `CF-Connecting-IP` a mano.

## 4. Correos

- [ ] Todo dato del usuario que va al HTML de un correo (nombre, motivo de retirada, título...) pasa por `htmlspecialchars($valor, ENT_QUOTES, 'UTF-8')`.
- [ ] El asunto no lleva saltos de línea que vengan del usuario.
- [ ] Los enlaces se construyen con la URL pública de `config.php`, nunca con la cabecera `Host` de la petición.

## 5. Subidas de fotos

- [ ] El tipo de archivo se comprueba por su contenido (`finfo` / GD), no por la extensión ni por el `Content-Type` que manda el navegador.
- [ ] La foto se vuelve a guardar como JPEG con GD (borra EXIF y GPS) con un nombre aleatorio generado por el servidor. El nombre original nunca se usa en la ruta.
- [ ] `imagenes/.htaccess` existe e impide ejecutar PHP o cualquier script.
- [ ] Hay tope de tamaño (10 MB por foto) y, si algo falla a mitad, se borran las fotos ya guardadas.

## 6. Secretos y errores

- [ ] En *Files changed* no hay `config.php`, `vendor/`, fotos, logs ni contraseñas, claves o tokens escritos en el código.
- [ ] Los ajustes nuevos están en `config.ejemplo.php` con un valor de ejemplo y un comentario.
- [ ] Ningún `var_dump`, `print_r`, `echo` de depuración ni `$e->getMessage()` de una excepción de PDO va en la respuesta: el cliente solo recibe el JSON de `error()`.
- [ ] Las contraseñas se guardan con `password_hash()` y se comprueban con `password_verify()`. Los tokens del correo, con `random_bytes()`, nunca `rand()` ni `uniqid()`.
- [ ] No se escriben en el log contraseñas, tokens completos ni la clave del CAPTCHA.

## 7. Contrato con el front

- [ ] Rutas, nombres de campos del JSON y códigos de error, exactamente los del Java (`GUIA.md`, `SWAGGER.md`).
- [ ] Las respuestas no devuelven datos de más (hash de contraseña, email de otro usuario, hash de IP...). Se compara con el DTO del Java.
