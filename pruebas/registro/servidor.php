<?php
declare(strict_types=1);

/*
 * SOLO PARA PRUEBAS. Sustituye lo que hacen otras partes (núcleo, BD, seguridad y correo) para probar
 * las rutas de la parte 3 antes de que existan. Se borra cuando esté el núcleo de verdad.
 * Se niega a funcionar fuera del servidor de desarrollo de PHP (php -S), que es el que usa casos.php.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// ----- Parte 1: núcleo (lo mismo que en pruebas/moderacion/servidor.php) -----

$rutas = [];

function ruta(string $metodo, string $ruta, callable $funcion): void
{
    global $rutas;
    $rutas[] = [$metodo, '#^' . preg_replace('/\{\w+\}/', '([^/]+)', $ruta) . '$#D', $funcion];
}

function responder(int $http, mixed $datos): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Como redirigir() del núcleo: 302 con Location y sin cuerpo. */
function redirigir(string $url, int $estado = 302): void
{
    http_response_code($estado);
    header('Location: ' . $url);
}

function error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
{
    responder($http, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos]);
    exit;
}

function cuerpoJson(): array
{
    $cuerpo = json_decode(file_get_contents('php://input'));
    if (!$cuerpo instanceof stdClass) {
        error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    return (array) $cuerpo;
}

function config(string $clave, mixed $porDefecto = null): mixed
{
    return ['url_publica' => 'http://localhost:8080'][$clave] ?? $porDefecto;
}

function hashSeguro(?string $valor): ?string
{
    return $valor === null ? null : hash_hmac('sha256', $valor, 'clave-de-pruebas-de-la-parte-3-solo-local');
}

// ----- Parte 2: base de datos -----

function bd(): PDO
{
    static $bd = null;
    if ($bd === null) {
        $bd = new PDO(getenv('PRUEBAS_DSN'), getenv('PRUEBAS_USUARIO') ?: null, getenv('PRUEBAS_PASSWORD') ?: null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        if (str_starts_with(getenv('PRUEBAS_DSN'), 'mysql:')) {
            $bd->exec("SET time_zone = '+00:00'");
            $bd->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        } else {
            $bd->exec('PRAGMA foreign_keys = ON');
        }
    }
    return $bd;
}

// ----- Partes 6 y 11: correo, límite y CAPTCHA. casos.php los prepara y los mira en esta carpeta -----

const LIMITE_REGISTRO = 'REGISTRO';
const LIMITE_REENVIAR_VERIFICACION = 'REENVIAR_VERIFICACION';

function carpeta(): string
{
    return getenv('PRUEBAS_CARPETA');
}

function apuntar(string $archivo, mixed $dato): void
{
    file_put_contents(carpeta() . "/$archivo", json_encode($dato, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

function ipRealCliente(): string
{
    return $_SERVER['REMOTE_ADDR'];
}

/** Apunta cada llamada; si la acción está en agotado.txt, responde 429 como la parte 11. */
function comprobarLimite(string $accion): void
{
    apuntar('limites.txt', $accion);
    $agotados = is_file(carpeta() . '/agotado.txt') ? file(carpeta() . '/agotado.txt', FILE_IGNORE_NEW_LINES) : [];
    if (in_array($accion, $agotados, true)) {
        error(429, 'DEMASIADAS_PETICIONES', 'Demasiados intentos seguidos. Espera 2 segundos y vuelve a probar.');
    }
}

/** Los mismos errores que la parte 11: "malo" lo rechaza Cloudflare y "caido" es que no contesta. */
function verificarCaptcha(mixed $token): void
{
    apuntar('captcha.txt', $token);
    if (!is_string($token) || trim($token) === '') {
        error(400, 'CAPTCHA_OBLIGATORIO', 'Completa la verificación de seguridad antes de registrarte.');
    }
    if ($token === 'caido') {
        error(503, 'CAPTCHA_NO_DISPONIBLE',
            'Ahora mismo no podemos comprobar la verificación de seguridad. Inténtalo en un momento.');
    }
    if ($token === 'malo') {
        error(400, 'CAPTCHA_INVALIDO', 'La verificación de seguridad ha fallado o ha caducado. Vuelve a hacerla.');
    }
}

function enviarVerificacion(string $email, string $nombre, string $enlace): void
{
    if (str_starts_with($email, 'falla')) {
        throw new RuntimeException('El servidor de correo no responde (prueba)');
    }
    apuntar('correos.txt', [$email, $nombre, $enlace]);
}

// ----- Atender la petición -----

require __DIR__ . '/../../api/rutas/registro.php';

$url = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
foreach ($rutas as [$metodo, $patron, $funcion]) {
    if ($metodo === $_SERVER['REQUEST_METHOD'] && preg_match($patron, $url, $trozos)) {
        try {
            $funcion(...array_slice($trozos, 1));
        } catch (Throwable $e) {
            error_log((string) $e);
            error(500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');
        }
        exit;
    }
}
error(404, 'NO_ENCONTRADO', 'La ruta no existe');
