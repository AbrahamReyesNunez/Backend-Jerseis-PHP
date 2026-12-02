<?php
/**
 * PROVISIONAL (parte 11): funciones del núcleo (parte 1) y de la BD (parte 2) que todavía
 * no existen en el repositorio. Cada una se define SOLO si nadie la ha definido antes, así
 * que, en cuanto el núcleo se cargue antes que este archivo, las buenas tienen prioridad.
 *
 * Cuando src/nucleo/ esté en main, se borra este archivo (y su require en seguridad.php).
 * Si la parte 1 elige otros nombres, se cambian aquí las llamadas de src/seguridad/.
 */

declare(strict_types=1);

if (!function_exists('error')) {
    /** Responde {"codigo", "mensaje", "campos"} con el estado HTTP dado y termina. */
    function error(int $estado, string $codigo, string $mensaje, ?array $campos = null): never
    {
        http_response_code($estado);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        exit;
    }
}

if (!function_exists('config')) {
    /** Lee un ajuste de config.php con puntos: config('captcha.secreto'). */
    function config(string $clave, mixed $porDefecto = null): mixed
    {
        static $ajustes = null;
        if ($ajustes === null) {
            $archivo = dirname(__DIR__, 2) . '/config.php';
            $ajustes = is_file($archivo) ? require $archivo : [];
        }
        $valor = $ajustes;
        foreach (explode('.', $clave) as $parte) {
            if (!is_array($valor) || !array_key_exists($parte, $valor)) {
                return $porDefecto;
            }
            $valor = $valor[$parte];
        }
        return $valor;
    }
}

if (!function_exists('bd')) {
    /** Conexión PDO única: excepciones, UTC y READ COMMITTED (decisiones comunes). */
    function bd(): PDO
    {
        static $pdo = null;
        if ($pdo === null) {
            $pdo = new PDO((string) config('bd.dsn'), (string) config('bd.usuario'), (string) config('bd.password'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET time_zone = '+00:00'");
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        return $pdo;
    }
}

if (!function_exists('hashSeguro')) {
    /** HMAC-SHA256 en hexadecimal, como comun/HashSeguro.java. */
    function hashSeguro(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $secreto = (string) config('hash.secreto', '');
        if (strlen($secreto) < 32) {
            throw new RuntimeException('hash.secreto debe tener al menos 32 caracteres');
        }
        return hash_hmac('sha256', $valor, $secreto);
    }
}
