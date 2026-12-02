<?php
/**
 * CAPTCHA del registro con Cloudflare Turnstile (traducción de auth/VerificadorCaptcha.java).
 *
 *   1. El FRONT muestra el widget de Turnstile (con la clave PÚBLICA, "sitekey").
 *   2. Cuando la persona lo supera, el widget le da al front un TOKEN de un solo uso.
 *   3. El front lo manda en el registro, en el campo "captchaToken".
 *   4. El BACKEND (esta función) le pregunta a Cloudflare, con la clave SECRETA, si es bueno.
 *
 * El paso 4 es imprescindible: si solo lo comprobara el front, un script se saltaría el
 * CAPTCHA llamando a la API directamente.
 *
 * Uso (parte 3, en POST /api/auth/registro, DESPUÉS de comprobarLimite(LIMITE_REGISTRO) y
 * ANTES de abrir la transacción del registro, para no tenerla abierta mientras contesta Cloudflare):
 *     verificarCaptcha($datos['captchaToken'] ?? null);
 */

declare(strict_types=1);

const URL_TURNSTILE = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

/**
 * Responde 400 si el token falta o Cloudflare dice que no vale, y 503 si no se puede
 * hablar con Cloudflare. Si todo va bien, no hace nada.
 *
 * @param callable|null $http solo para las pruebas: fn(string $url, array $campos): ?array
 *                            que devuelve [codigoHttp, cuerpo] o null si no hay conexión.
 */
function verificarCaptcha(mixed $token, ?callable $http = null): void
{
    if (!config('captcha.activado', true)) {
        return; // solo en desarrollo
    }
    $secreto = (string) config('captcha.secreto', '');
    if (trim($secreto) === '') {
        // El Java ni arranca así: mejor un fallo claro que un CAPTCHA que rechaza a todos
        throw new RuntimeException('El CAPTCHA está activado pero falta la clave: define captcha.secreto en config.php');
    }

    if (!is_string($token) || trim($token) === '') {
        error(400, 'CAPTCHA_OBLIGATORIO', 'Completa la verificación de seguridad antes de registrarte.');
    }

    // Cloudflare espera un formulario, no un JSON. No le mandamos la IP del usuario
    // (es opcional): así no compartimos datos personales.
    $respuesta = ($http ?? 'llamarTurnstile')(URL_TURNSTILE, ['secret' => $secreto, 'response' => $token]);

    $datos = null;
    if ($respuesta !== null && $respuesta[0] >= 200 && $respuesta[0] < 300) {
        $datos = json_decode((string) $respuesta[1], true);
    }
    if (!is_array($datos)) {
        // Cloudflare caído o sin Internet: NO dejamos pasar (si no, bastaría con esperar a un fallo)
        error_log('CAPTCHA: no se ha podido contactar con Cloudflare Turnstile ('
            . ($respuesta === null ? 'sin conexión' : 'HTTP ' . $respuesta[0]) . ')');
        error(503, 'CAPTCHA_NO_DISPONIBLE',
            'Ahora mismo no podemos comprobar la verificación de seguridad. Inténtalo en un momento.');
    }

    if (($datos['success'] ?? false) !== true) {
        error_log('CAPTCHA rechazado por Cloudflare: ' . json_encode($datos['error-codes'] ?? []));
        error(400, 'CAPTCHA_INVALIDO', 'La verificación de seguridad ha fallado o ha caducado. Vuelve a hacerla.');
    }
}

/** POST de formulario a Cloudflare. Devuelve [codigoHttp, cuerpo], o null si no hay conexión. */
function llamarTurnstile(string $url, array $campos): ?array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($campos),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_RETURNTRANSFER => true,
        // Como el Java: 5 s para conectar y 5 s para contestar. Así nadie se queda esperando.
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
    ]);
    $cuerpo = curl_exec($curl);
    $codigo = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $fallo = curl_error($curl);
    curl_close($curl);

    if ($cuerpo === false) {
        error_log('CAPTCHA: error de conexión con Cloudflare: ' . $fallo);
        return null;
    }
    return [$codigo, $cuerpo];
}
