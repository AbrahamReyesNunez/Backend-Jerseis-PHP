<?php
/*
 * Casos de prueba de «Continuar con Google» (parte 4): comprobarTokenGoogle(), como
 * VerificadorGoogleTest.java. No necesitan base de datos ni Internet:
 *
 *     php pruebas/auth/google.php
 *
 * Crea una clave RSA de prueba y firma con ella tokens como los de Google; se le pasan sus claves
 * públicas a comprobarTokenGoogle() en vez de descargar las de Google.
 * Sale con 0 si todo va bien y con 1 si algún caso falla.
 */

declare(strict_types=1);

use Firebase\JWT\JWT;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const CLIENTE = '1234-prueba.apps.googleusercontent.com';
const AHORA = 1_765_000_000;

$sinCliente = in_array('--sin-cliente', $argv, true);
$config = tempnam(sys_get_temp_dir(), 'jerseys-google-');
file_put_contents($config, '<?php return ' . var_export([
    'google' => ['client_id' => $sinCliente ? '' : CLIENTE],
], true) . ';');
putenv('CONFIG_JERSEYS=' . $config);

require_once __DIR__ . '/../../src/nucleo/arranque.php';
require_once __DIR__ . '/../../src/auth/google.php';

// Segunda pasada (la lanza la primera): sin google.client_id → 503 GOOGLE_NO_CONFIGURADO
if ($sinCliente) {
    try {
        Auth\comprobarTokenGoogle('a.b.c', fn() => ['keys' => []], AHORA);
        echo "aceptado\n";
    } catch (ErrorApi $e) {
        echo "$e->estado $e->codigo\n";
    }
    unlink($config);
    exit(0);
}

$fallos = 0;
$total = 0;

