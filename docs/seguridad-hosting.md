# Seguridad en el hosting (para la parte 5)

Lo que sale de la revisión de seguridad y no se arregla en el código, sino al subir la web. Todo está ya preparado en el repositorio: hay que comprobar que en el hosting funciona.

## 1. Apache o nginx

Según lo que diga `comprobar-hosting.php` («Se leen los .htaccess»):

- **Apache:** se suben tal cual los `.htaccess` del repositorio:
  - `.htaccess` (raíz): bloquea `config.php`, `composer.*`, `vendor/`, `sql/`, `pruebas/`, `docs/`, `cron/`, `herramientas/` y `src/`, y pone las cabeceras de seguridad. A las páginas del front les pone la **CSP** y `X-Frame-Options: SAMEORIGIN`.
  - `sql/`, `pruebas/`, `docs/`, `cron/`, `herramientas/` y `src/`: cada una con su `.htaccess` que lo bloquea todo, por si la raíz no es la del dominio.
  - `imagenes/.htaccess`: solo deja ver `nombre.jpg` y apaga PHP.
  - `api/.htaccess`: el de la parte 1.
- **nginx:** mandar al soporte `docs/nginx-ejemplo.conf`. Ya tiene los bloqueos, las cabeceras y la CSP.

Si el front y el backend van en carpetas públicas distintas, la parte de «Cabeceras de seguridad» del `.htaccess` de la raíz (o el bloque `location ~* \.html?$` de nginx) va en la carpeta del front.

## 2. Comprobar las cabeceras

Con la web subida, en la consola del navegador (F12):

1. **Network → cualquier página .html:** tienen que salir `Content-Security-Policy`, `X-Frame-Options: SAMEORIGIN`, `Strict-Transport-Security`, `X-Content-Type-Options: nosniff` y `Referrer-Policy`.
2. **Console:** no puede salir ningún error «Refused to load… Content Security Policy». Probad la portada, entrar (también el botón de Google), crear cuenta (con el CAPTCHA), participar (con la vista previa de la foto), votar y el panel de admin. Si algo de Google o de Cloudflare sale bloqueado, se añade su dirección a la CSP.
3. `https://elhiloquenosune.es/sql/esquema.sql`, `/pruebas/`, `/config.php`, `/composer.json` y `/vendor/` tienen que dar 403 o 404.
4. `https://elhiloquenosune.es/imagenes/` (sin foto) tiene que dar 403, y una foto `.jpg`, verse.

## 3. La IP de los visitantes

El límite de peticiones (parte 11) cuenta por IP. Si el hosting pone un proxy delante de PHP (por ejemplo nginx delante de Apache), `REMOTE_ADDR` puede ser la IP del proxy: entonces **todos los visitantes compartirían el mismo límite** (30 logins por minuto para toda la web) y cualquiera podría dejar sin entrar a los demás.

Cómo comprobarlo: `comprobar-hosting.php` enseña `REMOTE_ADDR` y las cabeceras de IP. Abridlo desde dos redes distintas (el wifi del centro y los datos del móvil): `REMOTE_ADDR` tiene que cambiar y ser la IP pública de cada una. Si sale siempre una IP interna (`127.x`, `10.x`, `172.16-31.x`, `192.168.x`), avisad a la parte 11: hay que fiarse de la cabecera del proxy (`X-Forwarded-For` o `X-Real-IP`), y solo cuando la petición venga de ese proxy.

Con Cloudflare delante no hay problema: `CF-Connecting-IP` ya se usa, y solo si la petición viene de Cloudflare.

## 4. Antes de abrir

- `config.php` del hosting: `admin.password` nueva, de 12 caracteres o más. `sql/crear-admin.php` se niega a crear el admin con `admin12345` o con una más corta.
- `captcha.activado => true` y `captcha.secreto` con la clave secreta de Turnstile. Si se queda en `false` (lo que trae el ejemplo), el CAPTCHA se ve en la web pero **no se comprueba**.
- `correo.host` puesto: con `url_publica` en `https`, sin servidor de correo toda la API responde 500 (en el log: «Falta correo.host…»), igual que el Java no arrancaba. Después, mandad el correo de prueba desde el panel de admin.
- `display_errors = Off` (lo comprueba `comprobar-hosting.php`).
- Borrar del hosting `comprobar-hosting.php`, su `config` y su log en cuanto se haya usado.
- Los logs de PHP llevan emails (fallos de correo): no pueden estar en la carpeta pública.
