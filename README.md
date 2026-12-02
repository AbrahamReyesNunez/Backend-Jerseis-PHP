# Backend PHP · «El hilo que nos une»

El backend del concurso de jerseys, en **PHP 8.4 sin framework**. Las rutas, los JSON y los códigos de error son **exactamente los del backend Java**, así que el front no cambia. El reparto del trabajo está en el documento «Migración del backend a PHP: reparto en 15 partes».

## Arrancarlo en tu ordenador

1. **PHP 8.4** con las extensiones `pdo_mysql`, `mbstring`, `openssl`, `gd` y `fileinfo`, y **Composer**.
2. Las librerías (solo dos: `firebase/php-jwt` y `phpmailer/phpmailer`):
   ```powershell
   composer install
   ```
3. Copia `config.ejemplo.php` como `config.php` y rellena al menos `bd`, `jwt.secreto` y `hash.secreto`. Las claves de 32 caracteres o más se generan con el comando que hay al principio del archivo. `config.php` **no va a Git** y **nunca** se pega en un chat.
4. La base de datos: `sql/esquema.sql` (parte 2) en tu MySQL o en el MariaDB de XAMPP.
5. Arráncalo:
   ```powershell
   php -S localhost:8080 api/index.php
   ```
   Con XAMPP también vale: la carpeta `api/` tiene su `.htaccess`.

## Cómo está organizado

```
api/index.php            único punto de entrada: TODAS las peticiones /api/... llegan aquí
api/.htaccess            (Apache) manda /api/* a index.php y deja pasar "Authorization"
api/rutas/<modulo>.php   las rutas de cada parte; se cargan todas solas
src/nucleo/              parte 1: router, respuestas, errores, sesión, BD, configuración
src/<modulo>/            el código de cada parte
config.ejemplo.php       plantilla de config.php (sin secretos)
pruebas/<modulo>/        las pruebas de cada parte (no se suben al hosting)
```

`api/index.php` busca el resto del backend en la carpeta de arriba. Si en el hosting lo privado (`src/`, `vendor/`, `config.php`) va fuera de la carpeta pública, se crea `api/ruta-del-backend.php` con `<?php return '/ruta/a/la/carpeta/privada';` (no va a Git).

## El núcleo, para las demás partes

Cada función está explicada en su archivo de `src/nucleo/`.

| Para… | Función | Equivale en Java a |
| --- | --- | --- |
| Registrar una ruta | `ruta('GET', '/api/votos/mios', function (): void { ... })` | `@GetMapping` |
| Los `{trozos}` de la URL | llegan como parámetros `string`, en orden: `function (string $id)` | `@PathVariable` |
| Un `{id}` numérico | `idDeLaUrl($id)` → `int`, o 400 `PARAMETRO_INVALIDO` | `Long id` |
| El cuerpo JSON | `cuerpoJson()` → array, o 400 `JSON_INVALIDO` | `@RequestBody` |
| Un parámetro `?x=` | `parametro('estado')` → `?string` | `@RequestParam` |
| Responder | `responder(200, $datos)`, `responder(201, $datos)` | el `return` del controlador |
| Responder sin cuerpo | `sinContenido()` (204), `redirigir($url)` (302) | `NO_CONTENT`, `FOUND` |
| Un error | `error(409, 'YA_HAS_VOTADO', 'Ya has votado...')` | `throw ApiException...` |
| Errores de validación | `datosInvalidos(['email' => 'no es un email válido'])` | `@Valid` |
| Otros errores del Java | `jsonInvalido()`, `parametroInvalido('id')`, `faltaArchivo('foto')`, `archivoDemasiadoGrande()` | `ManejadorErrores` |
| Quién hace la petición | `usuarioActual()` → `['id' => 5, 'email' => ..., 'rol' => 'USUARIO']`, o 401 | `@AuthenticationPrincipal` |
| Solo el admin | `exigirRol('ADMIN')` → el usuario, o 401 / 403 | `hasRole("ADMIN")` |
| En una ruta pública | `usuarioActualOpcional()` → el usuario o `null` | |
| Crear la sesión (login) | `crearToken($id, $versionSesion)`, `segundosDeValidezToken()` | `JwtService` |
| Guardar una contraseña | `hashPassword($password)`: bcrypt con coste 10. Para comprobarla, `password_verify()` | `PasswordEncoder` |
| La base de datos | `bd()` → `PDO`; `enTransaccion(function (PDO $bd) { ... })` | repositorios, `@Transactional` |
| IP y navegador | `datosCliente()` → `['ip' => ..., 'userAgent' => ...]` | `DatosCliente` |
| Guardar una IP o un token | `hashSeguro($valor)` | `HashSeguro` |
| Fechas | `ahora()`, `fechaIso($deLaBd)` → `"2026-12-10T11:00:00Z"`, `fechaBd($fecha)` | `Instant` |
| Un ajuste | `config('correo.host')` | `AppProperties` |

