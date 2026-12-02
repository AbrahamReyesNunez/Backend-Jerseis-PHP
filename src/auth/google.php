<?php
declare(strict_types=1);

namespace Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use RuntimeException;
use Throwable;

/*
 * Parte 4 · Comprobar el ID token de «Continuar con Google» (traducción de auth/VerificadorGoogle.java).
 *
 *   1. El front muestra el botón de Google (con el ID de cliente, que es público).
 *   2. Google le da al front un ID token: un JWT FIRMADO POR GOOGLE con su id ("sub") y su email.
 *   3. El front lo manda a POST /api/auth/google, en "credential".
 *   4. Aquí se comprueba, como la librería de Google en el Java:
 *        - la firma, con las claves públicas de Google (se descargan y se guardan lo que diga Google),
 *        - el emisor (accounts.google.com),
 *        - que es para NUESTRA app ("aud" = google.client_id de config.php),
 *        - las fechas (exp e iat), con 5 minutos de margen por si el reloj del servidor va desfasado,
 *      y además que Google ha verificado el email (email_verified).
 *
 * El paso 4 es imprescindible: cualquiera podría mandar a la API un JSON diciendo "soy ana@gmail.com".
 */

const GOOGLE_URL_CLAVES = 'https://www.googleapis.com/oauth2/v3/certs';
const GOOGLE_EMISORES = ['accounts.google.com', 'https://accounts.google.com'];
/** El mismo margen que el Java (GoogleIdTokenVerifier: 300 segundos). */
const GOOGLE_MARGEN_SEGUNDOS = 300;
/** Si Google no dice cuánto guardar sus claves, una hora. */
const GOOGLE_CLAVES_SEGUNDOS = 3600;

/**
 * La cuenta de Google del token: ['id' => sub, 'email' => email]. Si el token no vale, 401
 * GOOGLE_TOKEN_INVALIDO; si no se puede comprobar, 503.
 *
 * @param callable|null $descargarClaves solo para las pruebas: devuelve el JSON de claves (JWKS) como array
 * @param int|null      $ahora           solo para las pruebas: segundos desde 1970
 */
function comprobarTokenGoogle(string $credencial, ?callable $descargarClaves = null, ?int $ahora = null): array
{
    $clienteId = trim((string) \config('google.client_id', ''));
    if ($clienteId === '') {
        error_log('«Continuar con Google» DESACTIVADO: falta google.client_id en config.php');
        \error(503, 'GOOGLE_NO_CONFIGURADO',
            'El inicio de sesión con Google no está disponible. Entra con tu email y contraseña.');
    }
    // Ni siquiera tiene forma de JWT (cabecera.datos.firma)
    if (substr_count($credencial, '.') !== 2) {
        tokenGoogleInvalido();
    }
    $kid = kidDelToken($credencial);

    $claves = clavesGoogle($descargarClaves, false);
    if ($kid !== null && !isset($claves[$kid]) && $descargarClaves === null) {
        $claves = clavesGoogle(null, true); // Google ha cambiado sus claves: se descargan otra vez
    }

    $margenAntes = JWT::$leeway;
    $ahoraAntes = JWT::$timestamp;
    JWT::$leeway = GOOGLE_MARGEN_SEGUNDOS;
    JWT::$timestamp = $ahora;
    try {
        $datos = (array) JWT::decode($credencial, $claves);
    } catch (Throwable $e) {
        tokenGoogleInvalido(); // firma, algoritmo, fechas... (la librería de Google devolvía null)
    } finally {
        JWT::$leeway = $margenAntes;
        JWT::$timestamp = $ahoraAntes;
    }

    $momento = $ahora ?? time();
    $audiencias = is_array($datos['aud'] ?? null) ? $datos['aud'] : [$datos['aud'] ?? null];
    $paraNosotros = $audiencias !== [] && array_filter($audiencias, fn($a) => $a !== $clienteId) === [];
    $fechasBien = is_numeric($datos['exp'] ?? null) && is_numeric($datos['iat'] ?? null)
        && $momento <= $datos['exp'] + GOOGLE_MARGEN_SEGUNDOS
        && $momento >= $datos['iat'] - GOOGLE_MARGEN_SEGUNDOS;
    $verificado = ($datos['email_verified'] ?? null) === true
        || (is_string($datos['email_verified'] ?? null) && strtolower($datos['email_verified']) === 'true');

    // Sin email_verified no sabemos si el email es suyo: podría quedarse con la cuenta de otro
    if (!in_array($datos['iss'] ?? null, GOOGLE_EMISORES, true) || !$paraNosotros || !$fechasBien || !$verificado
        || !is_string($datos['sub'] ?? null) || $datos['sub'] === ''
        || !is_string($datos['email'] ?? null) || $datos['email'] === '') {
        tokenGoogleInvalido();
    }
    return ['id' => $datos['sub'], 'email' => $datos['email']];
}

