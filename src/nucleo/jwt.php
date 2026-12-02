<?php
/*
 * Sesiones con JWT (equivale a JwtService del Java).
 *
 * Un JWT es un texto con tres partes separadas por puntos: cabecera.datos.firma
 *  - "datos" lleva el id del usuario, su versión de sesión y cuándo caduca. Cualquiera puede
 *    leerlo: NO metáis secretos.
 *  - "firma" se calcula con la clave jwt.secreto de config.php. Si alguien cambia los datos,
 *    la firma deja de cuadrar y el token no vale. Así no hace falta guardar sesiones.
 *
 * Datos del token (como en el Java): sub = id del usuario, ses = usuarios.version_sesion,
 * iat = cuándo se creó, exp = cuándo caduca (12 horas, config 'jwt.expiracion_horas').
 * Algoritmo HS256.
 */

declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/** Crea el token de un usuario (lo usa el login, parte 4). */
function crearToken(int $usuarioId, int $versionSesion): string
{
    $clave = claveJwt();
    $ahora = time();
    return JWT::encode([
        'sub' => (string) $usuarioId,
        'ses' => $versionSesion,
        'iat' => $ahora,
        'exp' => $ahora + segundosDeValidezToken(),
    ], $clave, 'HS256');
}

/** Cuánto dura un token, en segundos (12 horas). */
function segundosDeValidezToken(): int
{
    return (int) config('jwt.expiracion_horas', 12) * 3600;
}

/**
 * Si el token es válido (firma correcta y no caducado), devuelve de quién es y su versión
 * de sesión: ['usuarioId' => 5, 'versionSesion' => 0]. Si no, null.
 * Que la versión siga siendo la del usuario lo comprueba usuarioActualOpcional(), que mira la BD.
 */
function leerToken(string $token): ?array
{
    $clave = claveJwt();
    try {
        $datos = JWT::decode($token, new Key($clave, 'HS256'));
    } catch (UnexpectedValueException | DomainException | InvalidArgumentException) {
        return null; // mal firmado, caducado, mal formado...
    }

    $id = $datos->sub ?? null;
    $version = $datos->ses ?? 0;
    if (!is_string($id) || preg_match('/^[1-9]\d{0,18}$/D', $id) !== 1 || !is_int($version)) {
        return null;
    }
    return ['usuarioId' => (int) $id, 'versionSesion' => $version];
}

function claveJwt(): string
{
    if (!class_exists(JWT::class)) {
        throw new RuntimeException('Falta la carpeta vendor/: ejecuta "composer install" en la carpeta del backend');
    }
    return secretoDeConfig('jwt.secreto');
}