**Lo que hace el núcleo solo, en todas las rutas:**

- **Las reglas de acceso de `SeguridadConfig.java`**, antes de llamar a la ruta:
  - Rutas públicas: registro, login, Google, verificar, reenviar, olvidé y restablecer; y `GET /api/fase`, `/api/resultados` y `/api/jerseys`.
  - `/api/admin/**`, `/api/jurado/**` y `/api/ranking/**`: solo el admin.
  - Todo lo demás: con sesión.
  - Aunque una ruta se olvide de `usuarioActual()`, está protegida. Llamadlo igual cuando necesitéis el usuario.
- **El JSON de los errores:**
  - Un error inesperado (o un aviso de PHP) es `500 ERROR_INTERNO`, sin detalles para el cliente; el detalle va al log del servidor.
  - Si la BD rechaza algo por una restricción (`UNIQUE`, clave ajena, `NOT NULL` o `CHECK`), es `409 CONFLICTO`. Lo decide `esViolacionDeRestriccion($e)`, por si lo necesitáis a mano.
  - Así se frenan los dobles clics, como en el Java: votar no bloquea filas; si llegan dos votos a la vez, el índice único rechaza el segundo y responde 409.
  - Una ruta que no existe es `404 NO_ENCONTRADO` (sin sesión, `401`, como el Java).
- **Las subidas:** una foto de más de 10 MB, o una petición de más de 21 MB, da `413 ARCHIVO_DEMASIADO_GRANDE`.
- **Las transacciones:** si salta un error con una abierta, se deshace. Si una ruta termina sin `commit()`, se deshace y da 500, para que el fallo salga en las pruebas y no en el concurso.
- **Lo que se escriba con `echo` o `var_dump`** no llega al front (rompería el JSON): va al log.
- **CORS** para el Live Server del front en tu ordenador (`config('cors.origenes')`). En el hosting no hace falta.

**Reglas al escribir vuestra parte:**

- `error()` lanza una excepción. No atrapéis `ErrorApi`, y si atrapáis `Throwable` para algo vuestro, relanzadla.
- Consultas preparadas siempre (`prepare` + `execute`). Las fechas en la BD, en UTC.
- PHP no distingue lista y objeto: `[]` sale como `[]`. Para un objeto vacío, `(object) []`.
- Si dos archivos de `api/rutas/` registran la misma ruta, el backend no arranca: mejor enterarse en tu ordenador.

## Pruebas del núcleo

Con MySQL (o el MariaDB de XAMPP) encendido:

```powershell
php pruebas/nucleo/casos.php
```

Crea su propia base de datos (`jerseys_pruebas_nucleo`) y su propia configuración: no toca tu `config.php`. Si tu MySQL no es el de XAMPP: variables `BD_HOST`, `BD_PUERTO`, `BD_USUARIO` y `BD_PASSWORD`. Para vuestras pruebas podéis hacer lo mismo: la variable de entorno `CONFIG_JERSEYS` hace que el backend lea otro archivo de configuración.