function tokenGoogleInvalido(): never
{
    \error(401, 'GOOGLE_TOKEN_INVALIDO', 'No se ha podido iniciar sesión con Google. Vuelve a intentarlo.');
}

function googleNoDisponible(string $motivo): never
{
    error_log('No se ha podido comprobar el token de Google: ' . $motivo);
    \error(503, 'GOOGLE_NO_DISPONIBLE', 'No se ha podido conectar con Google. Inténtalo de nuevo en un momento.');
}

/** El "kid" de la cabecera del token (qué clave de Google lo firmó), o null. */
function kidDelToken(string $credencial): ?string
{
    $cabecera = json_decode((string) base64_decode(strtr(explode('.', $credencial)[0], '-_', '+/'), true), true);
    return is_array($cabecera) && is_string($cabecera['kid'] ?? null) ? $cabecera['kid'] : null;
}

/**
 * Las claves públicas de Google como las quiere JWT::decode() (kid => Key). Se guardan en un archivo
 * temporal el tiempo que diga Google (Cache-Control: max-age), para no descargarlas en cada login.
 */
function clavesGoogle(?callable $descargar, bool $forzar): array
{
    if ($descargar !== null) {
        try {
            $jwks = $descargar(); // pruebas: sin caché
        } catch (\ErrorApi $e) {
            throw $e;
        } catch (Throwable $e) {
            googleNoDisponible($e->getMessage());
        }
    } else {
        $archivo = sys_get_temp_dir() . '/jerseys-google-claves-' . md5(GOOGLE_URL_CLAVES) . '.json';
        $guardadas = $forzar || !is_file($archivo) ? null : json_decode((string) @file_get_contents($archivo), true);
        if (is_array($guardadas) && ($guardadas['hasta'] ?? 0) > time() && is_array($guardadas['jwks'] ?? null)) {
            $jwks = $guardadas['jwks'];
        } else {
            [$jwks, $segundos] = descargarClavesGoogle();
            $temporal = $archivo . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($temporal, json_encode(['hasta' => time() + $segundos, 'jwks' => $jwks])) !== false) {
                @rename($temporal, $archivo);
            }
            @unlink($temporal);
        }
    }
    try {
        return JWK::parseKeySet($jwks, 'RS256');
    } catch (Throwable $e) {
        googleNoDisponible('claves de Google ilegibles: ' . $e->getMessage());
    }
}

/** Descarga las claves de Google. Devuelve [JWKS, segundos que se pueden guardar]. Si falla, 503. */
function descargarClavesGoogle(): array
{
    $cabeceras = [];
    if (function_exists('curl_init')) {
        $curl = curl_init(GOOGLE_URL_CLAVES);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FAILONERROR => true,
            CURLOPT_HEADERFUNCTION => function ($curl, string $linea) use (&$cabeceras): int {
                $cabeceras[] = trim($linea);
                return strlen($linea);
            },
        ]);
        $cuerpo = curl_exec($curl);
        $fallo = $cuerpo === false ? curl_error($curl) : null;
    } else {
        $contexto = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => false]]);
        $cuerpo = @file_get_contents(GOOGLE_URL_CLAVES, false, $contexto);
        $cabeceras = $http_response_header ?? [];
        $fallo = $cuerpo === false ? 'sin respuesta' : null;
    }
    if ($fallo !== null) {
        googleNoDisponible($fallo);
    }
    $jwks = json_decode((string) $cuerpo, true);
    if (!is_array($jwks) || !is_array($jwks['keys'] ?? null) || $jwks['keys'] === []) {
        googleNoDisponible('respuesta sin claves');
    }
    $segundos = GOOGLE_CLAVES_SEGUNDOS;
    foreach ($cabeceras as $linea) {
        if (preg_match('/^cache-control:.*max-age=(\d+)/i', $linea, $m) === 1) {
            $segundos = max(60, (int) $m[1]);
        }
    }
    return [$jwks, $segundos];
}
