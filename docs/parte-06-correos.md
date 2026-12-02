# Parte 6 · Correos

Traducción de `correo/CorreoService.java` y de la ruta `POST /api/admin/correo/prueba` de `AdminController.java`.

| Archivo | Qué hay |
| --- | --- |
| `src/correo/correo.php` | Lo único que hay que cargar: `require_once __DIR__ . '/../correo/correo.php';` |
| `src/correo/plantillas.php` | Los textos de cada correo (texto plano + HTML), letra por letra los del Java |
| `src/correo/envio.php` | El envío con PHPMailer y las funciones que usan las demás partes |
| `src/correo/logo.png` | El logo, que va dentro de cada correo (`cid:logo`) |
| `api/rutas/correo.php` | `POST /api/admin/correo/prueba` |
| `pruebas/correo/` | Las pruebas, con un servidor de correo falso |

## Para las demás partes

Cada función envía el correo en ese momento y **nunca falla**: si el servidor de correo no responde, se apunta en el log y sigue (en el Java iban en segundo plano). Por eso:

- **Llamadlas DESPUÉS de `commit()`**. Si la transacción falla, no se llama y no sale nada (el Java esperaba al commit él solo; PHP no puede).
- Los enlaces se construyen con la URL pública de `config.php`, nunca con la cabecera `Host`.

| Parte | Función |
| --- | --- |
| 3 | `enviarVerificacion(string $email, string $nombre, string $enlace): void` |
| 4 | `enviarRecuperacionPassword(string $email, string $nombre, string $enlace): void` |
| 10 | `enviarJerseyEliminado(string $email, string $nombre, string $motivo, bool $puedeResubir): void` (`$puedeResubir` = la fase es `SUBIDA`) |
| 12, 14 | `enviarVotoAnulado(string $email, string $nombre, int $puntos, string $motivo): void` |

### Parte 13: los avisos a todos

Las tres funciones de los avisos **no envían**: devuelven un mensaje por persona, para guardarlo en `correos_pendientes` y mandarlo poco a poco desde el cron.

```php
mensajesVotacionAbierta(array $destinatarios, DateTimeInterface|string $finVotacion, string $enlace): array
mensajesVotacionCerrada(array $destinatarios, DateTimeInterface|string $publicacion, string $enlace): array
mensajesResultados(array $destinatarios, array $premios, array $premioPorEmail, string $enlace): array
```

- `$destinatarios`: `[['email' => ..., 'nombre' => ...], ...]`.
- Las fechas, en UTC: un `DateTime` o el texto de la base de datos (`'2026-12-13 11:00:00'`). En el correo salen en hora de España: «13 de diciembre a las 12:00».
- `$premios`: `[['premio' => 'El más navideño', 'autor' => 'Ana' o null si quedó desierto], ...]`.
- `$premioPorEmail`: `['email del ganador' => 'nombre del premio']`; a esos les llega además la enhorabuena.
- Cada mensaje es `['para' => ..., 'asunto' => ..., 'texto' => ..., 'html' => ...]`. Se envía con `enviarMensaje($mensaje)`, que **sí lanza** una excepción si falla: así se queda pendiente y se reintenta.

## config.php

La parte 1 tiene que añadir esto a `config.ejemplo.php`:

```php
'correo' => [
    // Servidor SMTP. Vacío = no se envía nada: los correos se escriben en archivo_local (solo en desarrollo).
    // En el hosting NUNCA vacío: sin correo nadie puede activar su cuenta.
    'host' => 'mail.victoriafp.com',
    'puerto' => 587,              // siempre con STARTTLS
    'usuario' => '',              // la cuenta de correo
    'password' => '',             // solo en config.php, nunca en Git
    'remitente' => '',            // vacío = el usuario (Gmail y otros lo exigen)
    'nombre_remitente' => 'El hilo que nos une',
    'archivo_local' => '',         // sin SMTP, dónde escribir los correos (fuera de Git); vacío = el log de PHP
],
```

## La ruta `POST /api/admin/correo/prueba`

Solo ADMIN. Envía un correo de prueba **ahora** al email del admin, o a `?para=otro@email.com`.

| Respuesta | Cuándo |
| --- | --- |
| `200 {"mensaje": "Correo de prueba enviado a <email>. Revisa la bandeja (y el spam)."}` | Ha salido |
| `401 NO_AUTENTICADO` / `403 SIN_PERMISO` | Sin sesión / no es admin |
| `503 CORREO_NO_CONFIGURADO` | `correo.host` vacío |
| `503 CORREO_NO_ENVIADO` | El servidor de correo falla; el mensaje trae su error |

## Pruebas

```
php pruebas/correo/casos.php
```

Necesita PHPMailer (`composer install`, o la variable `PRUEBAS_PHPMAILER` con la carpeta `src/` de PHPMailer). Arranca un servidor SMTP falso con STARTTLS, como GreenMail en el Java: no sale nada a internet. Lo que no puede probar (que llegue a Gmail y Outlook sin ir a spam) se prueba a mano en el hosting con esta ruta.
