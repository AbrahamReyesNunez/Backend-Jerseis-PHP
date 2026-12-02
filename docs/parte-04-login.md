# Parte 4 · Login, contraseñas y Google

| Ruta | Qué hace |
|---|---|
| `POST /api/auth/login` | `{email, password}` → `{token, expiraEnSegundos, usuario}`. 401 `CREDENCIALES_INCORRECTAS` (mismo mensaje si falla el email o la contraseña), 403 `CUENTA_NO_VERIFICADA` o `CUENTA_BLOQUEADA`. Límite LOGIN (parte 11). |
| `GET /api/auth/yo` | `{id, email, nombre, rol}` del usuario de la sesión. |
| `POST /api/auth/olvide-password` | `{email}` → manda un enlace de 1 hora a `/restablecer-password.html?token=…`. Responde lo mismo aunque la cuenta no exista. Límite RECUPERAR_PASSWORD. |
| `POST /api/auth/restablecer-password` | `{token, password}` → contraseña nueva. El token se guarda como HMAC y vale una sola vez. 400 `ENLACE_NO_VALIDO` o `ENLACE_CADUCADO`. Cierra todas las sesiones (`version_sesion` + 1). |
| `POST /api/cuenta/cambiar-password` | `{passwordActual, passwordNueva}` → `{token, …}` nuevo; los tokens de antes dejan de valer. 400 `PASSWORD_INCORRECTA`. Límite LOGIN. |
| `POST /api/auth/google` | `{credential, nombre?, mayorDe18?, aceptaPrivacidad?, aceptaConsentimiento?}` → el mismo `{token, …}` que el login. La primera vez crea la cuenta (400 `REGISTRO_GOOGLE_INCOMPLETO` si faltan el nombre o las casillas); si ya había una cuenta verificada con ese email, la enlaza. Límite LOGIN. |

Las contraseñas nuevas siguen las reglas del registro (parte 3): de 8 a 32 caracteres.

## Google

`src/auth/google.php` comprueba el ID token como la librería de Google del Java: firma (claves públicas de Google, que se guardan en un archivo temporal el tiempo que dice Google), emisor `accounts.google.com`, `aud` = `google.client_id` de `config.php`, fechas con 5 minutos de margen y `email_verified`. Si falta `google.client_id`: 503 `GOOGLE_NO_CONFIGURADO`; si no se puede conectar con Google: 503 `GOOGLE_NO_DISPONIBLE`; si el token no vale: 401 `GOOGLE_TOKEN_INVALIDO`.

En el hosting hace falta la extensión `curl` (o `allow_url_fopen`) y salida HTTPS a `www.googleapis.com` (lo comprueba la herramienta de la parte 5).

Pruebas de Google, sin base de datos ni Internet: `php pruebas/auth/google.php`. El resto, en `pruebas/flujo/casos.php`.
