<?php
/**
 * Pruebas de la parte 11, sacadas de LimitadorPeticionesTest, VerificadorCaptchaTest y
 * FlujoCompletoTest.demasiadosLoginsDesdeLaMismaIpDan429 del Java.
 *
 * Necesita MySQL o MariaDB (XAMPP) con una base de datos de pruebas VACÍA (se crea la tabla):
 *     CREATE DATABASE jerseys_pruebas;
 * Se ejecuta desde la raíz del repositorio:
 *     php pruebas/seguridad/probar.php
 * Para otra conexión: variables PRUEBAS_DSN, PRUEBAS_USUARIO y PRUEBAS_PASSWORD.
 * No llama a Cloudflare de verdad: un Cloudflare falso contesta lo que pide cada caso.
 */

declare(strict_types=1);

// Solo para las pruebas: desde el navegador (si se subiera al hosting) no hace nada
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// ----- Núcleo falso para las pruebas: error() lanza una excepción en lugar de responder -----

final class ErrorApi extends RuntimeException
{
    public function __construct(public readonly int $estado, public readonly string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

function error(int $estado, string $codigo, string $mensaje, ?array $campos = null): never
{
    throw new ErrorApi($estado, $codigo, $mensaje);
}

$CONFIG = [];
function config(string $clave, mixed $porDefecto = null): mixed
{
    $valor = $GLOBALS['CONFIG'];
    foreach (explode('.', $clave) as $parte) {
        if (!is_array($valor) || !array_key_exists($parte, $valor)) {
            return $porDefecto;
        }
        $valor = $valor[$parte];
    }
    return $valor;
}

function bd(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            getenv('PRUEBAS_DSN') ?: 'mysql:host=127.0.0.1;dbname=jerseys_pruebas;charset=utf8mb4',
            getenv('PRUEBAS_USUARIO') ?: 'root',
            getenv('PRUEBAS_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    return $pdo;
}

function hashSeguro(?string $valor): ?string
{
    return $valor === null ? null : hash_hmac('sha256', $valor, str_repeat('k', 32));
}

require __DIR__ . '/../../src/seguridad/ip.php';
require __DIR__ . '/../../src/seguridad/limitador.php';
require __DIR__ . '/../../src/seguridad/captcha.php';

// ----- Mini marco de pruebas -----

$fallos = 0;
$total = 0;

function caso(string $nombre, callable $prueba): void
{
    global $fallos, $total, $CONFIG;
    $total++;
    $CONFIG = ['captcha' => ['activado' => true, 'secreto' => 'clave-secreta']];
    bd()->exec('DELETE FROM limites_peticiones');
    try {
        $prueba();
        echo "  OK    $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  FALLA $nombre\n        " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function comprobar(bool $condicion, string $explicacion): void
{
    if (!$condicion) {
        throw new RuntimeException($explicacion);
    }
}

function esperarError(callable $accion, int $estado, string $codigo): ErrorApi
{
    try {
        $accion();
    } catch (ErrorApi $e) {
        comprobar($e->estado === $estado && $e->codigo === $codigo,
            "se esperaba $estado $codigo y llegó {$e->estado} {$e->codigo}");
        return $e;
    }
    throw new RuntimeException("se esperaba $estado $codigo y no hubo error");
}

/** Cloudflare falso: apunta las llamadas y contesta lo que se le diga. */
function cloudflareFalso(?array $respuesta, array &$llamadas): callable
{
    return function (string $url, array $campos) use ($respuesta, &$llamadas): ?array {
        $llamadas[] = [$url, $campos];
        return $respuesta;
    };
}

// ----- Preparar la tabla -----

bd()->exec('DROP TABLE IF EXISTS limites_peticiones');
// La tabla de verdad está en sql/esquema.sql (parte 2): se copia de ahí
preg_match('/^CREATE TABLE limites_peticiones .*?;\s*$/ms', (string) file_get_contents(__DIR__ . '/../../sql/esquema.sql'), $tabla);
bd()->exec($tabla[0]);

// ===================== Límite de peticiones =====================
echo "Límite de peticiones\n";

$tresPorHora = ['capacidad' => 3, 'periodo' => 3600];
$conTresPorHora = function () use ($tresPorHora) {
    $GLOBALS['CONFIG']['limites'] = ['login' => $tresPorHora, 'registro' => $tresPorHora];
};

caso('deja pasar hasta el límite y luego da 429', function () use ($conTresPorHora) {
    $conTresPorHora();
    for ($i = 0; $i < 3; $i++) {
        comprobarLimite(LIMITE_LOGIN, '1.1.1.1');
    }
    $e = esperarError(fn() => comprobarLimite(LIMITE_LOGIN, '1.1.1.1'), 429, 'DEMASIADAS_PETICIONES');
    comprobar(str_contains($e->getMessage(), 'Espera'), 'el mensaje no dice cuánto esperar');
});

caso('cada IP tiene su propio cubo', function () use ($conTresPorHora) {
    $conTresPorHora();
    for ($i = 0; $i < 3; $i++) {
        comprobarLimite(LIMITE_LOGIN, '1.1.1.1');
    }
    comprobarLimite(LIMITE_LOGIN, '2.2.2.2');
});

caso('cada acción tiene su propio cubo', function () use ($conTresPorHora) {
    $conTresPorHora();
    for ($i = 0; $i < 3; $i++) {
        comprobarLimite(LIMITE_LOGIN, '1.1.1.1');
    }
    comprobarLimite(LIMITE_REGISTRO, '1.1.1.1'); // gastar los logins no impide registrarse
});

caso('el login 31 en un minuto desde la misma IP da 429 (valores reales)', function () {
    $t = 1_765_000_000_000;
    for ($i = 0; $i < 30; $i++) {
        comprobarLimite(LIMITE_LOGIN, '203.0.113.7', $t);
    }
    $e = esperarError(fn() => comprobarLimite(LIMITE_LOGIN, '203.0.113.7', $t), 429, 'DEMASIADAS_PETICIONES');
    comprobar($e->getMessage() === 'Demasiados intentos seguidos. Espera 2 segundos y vuelve a probar.',
        'mensaje distinto del Java: ' . $e->getMessage());
    comprobarLimite(LIMITE_LOGIN, '203.0.113.8', $t); // otra IP sigue pudiendo
});

caso('las fichas se reponen poco a poco (una cada 2 s en el login)', function () {
    $t = 1_765_000_000_000;
    for ($i = 0; $i < 30; $i++) {
        comprobarLimite(LIMITE_LOGIN, '9.9.9.9', $t);
    }
    esperarError(fn() => comprobarLimite(LIMITE_LOGIN, '9.9.9.9', $t + 1_000), 429, 'DEMASIADAS_PETICIONES');
    comprobarLimite(LIMITE_LOGIN, '9.9.9.9', $t + 2_000);   // a los 2 s hay una ficha nueva
    esperarError(fn() => comprobarLimite(LIMITE_LOGIN, '9.9.9.9', $t + 2_100), 429, 'DEMASIADAS_PETICIONES');
    for ($i = 0; $i < 30; $i++) {                            // un minuto después, el cubo está lleno
        comprobarLimite(LIMITE_LOGIN, '9.9.9.9', $t + 62_100);
    }
});

caso('no se guarda la IP, sino su hash', function () {
    comprobarLimite(LIMITE_LOGIN, '1.1.1.1');
    $guardada = bd()->query('SELECT ip_hash FROM limites_peticiones')->fetchColumn();
    comprobar($guardada === hashSeguro('1.1.1.1'), 'la fila no tiene el hash de la IP');
});

caso('una acción desconocida es un fallo de programación', function () {
    try {
        comprobarLimite('VOTAR', '1.1.1.1');
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('no ha fallado');
});

// ===================== CAPTCHA =====================
echo "CAPTCHA\n";

caso('token válido pasa y se manda secret + response a Cloudflare', function () {
    $llamadas = [];
    verificarCaptcha('token-bueno', cloudflareFalso([200,
        '{"challenge_ts":"2026-11-26T08:09:42.559Z","error-codes":[],"hostname":"example.com",'
        . '"metadata":{"result_with_testing_key":true},"success":true}'], $llamadas));
    comprobar(count($llamadas) === 1, 'no se ha llamado a Cloudflare');
    comprobar($llamadas[0][0] === URL_TURNSTILE, 'URL equivocada');
    comprobar($llamadas[0][1] === ['secret' => 'clave-secreta', 'response' => 'token-bueno'],
        'formulario equivocado: ' . json_encode($llamadas[0][1]));
});

caso('token rechazado por Cloudflare da 400 CAPTCHA_INVALIDO', function () {
    $llamadas = [];
    esperarError(fn() => verificarCaptcha('token-caducado', cloudflareFalso(
        [200, '{"success": false, "error-codes": ["timeout-or-duplicate"]}'], $llamadas)),
        400, 'CAPTCHA_INVALIDO');
});

caso('sin token da 400 CAPTCHA_OBLIGATORIO sin llamar a Cloudflare', function () {
    $llamadas = [];
    $cf = cloudflareFalso([200, '{"success":true}'], $llamadas);
    esperarError(fn() => verificarCaptcha(null, $cf), 400, 'CAPTCHA_OBLIGATORIO');
    esperarError(fn() => verificarCaptcha('  ', $cf), 400, 'CAPTCHA_OBLIGATORIO');
    esperarError(fn() => verificarCaptcha(123, $cf), 400, 'CAPTCHA_OBLIGATORIO');
    comprobar($llamadas === [], 'se ha llamado a Cloudflare');
});

caso('si Cloudflare da error 500, no deja pasar (503)', function () {
    $llamadas = [];
    esperarError(fn() => verificarCaptcha('token', cloudflareFalso([500, ''], $llamadas)),
        503, 'CAPTCHA_NO_DISPONIBLE');
});

caso('sin conexión con Cloudflare, no deja pasar (503)', function () {
    $llamadas = [];
    esperarError(fn() => verificarCaptcha('token', cloudflareFalso(null, $llamadas)),
        503, 'CAPTCHA_NO_DISPONIBLE');
});

caso('si Cloudflare contesta algo que no es JSON, no deja pasar (503)', function () {
    $llamadas = [];
    esperarError(fn() => verificarCaptcha('token', cloudflareFalso([200, '<html>'], $llamadas)),
        503, 'CAPTCHA_NO_DISPONIBLE');
});

caso('desactivado no comprueba nada', function () {
    $GLOBALS['CONFIG']['captcha']['activado'] = false;
    $llamadas = [];
    verificarCaptcha(null, cloudflareFalso(null, $llamadas));
    comprobar($llamadas === [], 'se ha llamado a Cloudflare');
});

caso('activado sin clave es un fallo de configuración', function () {
    $GLOBALS['CONFIG']['captcha']['secreto'] = '';
    try {
        verificarCaptcha('token');
    } catch (RuntimeException $e) {
        comprobar(!($e instanceof ErrorApi) && str_contains($e->getMessage(), 'captcha.secreto'), 'error equivocado');
        return;
    }
    throw new RuntimeException('no ha fallado');
});

// ===================== IP real =====================
echo "IP real\n";

$conServidor = function (array $servidor): string {
    $_SERVER = $servidor;
    return ipRealCliente();
};

caso('sin Cloudflare, la IP es REMOTE_ADDR', fn() =>
    comprobar($conServidor(['REMOTE_ADDR' => '88.1.2.3']) === '88.1.2.3', 'IP equivocada'));

caso('desde Cloudflare, se usa CF-Connecting-IP', fn() =>
    comprobar($conServidor(['REMOTE_ADDR' => '172.70.1.1', 'HTTP_CF_CONNECTING_IP' => '88.1.2.3']) === '88.1.2.3',
        'no ha usado CF-Connecting-IP'));

caso('desde Cloudflare por IPv6, también', fn() =>
    comprobar($conServidor(['REMOTE_ADDR' => '2a06:98c1::1', 'HTTP_CF_CONNECTING_IP' => '2001:db8::7']) === '2001:db8::7',
        'no ha usado CF-Connecting-IP'));

caso('CF-Connecting-IP falsificado desde fuera de Cloudflare se ignora', fn() =>
    comprobar($conServidor(['REMOTE_ADDR' => '88.1.2.3', 'HTTP_CF_CONNECTING_IP' => '1.2.3.4']) === '88.1.2.3',
        'se ha fiado de una cabecera falsa'));

caso('CF-Connecting-IP que no es una IP se ignora', fn() =>
    comprobar($conServidor(['REMOTE_ADDR' => '172.70.1.1', 'HTTP_CF_CONNECTING_IP' => 'hola']) === '172.70.1.1',
        'ha aceptado una IP no válida'));

caso('los rangos se comprueban bien en el borde', function () {
    comprobar(ipEnRango('104.23.255.255', '104.16.0.0/13'), 'última IP del rango');
    comprobar(!ipEnRango('104.24.0.0', '104.16.0.0/13'), 'primera IP fuera del rango');
    comprobar(!ipEnRango('2a06:98c8::1', '2a06:98c0::/29'), 'IPv6 fuera del rango');
    comprobar(!ipEnRango('1.1.1.1', '2400:cb00::/32'), 'IPv4 contra rango IPv6');
});

bd()->exec('DROP TABLE IF EXISTS limites_peticiones');
echo "\n" . ($total - $fallos) . " de $total casos OK\n";
exit($fallos === 0 ? 0 : 1);
