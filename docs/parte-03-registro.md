# Parte 3 · Registro y verificación del email

Responsable: David. Rama: `parte3-david`.

Rutas: `POST /api/auth/registro`, `GET /api/auth/verificar` y `POST /api/auth/reenviar-verificacion`. Las tres son públicas.

Java de referencia: `auth/AuthController`, `auth/AuthService` (registrar, verificar y reenviarVerificacion), `auth/dto/AuthDtos`, `usuario/NormalizadorEmail`, `auth/DetectorCorreoTemporal` y `auth/TokenVerificacion`. Casos sacados de `FlujoCompletoTest`, `NormalizadorEmailTest`, `DetectorCorreoTemporalTest` y `VerificadorCaptchaTest`.

## Archivos

| Archivo | Qué hace |
|---|---|
| `api/rutas/registro.php` | Las 3 rutas |
| `src/registro/registro.php` | Registrar, verificar y reenviar (`AuthService`), y los tokens del correo |
| `src/registro/datos.php` | Leer y validar el JSON de entrada (`AuthDtos`) |
| `src/registro/email.php` | `normalizarEmail()`, `esCorreoTemporal()` y `esEmailValido()` (el `@Email` del Java) |
| `src/registro/correos-temporales.txt` | La lista de dominios temporales, la misma que en el Java (10.455 dominios) |
| `pruebas/registro/casos.php` y `servidor.php` | Las pruebas (como las de la parte 10) |

## Las rutas

### `POST /api/auth/registro` → `201 {"mensaje": "Cuenta creada. Revisa tu correo para activarla."}`

Entra `{email, nombre, password, aceptaPrivacidad, aceptaConsentimiento, mayorDe18, captchaToken}`. El orden es el del Java:

1. JSON que no es un objeto, o un campo con un tipo que no toca → `400 JSON_INVALIDO`.
2. Validación → `400 DATOS_INVALIDOS`, con un mensaje por campo en `campos`:

   | Campo | Mensajes |
   |---|---|
   | `email` | "El email es obligatorio" · "No es un email válido" · "el tamaño debe estar entre 0 y 254" |
   | `nombre` | "El nombre es obligatorio" · "El nombre debe tener entre 2 y 60 caracteres" |
   | `password` | "La contraseña es obligatoria" · "La contraseña debe tener entre 8 y **32** caracteres" |
   | `aceptaPrivacidad` | "Debes aceptar la política de privacidad" |
   | `aceptaConsentimiento` | "Debes dar tu consentimiento" |
   | `mayorDe18` | "Debes tener 18 años o más para participar" |
   | `captchaToken` | "el tamaño debe estar entre 0 y 2048" (puede faltar: lo comprueba la parte 11) |

3. `comprobarLimite(LIMITE_REGISTRO)` → `429 DEMASIADAS_PETICIONES` (30 cada 10 minutos por IP). Un 400 de los pasos 1 y 2 no gasta intentos, como en el Java.
4. `verificarCaptcha()` → `400 CAPTCHA_OBLIGATORIO`, `400 CAPTCHA_INVALIDO` o `503 CAPTCHA_NO_DISPONIBLE`.
5. Correo temporal (también sus subdominios) → `400 EMAIL_TEMPORAL` "No se admiten correos temporales. Regístrate con tu correo habitual."
6. Ya hay una cuenta con ese email normalizado (sin puntos ni `+alias` en Gmail; `googlemail.com` = `gmail.com`) → `409 EMAIL_YA_REGISTRADO` "Ya existe una cuenta con ese email". Si dos llegan a la vez, la segunda choca con el `UNIQUE` → `409 CONFLICTO` "La operación choca con datos existentes".
7. Guarda la cuenta **sin verificar**: email y nombre sin los espacios de los extremos, bcrypt de fuerza 10, `rol` USUARIO, `activo` 1, `privacidad_version` "2026-12", las fechas del consentimiento, `mayor_18_confirmado` 1 y el HMAC de la IP (nunca la IP). Y un token de 43 caracteres que caduca en 24 horas.
8. **Después del commit**, manda el correo con `URL_PUBLICA/api/auth/verificar?token=…`. Si el correo falla, se apunta en el log y la respuesta sigue siendo 201: la persona puede pedir otro con «reenviar».

