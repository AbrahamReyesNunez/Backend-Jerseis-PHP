# Parte 11 · Seguridad: límites, CAPTCHA y revisión

La parte 11 **no tiene rutas propias**. Da funciones que usan otras partes (sobre todo la 3 y la 4), las cabeceras de seguridad, el `display_errors` apagado y la lista de revisión de los PR ([REVISION-SEGURIDAD.md](REVISION-SEGURIDAD.md)).

Java de referencia: `seguridad/LimitadorPeticiones`, `seguridad/SeguridadConfig`, `auth/VerificadorCaptcha`, `comun/DatosCliente` y sus tests (`LimitadorPeticionesTest`, `VerificadorCaptchaTest`, `FlujoCompletoTest.demasiadosLoginsDesdeLaMismaIpDan429`).

## Archivos

| Archivo | Qué hace |
|---|---|
| `src/seguridad/seguridad.php` | Un solo `require` para todo el módulo (después de cargar `src/nucleo/`) |
| `src/seguridad/limitador.php` | `comprobarLimite()`: límite de peticiones por IP |
| `src/seguridad/captcha.php` | `verificarCaptcha()`: CAPTCHA de Cloudflare Turnstile |
| `src/seguridad/ip.php` | `ipRealCliente()`: la IP real, también detrás de Cloudflare |
| `src/seguridad/cabeceras.php` | `aplicarCabecerasSeguridad()` y `ocultarErroresPhp()` |
| `src/seguridad/limites_peticiones.sql` | La tabla del límite, **para que la parte 2 la pase a `sql/`** |
| `src/seguridad/provisional.php` | `error()`, `config()`, `bd()` y `hashSeguro()` provisionales mientras no estén las de las partes 1 y 2. Se borra cuando lleguen |
| `pruebas/seguridad/probar.php` | Las pruebas (21 casos) |

## 1. Límite de peticiones: `comprobarLimite(LIMITE_...)`

**Qué hace:** cada IP tiene un "cubo de fichas" por acción. Cada petición gasta una ficha; si no quedan, responde **429**. Las fichas se reponen poco a poco (30 por minuto = una cada 2 segundos), igual que Bucket4j en el Java.

**Diferencia con el Java:** el Java guarda los cubos en memoria. En PHP cada petición es un proceso nuevo, así que van en la tabla `limites_peticiones` de MySQL, con la fila bloqueada (`FOR UPDATE`): 20 peticiones a la vez con un límite de 5 dejan pasar exactamente 5 (probado). No se guarda la IP, sino su `hashSeguro()`. Los cubos que llevan un periodo entero sin usarse se borran de vez en cuando (en el Java lo hace el tope `MAX_CUBOS`).

**Límites** (los de `application.properties`; se pueden cambiar en `config.php`):

| Constante | Por defecto | `config.php` |
|---|---|---|
| `LIMITE_LOGIN` | 30 por minuto | `limites.login` |
| `LIMITE_REGISTRO` | 30 cada 10 minutos | `limites.registro` |
| `LIMITE_REENVIAR_VERIFICACION` | 10 cada 10 minutos | `limites.reenviar_verificacion` |
| `LIMITE_RECUPERAR_PASSWORD` | 10 cada 10 minutos | `limites.recuperar_password` |

**Error:** `429 {"codigo": "DEMASIADAS_PETICIONES", "mensaje": "Demasiados intentos seguidos. Espera 2 segundos y vuelve a probar.", "campos": null}`

**Dónde se llama** (lo mismo que el Java). Siempre lo primero de la ruta y **antes** de abrir una transacción:

| Ruta | Parte | Llamada |
|---|---|---|
| `POST /api/auth/registro` | 3 | `comprobarLimite(LIMITE_REGISTRO)` y después `verificarCaptcha(...)` |
| `POST /api/auth/reenviar-verificacion` | 3 | `comprobarLimite(LIMITE_REENVIAR_VERIFICACION)` |
| `POST /api/auth/olvide-password` | 4 | `comprobarLimite(LIMITE_RECUPERAR_PASSWORD)` |
| `POST /api/auth/login` | 4 | `comprobarLimite(LIMITE_LOGIN)` |
| `POST /api/auth/google` | 4 | `comprobarLimite(LIMITE_LOGIN)` (comparte el cubo del login) |
| `POST /api/cuenta/cambiar-password` | 4 | `comprobarLimite(LIMITE_LOGIN)` |
| `POST /api/cuenta/borrar` | 12 | `comprobarLimite(LIMITE_LOGIN)` |

