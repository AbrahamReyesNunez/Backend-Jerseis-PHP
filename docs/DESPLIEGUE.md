# Despliegue en el hosting (parte 5)

Cómo se comprueba el hosting, cómo se sube el backend PHP y cómo se prueba con el front.

Referencias: el plan «Migración del backend a PHP» (sección «Riesgos y hosting»), `GUIA.md` sección 11 y `.env.example` del backend Java.

> **Nunca** van a Git ni a un chat: `config.php`, `herramientas/comprobar-hosting.config.php`, contraseñas de la BD, del FTP o del correo, ni las claves del JWT, del hash o del CAPTCHA.

## 1. Lo que ya sabemos del hosting (2 dic 2026)

Datos de la portada de phpMyAdmin:

| Comprobación | Estado |
| --- | --- |
| MySQL | 8.4.13 Community, `utf8mb4`. Está en **otro servidor** (no `localhost`): el host va en `config.php` |
| Conexión con la BD | Sin SSL |
| PHP | 8.4.28 en phpMyAdmin. **Falta confirmarlo en la web** (puede ser otro PHP) |
| Extensiones | `mysqli`, `curl` y `mbstring` en phpMyAdmin. **Faltan** `pdo_mysql`, `gd`, `fileinfo` y `openssl` en la web |
| Servidor web | **nginx 1.30.7**. Un nginx solo **no lee los `.htaccess`**: hay que comprobar si hay un Apache detrás (sección 2) |

Todo lo demás de la lista (límites de subida, memoria, cron, puerto 587, HTTPS, carpeta privada, copias) se comprueba con la herramienta de la sección 2.

## 2. Comprobar el hosting

`herramientas/comprobar-hosting.php` revisa la lista «Riesgos y hosting» en el propio hosting. Es temporal: se sube, se usa y se borra.

**Qué revisa PHP en el servidor:**
- La versión de PHP, las extensiones (y que `gd` tenga JPEG y PNG) y las funciones que hacen falta.
- `upload_max_filesize`, `post_max_size`, `memory_limit` y `display_errors`.
- Si hay una carpeta fuera de la pública y si se puede escribir en `imagenes/`.
- La base de datos:
  - La versión y que la hora esté en UTC.
  - `READ COMMITTED` y los permisos.
  - Que `utf8mb4_bin` distinga `jose@` de `josé@`.
  - El truco del voto único: un segundo voto válido da duplicado, y uno tras otro anulado no. Se prueba en una tabla temporal que no toca nada.
- La conexión a `mail.victoriafp.com:587` con STARTTLS y certificado válido. No inicia sesión ni manda nada.
- La salida HTTPS a Google (parte 4) y a Cloudflare Turnstile (parte 11).
- HTTPS, Cloudflare y las cabeceras con la IP del visitante.
- El cron.

**Qué prueba el navegador:**
- Que `GET`, `POST`, `PUT`, `PATCH` y `DELETE` llegan a PHP con la cabecera `Authorization: Bearer`.
- Que llega una foto de casi 10 MB, que llegan dos a la vez, y qué pasa con una de 10,5 MB.
- Que en `/imagenes/` un `.jpg` se ve y un `.php`, `.phtml`, `.php5` o `.phar` **no se ejecuta**.
- Si se leen los `.htaccess` y si funciona `mod_rewrite`.
- Que no se pueden abrir `/config.php`, `/src/`, `/sql/`, `/vendor/`, `/.git/` ni `/cron/`.
- Si `/api/fase` ya responde.

### Pasos

1. Genera una clave al azar (PowerShell):
   ```powershell
   $b = New-Object byte[] 24; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); [Convert]::ToBase64String($b)
   ```
2. En tu ordenador, copia `herramientas/comprobar-hosting.config.ejemplo.php` como `comprobar-hosting.config.php`. Rellena la clave, la fecha `caduca` y los datos de la BD del panel. Git no lo sube (`herramientas/.gitignore`).
3. Sube por FTPS `comprobar-hosting.php` y `comprobar-hosting.config.php` a la carpeta pública del dominio. Si quieres probar `/imagenes/`, crea antes la carpeta `imagenes/`.
4. Abre `https://elhiloquenosune.es/comprobar-hosting.php` y escribe la clave. La página sube unos 40 MB de prueba: tarda un poco.
5. **Cron:** en el panel del hosting, programa cada minuto:
   ```
   php <ruta que enseña la página>/comprobar-hosting.php cron
   ```
   Recarga la página a los 3 minutos. Tiene que salir el intervalo (60 s) y la versión de PHP del cron, que puede no ser la de la web.