### `GET /api/auth/verificar?token=…` → `302` a `URL_PUBLICA/verificacion.html?resultado=…`

| Resultado | Cuándo |
|---|---|
| `ok` | Token bueno: la cuenta queda verificada y el token gastado. También si el token ya se usó y la cuenta ya está verificada (doble clic) |
| `caducado` | Han pasado 24 horas, o el token se anuló al pedir otro y la cuenta sigue sin verificar |
| `invalido` | El token no existe (o es de «olvidé mi contraseña») |

No mira si la cuenta está bloqueada (el Java tampoco). Sin `?token=` → `500 ERROR_INTERNO`, igual que el Java.

### `POST /api/auth/reenviar-verificacion` → `200 {"mensaje": "Si la cuenta existe y no está verificada, te hemos enviado otro correo."}`

- `{email}` vacío → `400 DATOS_INVALIDOS` "no debe estar vacío"; mal formado → "debe ser una dirección de correo electrónico con formato correcto". Otro tipo → `400 JSON_INVALIDO`.
- `comprobarLimite(LIMITE_REENVIAR_VERIFICACION)` → `429` (10 cada 10 minutos).
- Busca por email normalizado. Si la cuenta existe y no está verificada: anula sus enlaces anteriores, crea otro y manda el correo **al email guardado** (no al escrito). Si no existe o ya está verificada, no hace nada. La respuesta es siempre la misma, para no revelar qué emails están registrados.

## Decisiones

Consultadas con el responsable de la parte (David):

1. **Contraseña de 8 a 32 caracteres** (el Java permite 72). **Cambia el contrato:** hay que avisar al líder, al front (su validación y el texto del formulario) y a la parte 4 (`restablecer-password` y `cambiar-password` usan "las mismas reglas que el registro"). Si aun así pasa de 72 bytes (25 símbolos como `€`), responde `500 ERROR_INTERNO` como el Java, porque bcrypt solo mira los 72 primeros bytes.
2. **`GET /api/auth/verificar` sin `?token=`:** `500 ERROR_INTERNO`, como el Java.
3. **Tipos del JSON, como la parte 10:** un texto que llega como número o lista, o una casilla que no es `true`/`false`, da `400 JSON_INVALIDO`. Una casilla que falta o llega a `null` vale `false` (el `boolean` del Java).

## Diferencias con el Java que no se ven desde el front

- El correo sale dentro de la misma petición (en PHP no hay segundo plano), pero después del commit y sin hacer fallar la respuesta, como el Java.
- Si un campo incumple dos reglas a la vez (por ejemplo, un email solo con espacios), el Java da una cualquiera; aquí, la primera de la tabla.
- Los mensajes sin texto propio son los de Hibernate Validator en español, como en la parte 10.
- `@Email` está copiado del Java: acepta tildes (`josé@correo.es`) y dominios sin punto (`ana@localhost`). Para los dominios con tildes (`ñandú.es`) usa la extensión `intl`; si el hosting no la tiene, solo se comprueba la forma.
- Una contraseña con el carácter nulo (`\u0000`) da 500: el bcrypt de PHP no la admite.

## Lo que necesito de otras partes

Las llamo con los nombres que ya usan las partes 10 y 11. Si al final se llaman de otra forma, se cambian en `api/rutas/registro.php` y `src/registro/registro.php`.

- **Parte 1:** `ruta()`, `cuerpoJson()`, `responder()`, `error()`, `config()` y `hashSeguro()`. En `config.ejemplo.php`: `'url_publica' => 'https://elhiloquenosune.es'` (sin `/` al final; es `app.url-publica` del Java) y, si se quiere, `'privacidad' => ['version_actual' => '2026-12']` (si falta, vale "2026-12").
- **Parte 2:** `bd()` y, en `sql/esquema.sql`, las columnas de `usuarios` y `tokens_verificacion` tal como quedan tras la V13. `email`, `email_normalizado` y `tokens_verificacion.token` con `UNIQUE` y `COLLATE utf8mb4_bin`; `tokens_verificacion.tipo` admite `VERIFICACION_EMAIL` y `RECUPERAR_PASSWORD`.
- **Parte 6:** `enviarVerificacion(string $email, string $nombre, string $enlace): void`, que es `CorreoService.enviarVerificacion` del Java. El nombre lo elige el usuario: tiene que ir escapado en el HTML del correo.
- **Parte 11:** `comprobarLimite()`, `LIMITE_REGISTRO`, `LIMITE_REENVIAR_VERIFICACION`, `verificarCaptcha()` e `ipRealCliente()` (rama `JuliaParte11`).