`GET /api/auth/verificar` y `POST /api/auth/restablecer-password` **no** tienen límite en el Java.

## 2. CAPTCHA: `verificarCaptcha($datos['captchaToken'] ?? null)`

**Qué hace:** manda a `https://challenges.cloudflare.com/turnstile/v0/siteverify` un formulario con `secret` (la clave secreta) y `response` (el token del front). No manda la IP del usuario. Espera como mucho 5 s para conectar.

**Solo en** `POST /api/auth/registro` (parte 3), después del límite y antes de la transacción del registro. El login con Google **no** lleva CAPTCHA.

| Caso | Respuesta |
|---|---|
| Token bueno | No hace nada: el registro sigue |
| Sin token o vacío | `400 CAPTCHA_OBLIGATORIO` "Completa la verificación de seguridad antes de registrarte." (sin llamar a Cloudflare) |
| Cloudflare dice que no vale (caducado, usado, falso) | `400 CAPTCHA_INVALIDO` "La verificación de seguridad ha fallado o ha caducado. Vuelve a hacerla." |
| Cloudflare caído, sin Internet o respuesta rara | `503 CAPTCHA_NO_DISPONIBLE` "Ahora mismo no podemos comprobar la verificación de seguridad. Inténtalo en un momento." **No deja pasar** |
| `captcha.activado = false` | No comprueba nada (solo en desarrollo, como el perfil `dev` del Java) |
| Activado y sin `captcha.secreto` | Fallo de configuración (500). El Java directamente no arranca |

**Ajustes de `config.php`:** `captcha.activado` (por defecto `true`) y `captcha.secreto` (Cloudflare → Turnstile → el widget). El secreto **nunca** va a Git ni a un chat.

**Para probar en local** con el CAPTCHA activado, Cloudflare tiene claves de prueba: secreto `1x0000000000000000000000000000000AA` (siempre aprueba) y `2x0000000000000000000000000000000AA` (siempre rechaza), con la sitekey `1x00000000000000000000AA` en el front. Si en XAMPP sale `503` con el CAPTCHA activado, suele ser que PHP no encuentra los certificados: hay que poner `curl.cainfo` en el `php.ini` de XAMPP. Nunca se desactiva la comprobación del certificado.

## 3. IP real: `ipRealCliente()`

Si el dominio pasa por Cloudflare, `REMOTE_ADDR` es la IP de Cloudflare y la del visitante llega en `CF-Connecting-IP`. **Esa cabecera solo se cree si la petición viene de una IP de Cloudflare** (lista de cloudflare.com/ips en `ip.php`); si no, cualquiera podría inventarse una IP distinta en cada intento y saltarse el límite. Es la misma idea que el Java, que solo se fía de `X-Forwarded-For` si viene de una IP interna.

**Para la parte 1:** su función de "IP y navegador del cliente" (el `DatosCliente` del Java) debería usar `ipRealCliente()` para la IP. El hash de IP de los votos (parte 12) sale de ahí.

## 4. Cabeceras y errores de PHP

**Para la parte 1:** al principio de `api/index.php`, antes de nada:

```php
ocultarErroresPhp();
aplicarCabecerasSeguridad();
```

Ponen las mismas cabeceras que Spring Security en el Java: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `X-XSS-Protection: 0`, `Cache-Control: no-cache, no-store, max-age=0, must-revalidate`, `Pragma: no-cache`, `Expires: 0` y `Strict-Transport-Security`. Además quitan `X-Powered-By` (la versión de PHP). Los errores de PHP van al log del servidor, nunca a la respuesta.

**Para la parte 5 (hosting):** además, por si un error ocurre antes de llegar a `index.php`, en el `.htaccess` de `api/`:

```apache
<IfModule mod_php.c>
    php_flag display_errors off
    php_flag display_startup_errors off
    php_flag log_errors on
</IfModule>
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "DENY"
    Header always unset X-Powered-By
</IfModule>
Options -Indexes
```