6. Pulsa **Copiar el informe** y pásalo al grupo. No lleva contraseñas.
7. **Borra del hosting** `comprobar-hosting.php`, `comprobar-hosting.config.php` y `comprobar-hosting-cron.log`, y quita la tarea del cron. Aunque se olvide, el script deja de responder desde el día siguiente a `caduca`.

### Qué hacer si algo sale en FALLO

| Fallo | Qué hacer |
| --- | --- |
| No se leen los `.htaccess` o no funciona `mod_rewrite` | Es nginx sin Apache. Mandar `docs/nginx-ejemplo.conf` al soporte del hosting. Avisar a las partes 1, 8 y 11: sus `.htaccess` no servirán |
| `Authorization` no llega a PHP | Con Apache, en `api/.htaccess` (parte 1): `CGIPassAuth On` o `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1`. Con nginx, la línea `fastcgi_param HTTP_AUTHORIZATION` de `docs/nginx-ejemplo.conf` |
| `PUT`, `PATCH` o `DELETE` no llegan | Pedirlo al soporte del hosting: el front los usa y las rutas no pueden cambiar |
| Límites de subida o memoria bajos | Ponerlos en el panel (ajustes de PHP). Si no se puede, crear un `.user.ini` en la carpeta pública con `upload_max_filesize = 10M`, `post_max_size = 21M` y `memory_limit = 256M` |
| La subida da 413 sin JSON | Es el límite del servidor web (`client_max_body_size`), no el de PHP: pedir 21 MB al soporte |
| **Un `.php` se ejecuta en `/imagenes/`** | **No se abre la subida** hasta que dé 403. Con Apache, el `.htaccess` de la parte 8; con nginx, el bloque `location ^~ /imagenes/` |
| Se puede descargar algo privado | Mover `config.php`, `src/`, `vendor/` y `cron/` fuera de la carpeta pública. Si no hay carpeta privada, bloquearlos (`.htaccess` o nginx) |
| No conecta a `mail.victoriafp.com:587` | El hosting bloquea el puerto. Pedir al soporte que lo abra. Si no, decidir con el líder otro SMTP (parte 6) |
| No hay cron | Plan B del plan de migración: un servicio de cron externo que llame al script por HTTPS con una clave secreta (parte 13) |
| La BD no está en UTC o no da `READ COMMITTED` | Avisar a la parte 2: `src/nucleo/Bd.php` lo fija en cada conexión |

## 3. Estructura en el hosting

Si el hosting tiene una carpeta **fuera** de la pública (la página de comprobación lo dice), lo privado va ahí:

```
<carpeta privada>/
  config.php           el real, solo en el hosting
  src/                 núcleo y módulos
  vendor/              firebase/php-jwt y phpmailer
  cron/avisos.php      lo ejecuta el cron (parte 13)
<carpeta pública>/
  index.html, css/, js/...   el front
  api/index.php        único punto de entrada de la API
  api/.htaccess        si hay Apache (parte 1)
  imagenes/            las fotos subidas, con su .htaccess (parte 8)
```

Si no hay carpeta privada, todo va en la pública y lo privado se bloquea (sección 2, «Se puede descargar algo privado»). Dónde busca `api/index.php` a `src/` y a `config.php` lo fija la parte 1.

`sql/`, `pruebas/`, `docs/`, `herramientas/` y `.git/` **no se suben**.

## 4. Subir el código por FTP

1. Usar **FTPS** (FileZilla: «FTP sobre TLS explícito»). Con FTP sin cifrar, la contraseña viaja tal cual.
2. Subir lo que hay en `main` después de que el líder fusione, nunca una rama a medias.
3. `vendor/` se genera en tu ordenador, con el mismo PHP que el hosting (8.4):
   ```powershell
   composer install --no-dev --optimize-autoloader
   ```
   y se sube la carpeta entera.
4. **Nunca** se borra ni se sobrescribe `imagenes/` en el hosting: ahí están las fotos de los concursantes.
5. Después de cada subida: `GET /api/fase` responde y el front carga.

## 5. `config.php` del hosting

Se copia el `config.ejemplo.php` de la parte 1 como `config.php` y se rellena **en el hosting**. Los nombres de las claves los fija la parte 1. Los ajustes que existen son los del `.env.example` del Java:

| Ajuste | Valor en el hosting |
| --- | --- |
| Base de datos | Host, nombre, usuario y contraseña del panel. El host **no** es `localhost` |
| Clave del JWT y clave del hash | 32 caracteres o más, distintas entre sí. Se generan con el comando de la sección 2, paso 1 |
| URL pública | `https://elhiloquenosune.es` (sin `/` al final). Va en los enlaces de los correos |
| Admin inicial | Email y contraseña del admin real. Solo se usan si no existe ninguno |
| Correo | `mail.victoriafp.com`, puerto `587`, usuario, contraseña, remitente y nombre «El hilo que nos une» |
| Pausa entre correos masivos | La parte 13 manda unos 10 por minuto (límite: 720 por hora) |
| CAPTCHA | Activado, con la clave **secreta** de Turnstile. En Cloudflare → Turnstile, `elhiloquenosune.es` en los *hostnames* del widget |
| Google | El ID de cliente (el mismo que el `main.js` del front) |
| Límites de peticiones | Login 30 por minuto. Registro 30, reenvío 10 y «olvidé» 10, cada 10 minutos |
| Fotos | Carpeta `imagenes/`, URL `https://elhiloquenosune.es/imagenes/` |

Los ajustes del FTP y de Swagger del Java no existen en PHP: las fotos se guardan en `imagenes/` directamente y no hay Swagger.

## 6. Base de datos

1. La BD ya existe en el panel (MySQL 8.4.13, `utf8mb4`).
2. phpMyAdmin → la BD → **Importar** → `sql/esquema.sql` (parte 2). Una sola vez.
3. Después, los `sql/cambios/NNN_*.sql` en orden, cada uno una sola vez. Apuntad cuáles están aplicados.
4. **No** se carga `sql/datos-prueba.sql` en el hosting.
5. **Copias:** del 6 al 16 de diciembre, cada día, phpMyAdmin → **Exportar** (SQL), guardado **fuera** del hosting. Y una copia de `imagenes/` por FTP. Preguntad al hosting si además hace copias.

## 7. Cron

- Panel del hosting → tareas programadas → cada minuto:
  ```
  php <ruta privada>/cron/avisos.php
  ```
  Usad el mismo `php` que pasó la prueba de la sección 2: el de la línea de comandos puede ser otra versión.
- `cron/avisos.php` no se puede abrir desde la web.
- Sin cron, el plan B de la sección 2.

## 8. HTTPS y dominio

- Certificado activo en `elhiloquenosune.es` y redirección de `http://` a `https://`.
- `.com`, `.info` y `.store` **redirigen** a `elhiloquenosune.es`. Si no, los enlaces de los correos y el CAPTCHA solo funcionan en uno (`GUIA.md`, sección 11).
- Si el dominio pasa por **Cloudflare**:
  - Modo SSL **Full (strict)**, no *Flexible*.
  - La IP real del visitante llega en `CF-Connecting-IP` (parte 11).
  - Regla de caché para `/imagenes/` de **5 minutos**, para que una foto retirada deje de verse pronto (`GUIA.md`, «Caché de Cloudflare y fotos retiradas»).
- Front y API en el **mismo dominio**: sin CORS. El Java en producción no permite ningún otro origen.

## 9. `/imagenes/`

Las fotos se ven, pero en esa carpeta **no se ejecuta nada**:
- Con Apache, el `.htaccess` de la parte 8.
- Con nginx, el bloque `location ^~ /imagenes/` de `docs/nginx-ejemplo.conf`.

Se comprueba con la sección 2 (filas «/imagenes/») **antes** de abrir la subida el 6 de diciembre a las 10:00. Las fotos no van a Git: se copian por FTP (sección 6).

## 10. Ensayos generales con el front

Con fechas de prueba (`PUT /api/admin/configuracion`) para pasar por cada fase. El contacto del front recorre las pantallas y apunta, por ruta, si funciona igual que con el Java.

| Ensayo | Rutas |
| --- | --- |
| **5 dic** (oleada A) | `POST /api/auth/registro`, `GET /api/auth/verificar`, `POST /api/auth/reenviar-verificacion`, `POST /api/auth/login`, `GET /api/auth/yo`, `POST /api/auth/olvide-password`, `POST /api/auth/restablecer-password`, `POST /api/cuenta/cambiar-password`, `POST /api/auth/google`, `POST /api/admin/correo/prueba`, `POST /api/jerseys`, `GET /api/jerseys/mios`, `GET /api/fase`, `GET /api/admin/configuracion`, `PUT /api/admin/configuracion`, `GET /api/jerseys`, `GET /api/admin/usuarios`, `PATCH /api/admin/usuarios/{id}/activo`, `GET /api/admin/jerseys`, `POST /api/admin/jerseys/{id}/eliminar` |
| **9 dic** (oleada B) | `POST /api/votos`, `GET /api/votos/pendientes`, `GET /api/votos/mios`, `POST /api/cuenta/borrar`, `GET /api/admin/votos`, `PATCH /api/admin/votos/{id}/anular`, `GET /api/ranking`, `GET /api/admin/sospechosos`, y el aviso de inicio de la votación (cron) |
| **12 dic** (oleada C) | `GET /api/jurado/categorias`, `GET /api/jurado/jerseys`, `PUT /api/jurado/ganadores/{categoria}`, `DELETE /api/jurado/ganadores/{categoria}`, `GET /api/resultados`, `GET /api/admin/resultados`, y los avisos de jurado y resultados (cron) |