## Lo que doy a otras partes

Con `require_once` de `src/registro/email.php` o `src/registro/registro.php`:

- `\Registro\normalizarEmail($email)` y `\Registro\esCorreoTemporal($email)`: la parte 4 los necesita en el login, «olvidé mi contraseña» y Google.
- `\Registro\esEmailValido($email)`: el `@Email` del Java, para cualquier otra ruta que reciba un email.
- `\Registro\invalidarTokensPendientes($bd, $usuarioId, $tipo)`: anula los enlaces sin usar (la parte 4, con `RECUPERAR_PASSWORD`).

## Casos a probar

`php pruebas/registro/casos.php` con MySQL o MariaDB en marcha (XAMPP: usuario `root` sin contraseña). Crea y borra la base de datos `jerseys_pruebas_parte3`. Sin MySQL a mano: `PRUEBAS_SQLITE=1 php pruebas/registro/casos.php`.

Resultado: **150 de 150 OK con SQLite** (PHP 8.3). **Falta pasarlo con MySQL en XAMPP y en el hosting (PHP 8.4).**

| # | Caso | Esperado | Resultado |
|---|---|---|---|
| U1 | Normalizar: `Pepe.Garcia+concurso@Gmail.com`, `pepegarcia@googlemail.com`, `" Ana.Lopez+x@Instituto.es "` y otros | `pepegarcia@gmail.com`, `pepegarcia@gmail.com`, `ana.lopez@instituto.es`… | OK |
| U2 | Temporales: mailinator, yopmail, 10minutemail, mayúsculas, subdominios; gmail, outlook, hotmail, instituto.es y `mailinator.com@gmail.com` no | Como `DetectorCorreoTemporalTest` | OK |
| U3 | `@Email`: 15 válidos y 19 no válidos (tildes, comillas, IP, puntos seguidos, guiones en los extremos, 64/63 caracteres…) | Como Hibernate Validator | OK |
| U4 | Un dominio largo y mal formado | Responde al momento (sin ReDoS) | OK |
| R1 | Sin privacidad o sin consentimiento | `400 DATOS_INVALIDOS` con ese campo | OK |
| R2 | `mayorDe18: false` | `400`, "Debes tener 18 años o más para participar" | OK |
| R3 | `{}`, todo a `null` o textos en blanco | `400` con los 6 (o 3) campos | OK |
| R4 | Emails mal formados | "No es un email válido" | OK |
| R5 | Email de 255 caracteres | "el tamaño debe estar entre 0 y 254" | OK |
| R6 | Nombre de 1 o de 61 caracteres, o 31 emojis | "El nombre debe tener entre 2 y 60 caracteres" | OK |
| R7 | Contraseña de 7 o de 33 caracteres | "…entre 8 y 32 caracteres" | OK |
| R8 | `captchaToken` de 2049; nada de R1–R8 crea cuentas | "el tamaño debe estar entre 0 y 2048" | OK |
| R9 | JSON roto, vacío, lista, email número, nombre lista, casilla `"true"` o `1` | `400 JSON_INVALIDO` | OK |
| R10 | Casillas que faltan o a `null` | Valen `false` → `DATOS_INVALIDOS` | OK |
| R11 | Un 400 | No gasta intentos ni llama al CAPTCHA | OK |
| R12 | Límite agotado | `429`, sin CAPTCHA ni cuenta | OK |
| R13 | CAPTCHA sin token, rechazado o Cloudflare caído | `400`/`400`/`503`; sí gasta intento; sin cuenta | OK |
| R14 | `tramposo@mailinator.com` (FlujoCompletoTest), mayúsculas, subdominio | `400 EMAIL_TEMPORAL`, sin cuenta | OK |
| R15 | Registro correcto | `201` y el mensaje exacto | OK |
| R16 | Lo guardado | Ver paso 7; nombre `" A "` pasa y se guarda `"A"`, como el Java | OK |
| R17 | El token | 43 caracteres Base64 URL, sin usar, caduca en 24 h | OK |
| R18 | El correo | A su email, con su nombre y el enlace exacto | OK |
| R19 | `pepe.perez@gmail.com` y después `pepeperez+otra@gmail.com` (FlujoCompletoTest), `PEPE.PEREZ@googlemail.com`… | `409 EMAIL_YA_REGISTRADO`; la primera queda sin verificar | OK |
| R20 | Mismo email con mayúsculas o `+alias` en otro dominio | `409 EMAIL_YA_REGISTRADO` | OK |
| R21 | Cuenta borrada (parte 12) y el mismo email otra vez (FlujoCompletoTest) | `201` | OK |
| R22 | Falla el servidor de correo | `201`, la cuenta y el token existen | OK |
| R23 | 25 `€` (75 bytes) / 32 `ñ` (64 bytes) / 8 caracteres y 30 emojis de nombre | `500` sin cuenta / `201` / `201` | OK |
| R24 | Email repetido que no se ve al comprobar | `409 CONFLICTO`, sin correo | OK |
| R25 | 8 registros a la vez con el mismo email | 1 cuenta, 7 respuestas `409` | OK (repetir con MySQL) |
| V1 | Enlace del correo (FlujoCompletoTest) | `302` a `…?resultado=ok`; verificada y token gastado | OK |
| V2 | Doble clic | `ok` | OK |
| V3 | Token inventado, vacío o con otras mayúsculas | `invalido` | OK |
| V4 | Token de hace más de 24 h | `caducado`, sin verificar | OK |
| V5 | Caducado pero ya usado y con la cuenta verificada | `ok` | OK |
| V6 | Sin `?token=`, o `token[]=x` | `500 ERROR_INTERNO`, sin redirección | OK |
| V7 | Cuenta bloqueada | `ok` y verificada (el Java no mira `activo`) | OK |
| V8 | Token de «olvidé mi contraseña» | `invalido` | OK |
| E1 | Reenviar: `{}`, en blanco, mal formado, número, JSON roto | `400` con los mensajes de arriba; no gasta intentos | OK |
| E2 | Límite agotado | `429`, sin correo | OK |
| E3 | Email que no existe | `200`, mismo texto, sin correo | OK |
| E4 | Cuenta ya verificada | `200`, sin correo ni token | OK |
| E5 | Sin verificar | `200`, correo nuevo; el enlace viejo da `caducado` y el nuevo `ok` | OK |
| E6 | Con `+alias`, sin puntos, en mayúsculas | El correo va al email guardado | OK |
| E7 | Cuenta bloqueada sin verificar | Se reenvía (como el Java) | OK |
| E8 | Falla el servidor de correo | `200` | OK |