function caso(string $nombre, callable $prueba): void
{
    global $fallos, $total;
    $total++;
    try {
        $prueba();
        echo "  OK     $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  FALLO  $nombre\n         " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function comprobar(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

/** Una clave RSA nueva. En Windows, openssl necesita su openssl.cnf (viene con PHP en extras/ssl). */
function claveRsa(): OpenSSLAsymmetricKey
{
    $opciones = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $clave = @openssl_pkey_new($opciones);
    if ($clave === false) {
        $cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
        $clave = openssl_pkey_new($opciones + ['config' => $cnf]);
    }
    if ($clave === false) {
        throw new RuntimeException('No se ha podido crear la clave RSA de prueba: ' . openssl_error_string());
    }
    return $clave;
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Las claves públicas en el formato de Google (JWKS). */
function jwks(OpenSSLAsymmetricKey $clave, string $kid): array
{
    $rsa = openssl_pkey_get_details($clave)['rsa'];
    return ['keys' => [[
        'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid,
        'n' => base64url($rsa['n']), 'e' => base64url($rsa['e']),
    ]]];
}

function pemPrivada(OpenSSLAsymmetricKey $clave): string
{
    $cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (!@openssl_pkey_export($clave, $pem) && !openssl_pkey_export($clave, $pem, null, ['config' => $cnf])) {
        throw new RuntimeException('No se ha podido exportar la clave de prueba');
    }
    return $pem;
}

/** Un ID token como los de Google, firmado con $clave; $cambios sustituye (o quita, con null) datos. */
function tokenGoogle(string $pem, array $cambios = [], string $kid = 'clave-1', string $alg = 'RS256'): string
{
    $datos = array_merge([
        'iss' => 'https://accounts.google.com',
        'aud' => CLIENTE,
        'sub' => '110248495921238986420',
        'email' => 'Ana.Garcia@gmail.com',
        'email_verified' => true,
        'iat' => AHORA - 60,
        'exp' => AHORA + 3540,
    ], $cambios);
    return JWT::encode(array_filter($datos, fn($v) => $v !== null), $pem, $alg, $kid);
}

/** comprobarTokenGoogle() tiene que responder con ese error. */
function rechaza(string $token, callable $claves, int $estado, string $codigo): void
{
    try {
        Auth\comprobarTokenGoogle($token, $claves, AHORA);
    } catch (ErrorApi $e) {
        comprobar($e->estado === $estado && $e->codigo === $codigo, "da $e->estado $e->codigo");
        return;
    }
    throw new RuntimeException("lo ha aceptado (se esperaba $estado $codigo)");
}

try {
    $clave = claveRsa();
    $pem = pemPrivada($clave);
    $claves = fn() => jwks($clave, 'clave-1');
    $otraClave = pemPrivada(claveRsa());

    echo "comprobarTokenGoogle()\n";

    caso('Un token bueno: devuelve el sub y el email', function () use ($pem, $claves) {
        $cuenta = Auth\comprobarTokenGoogle(tokenGoogle($pem), $claves, AHORA);
        comprobar($cuenta === ['id' => '110248495921238986420', 'email' => 'Ana.Garcia@gmail.com'], json_encode($cuenta));
    });

    caso('Emisor sin https (accounts.google.com): también vale', function () use ($pem, $claves) {
        Auth\comprobarTokenGoogle(tokenGoogle($pem, ['iss' => 'accounts.google.com']), $claves, AHORA);
    });

    caso('email_verified como texto "true": vale', function () use ($pem, $claves) {
        Auth\comprobarTokenGoogle(tokenGoogle($pem, ['email_verified' => 'true']), $claves, AHORA);
    });

    caso('aud como lista con solo nuestro ID: vale', function () use ($pem, $claves) {
        Auth\comprobarTokenGoogle(tokenGoogle($pem, ['aud' => [CLIENTE]]), $claves, AHORA);
    });

    caso('Caducado hace 2 minutos (dentro de los 5 de margen del Java): vale', function () use ($pem, $claves) {
        Auth\comprobarTokenGoogle(tokenGoogle($pem, ['iat' => AHORA - 3720, 'exp' => AHORA - 120]), $claves, AHORA);
    });

    $invalidos = [
        'Email sin verificar' => ['email_verified' => false],
        'email_verified "false"' => ['email_verified' => 'false'],
        'Sin email_verified' => ['email_verified' => null],
        'Para otra app (aud)' => ['aud' => 'otra-app.apps.googleusercontent.com'],
        'aud con nuestra app y otra' => ['aud' => [CLIENTE, 'otra-app.apps.googleusercontent.com']],
        'Sin aud' => ['aud' => null],
        'Otro emisor' => ['iss' => 'https://evil.example.com'],
        'Caducado hace 10 minutos' => ['iat' => AHORA - 4200, 'exp' => AHORA - 600],
        'Emitido dentro de 10 minutos' => ['iat' => AHORA + 600, 'exp' => AHORA + 4200],
        'Sin exp' => ['exp' => null],
        'Sin iat' => ['iat' => null],
        'Sin sub' => ['sub' => null],
        'Sin email' => ['email' => null],
    ];
    foreach ($invalidos as $nombre => $cambios) {
        caso("$nombre: 401 GOOGLE_TOKEN_INVALIDO", function () use ($pem, $claves, $cambios) {
            rechaza(tokenGoogle($pem, $cambios), $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
        });
    }

    caso('Firmado con otra clave (mismo kid): 401', function () use ($otraClave, $claves) {
        rechaza(tokenGoogle($otraClave), $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
    });

    caso('Con un kid que Google no tiene: 401', function () use ($pem, $claves) {
        rechaza(tokenGoogle($pem, [], 'clave-que-no-existe'), $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
    });

    caso('Firmado con HS256 usando la clave pública como secreto (confusión de algoritmo): 401', function () use ($clave, $claves) {
        $publica = openssl_pkey_get_details($clave)['key'];
        rechaza(tokenGoogle($publica, [], 'clave-1', 'HS256'), $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
    });

    caso('Con la firma cambiada: 401', function () use ($pem, $claves) {
        $partes = explode('.', tokenGoogle($pem));
        $partes[1] = base64url(json_encode(['iss' => 'https://accounts.google.com', 'aud' => CLIENTE,
            'sub' => 'otro', 'email' => 'otro@gmail.com', 'email_verified' => true, 'iat' => AHORA, 'exp' => AHORA + 60]));
        rechaza(implode('.', $partes), $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
    });

    caso('Sin forma de JWT: 401', function () use ($claves) {
        rechaza('esto-no-es-un-token', $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
        rechaza('a.b.c', $claves, 401, 'GOOGLE_TOKEN_INVALIDO');
    });

    caso('No se puede conectar con Google: 503 GOOGLE_NO_DISPONIBLE', function () use ($pem) {
        rechaza(tokenGoogle($pem), fn() => throw new RuntimeException('sin conexión'), 503, 'GOOGLE_NO_DISPONIBLE');
    });

    caso('Google responde algo que no son claves: 503 GOOGLE_NO_DISPONIBLE', function () use ($pem) {
        rechaza(tokenGoogle($pem), fn() => ['keys' => 'nada'], 503, 'GOOGLE_NO_DISPONIBLE');
    });

    caso('Sin google.client_id en config.php: 503 GOOGLE_NO_CONFIGURADO', function () {
        $salida = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --sin-cliente');
        comprobar(trim((string) $salida) === '503 GOOGLE_NO_CONFIGURADO', 'da: ' . trim((string) $salida));
    });

    caso('Después de comprobar, el margen de la librería JWT vuelve a ser el de antes', function () use ($pem, $claves) {
        Auth\comprobarTokenGoogle(tokenGoogle($pem), $claves, AHORA);
        comprobar(JWT::$leeway === 0 && JWT::$timestamp === null, 'se queda con el margen o la hora de Google');
    });
} finally {
    @unlink($config);
}

echo "\n" . ($total - $fallos) . " de $total casos bien.\n";
exit($fallos === 0 ? 0 : 1);