Si el hosting usa PHP-FPM (`php_flag` da error 500), lo mismo va en un archivo `.user.ini` en la raíz pública: `display_errors = Off`, `display_startup_errors = Off`, `log_errors = On`, `expose_php = Off`.

## Casos a probar

Automáticos (`php pruebas/seguridad/probar.php`, con una BD `jerseys_pruebas` vacía en XAMPP): **21 de 21 OK**.

| # | Caso | Esperado | Resultado |
|---|---|---|---|
| 1 | 3 intentos con límite 3, y un 4º | El 4º da `429 DEMASIADAS_PETICIONES` con "Espera" | OK |
| 2 | Otra IP tras agotar la primera | Pasa | OK |
| 3 | Otra acción (registro) tras agotar el login | Pasa | OK |
| 4 | Login 31 en un minuto desde la misma IP | `429` "Espera 2 segundos…"; otra IP sigue pudiendo | OK |
| 5 | Reposición: a 1 s no, a 2 s sí, al minuto el cubo lleno | Como el Java (Bucket4j `refillGreedy`) | OK |
| 6 | Qué se guarda en la tabla | El hash de la IP, no la IP | OK |
| 7 | Acción desconocida | Fallo de programación | OK |
| 8 | Token bueno | Pasa; a Cloudflare van `secret` y `response` | OK |
| 9 | Token rechazado por Cloudflare | `400 CAPTCHA_INVALIDO` | OK |
| 10 | Token nulo, vacío o que no es texto | `400 CAPTCHA_OBLIGATORIO`, sin llamar a Cloudflare | OK |
| 11 | Cloudflare da 500 | `503 CAPTCHA_NO_DISPONIBLE` | OK |
| 12 | Sin conexión con Cloudflare | `503 CAPTCHA_NO_DISPONIBLE` | OK |
| 13 | Cloudflare contesta algo que no es JSON | `503 CAPTCHA_NO_DISPONIBLE` | OK |
| 14 | CAPTCHA desactivado | No comprueba nada | OK |
| 15 | Activado sin clave | Fallo de configuración | OK |
| 16 | Sin Cloudflare | IP = `REMOTE_ADDR` | OK |
| 17 | Desde Cloudflare (IPv4) | IP = `CF-Connecting-IP` | OK |
| 18 | Desde Cloudflare (IPv6) | IP = `CF-Connecting-IP` | OK |
| 19 | `CF-Connecting-IP` falsificado desde fuera | Se ignora | OK |
| 20 | `CF-Connecting-IP` que no es una IP | Se ignora | OK |
| 21 | Bordes de los rangos | Correctos | OK |
| 22 | 20 peticiones a la vez con límite 5 | Pasan 5, 15 reciben 429 | OK (a mano) |

Pendientes de probar cuando estén las partes 1, 3 y 4 (en XAMPP y en el hosting):

| # | Caso | Esperado |
|---|---|---|
| 23 | 31 `POST /api/auth/login` seguidos con Postman | El 31 da `429` |
| 24 | Registro con un `captchaToken` inventado y el secreto de verdad | `400 CAPTCHA_INVALIDO` |
| 25 | Registro sin `captchaToken` | `400 CAPTCHA_OBLIGATORIO` |
| 26 | Cualquier respuesta de `/api/...` | Trae las cabeceras de seguridad y no `X-Powered-By` |
| 27 | Forzar un error de PHP en una ruta | La respuesta no enseña rutas ni mensajes de PHP |
| 28 | En el hosting con Cloudflare: login desde dos redes distintas | Cada una tiene su propio límite (la IP real se lee bien) |

## Pendiente de otras partes

- **Parte 2:** pasar `src/seguridad/limites_peticiones.sql` a `sql/`.
- **Parte 1:** llamar a `ocultarErroresPhp()` y `aplicarCabecerasSeguridad()` en `api/index.php`, usar `ipRealCliente()` en su `DatosCliente`, y cargar `src/seguridad/seguridad.php` después del núcleo. Cuando el núcleo esté en `main`, se borra `src/seguridad/provisional.php`.
- **Parte 5:** el `.htaccess` (o `.user.ini`) de arriba, y confirmar si el dominio pasa por Cloudflare.