Pendientes de probar cuando estén las partes 1, 2, 6 y 11 (en XAMPP y en el hosting):

| # | Caso | Esperado |
|---|---|---|
| P1 | Registrarse desde el front, recibir el correo y pulsar el enlace | Llega a `verificacion.html?resultado=ok` y se puede entrar |
| P2 | 31 registros en 10 minutos desde la misma IP | El 31 da `429` |
| P3 | Registro con un `captchaToken` inventado y el secreto de verdad | `400 CAPTCHA_INVALIDO` |
| P4 | 11 reenvíos en 10 minutos | El 11 da `429` |
| P5 | Login sin verificar (parte 4) | `403 CUENTA_NO_VERIFICADA` |

## Probarlo a mano

```bash
curl -i -X POST https://elhiloquenosune.es/api/auth/registro -H 'Content-Type: application/json' \
  -d '{"email":"ana@ejemplo.com","nombre":"Ana","password":"password123","aceptaPrivacidad":true,"aceptaConsentimiento":true,"mayorDe18":true,"captchaToken":"XXXX.DUMMY.TOKEN.XXXX"}'
curl -i 'https://elhiloquenosune.es/api/auth/verificar?token=EL_TOKEN_DEL_CORREO'
curl -i -X POST https://elhiloquenosune.es/api/auth/reenviar-verificacion -H 'Content-Type: application/json' -d '{"email":"ana@ejemplo.com"}'
```

El token de prueba `XXXX.DUMMY.TOKEN.XXXX` solo vale con el secreto de prueba de Cloudflare (ver `docs/parte-11-seguridad.md`).