Al acabar cada ensayo, se vuelven a poner las fechas reales del concurso.

## 11. Casos de prueba de la parte 5

Los marcados con ⚙ los hace `comprobar-hosting.php`; los demás, a mano. El resultado de cada uno va en la descripción del PR.

| # | Caso | Esperado | Resultado |
| --- | --- | --- | --- |
| 1 | ⚙ PHP de la web | ≥ 8.1 y 64 bits | pendiente |
| 2 | ⚙ Extensiones | `pdo_mysql`, `gd` (JPEG y PNG), `fileinfo`, `openssl`, `curl`, `mbstring` | pendiente |
| 3 | ⚙ Límites | `upload_max_filesize` ≥ 10M, `post_max_size` ≥ 21M, `memory_limit` ≥ 256M | pendiente |
| 4 | ⚙ Conexión PDO con la BD | Conecta | pendiente |
| 5 | ⚙ Hora de la BD | `NOW()` = `UTC_TIMESTAMP()` tras `SET time_zone` | pendiente |
| 6 | ⚙ Aislamiento | `READ-COMMITTED` | pendiente |
| 7 | ⚙ Voto único (columna calculada) | 2.º voto válido da 1062; tras uno anulado, no | pendiente |
| 8 | `sql/esquema.sql` en MySQL 8.4.13 y en MariaDB de XAMPP | Se carga sin errores | pendiente |
| 9 | ⚙ `mail.victoriafp.com:587` | Conecta y STARTTLS con certificado válido | pendiente |
| 10 | ⚙ HTTPS saliente | Google y Turnstile responden | pendiente |
| 11 | ⚙ Cron | Corre cada 60 s con PHP ≥ 8.1 | pendiente |
| 12 | `cron/avisos.php` desde la web | 403 o 404 | pendiente |
| 13 | ⚙ Métodos | `GET`, `POST`, `PUT`, `PATCH` y `DELETE` llegan a PHP | pendiente |
| 14 | ⚙ `Authorization: Bearer` | Llega a PHP | pendiente |
| 15 | ⚙ `.htaccess` y `mod_rewrite` | Se leen y funciona (o reglas de nginx puestas) | pendiente |
| 16 | `GET /api/fase` | JSON con `"fase"` | pendiente |
| 17 | `GET /api/no-existe` | 404 `{"codigo":"NO_ENCONTRADO","mensaje":"La ruta no existe","campos":null}` | pendiente |
| 18 | ⚙ Una foto de casi 10 MB | Llega a PHP | pendiente |
| 19 | ⚙ Dos fotos de casi 10 MB | Llegan las dos | pendiente |
| 20 | Una foto de más de 10 MB en `POST /api/jerseys` | 413 `ARCHIVO_DEMASIADO_GRANDE`, «La foto no puede pasar de 10 MB» | pendiente |
| 21 | ⚙ Un `.jpg` en `/imagenes/` | Se ve (`image/jpeg`) | pendiente |
| 22 | ⚙ `.php`, `.phtml`, `.php5`, `.phar` en `/imagenes/` | No se ejecutan (403) | pendiente |
| 23 | ⚙ `/config.php`, `/src/`, `/sql/`, `/vendor/`, `/.git/` | 403 o 404 | pendiente |
| 24 | Un error de PHP en una ruta | El JSON de error, sin rutas ni contraseñas | pendiente |
| 25 | ⚙ HTTPS | La página llega por HTTPS | pendiente |
| 26 | `http://elhiloquenosune.es` | Redirige a `https://` | pendiente |
| 27 | `.com`, `.info`, `.store` | Redirigen a `elhiloquenosune.es` | pendiente |
| 28 | ⚙ IP real | Si hay Cloudflare, llega `CF-Connecting-IP` | pendiente |
| 29 | `POST /api/admin/correo/prueba` | Llega a Gmail y a Outlook, con logo y sin ir a spam | pendiente |
| 30 | El front en el mismo dominio | Sin errores de CORS en la consola | pendiente |
| 31 | Ensayos del 5, 9 y 12 dic | Todas las pantallas funcionan con el PHP | pendiente |
| 32 | Copia de la BD y de `imagenes/` | Exportación diaria fuera del hosting | pendiente |
| 33 | Al acabar | `comprobar-hosting*` borrados del hosting y su tarea de cron quitada | pendiente |
