<?php
declare(strict_types=1);

/**
 * PROVISIONAL · BORRAR ANTES DE FUSIONAR.
 *
 * Funciones de otras partes que la parte 12 usa y que aún no existen. Cada una solo se define si
 * la de verdad no está cargada (function_exists), y este archivo se carga dentro de cada ruta,
 * cuando ya están cargados el núcleo y los módulos de los demás. Ninguna lleva claves ni secretos.
 *
 * Si la función real de otra parte tiene otro nombre u otros parámetros, se cambia la llamada en
 * src/votos/ y se borra la provisional de aquí.
 */

// ----- Parte 1 · Núcleo -----

if (!function_exists('error')) {
    function error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
    {
        http_response_code($http);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos],
            JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('responder')) {
    function responder(mixed $datos, int $http = 200): void
    {
        http_response_code($http);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

if (!function_exists('leerJson')) {
    function leerJson(): array
    {
        $datos = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($datos)) {
            error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
        }
        return $datos;
    }
}

if (!function_exists('usuarioActual')) {
    // Sin el JWT de la parte 1 no hay forma segura de saber quién es: siempre 401
    function usuarioActual(): array
    {
        error(401, 'NO_AUTENTICADO', 'Falta usuarioActual() de la parte 1');
    }
}

if (!function_exists('datosCliente')) {
    function datosCliente(): array
    {
        $agente = $_SERVER['HTTP_USER_AGENT'] ?? null;
        if ($agente !== null && mb_strlen($agente) > 300) {
            $agente = mb_substr($agente, 0, 300);
        }
        return ['ip' => $_SERVER['REMOTE_ADDR'] ?? null, 'userAgent' => $agente];
    }
}

if (!function_exists('hashSeguro')) {
    // El de verdad es un HMAC con la clave de config.php. Aquí no hay clave: no se guarda nada.
    function hashSeguro(?string $valor): ?string
    {
        return null;
    }
}

if (!function_exists('fechaIso')) {
    /** "2026-12-10 11:00:00" (UTC, de la BD) → "2026-12-10T11:00:00Z" */
    function fechaIso(?string $fechaUtc): ?string
    {
        return $fechaUtc === null ? null
            : (new DateTimeImmutable($fechaUtc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }
}

// ----- Parte 2 · Base de datos -----

if (!function_exists('bd')) {
    function bd(): PDO
    {
        throw new RuntimeException('Falta bd() de la parte 2');
    }
}

// ----- Parte 9 · Fases -----

if (!function_exists('faseActual')) {
    function faseActual(): string
    {
        throw new RuntimeException('Falta faseActual() de la parte 9');
    }
}

if (!function_exists('exigirFase')) {
    function exigirFase(string $accion, string ...$permitidas): string
    {
        $actual = faseActual();
        if (!in_array($actual, $permitidas, true)) {
            error(403, 'FASE_INCORRECTA', 'No se puede ' . $accion . ' en la fase actual (' . $actual . ')');
        }
        return $actual;
    }
}

// ----- Parte 11 · Límite de peticiones -----

if (!function_exists('limitarPeticiones')) {
    function limitarPeticiones(string $accion, ?string $ip): void
    {
        // Sin límite hasta que llegue la parte 11
    }
}

// ----- Parte 6 · Correos -----

if (!function_exists('enviarVotoAnulado')) {
    function enviarVotoAnulado(string $email, string $nombre, int $puntos, string $motivo): void
    {
        error_log("[provisional] correo de voto anulado a $email: $motivo");
    }
}

// ----- Parte 8 · Fotos -----

if (!function_exists('urlImagen')) {
    function urlImagen(string $nombre): string
    {
        return '/imagenes/' . $nombre;
    }
}

if (!function_exists('borrarImagen')) {
    function borrarImagen(string $nombre): void
    {
        // No borra nada hasta que llegue la parte 8
    }
}
