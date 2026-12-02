<?php
declare(strict_types=1);

namespace Registro;

use PDO;
use PDOException;

/*
 * Parte 3 · Registro y verificación del email.
 * Traducción de auth/AuthService.java (registrar, verificar y reenviarVerificacion)
 * y auth/TokenVerificacion.java.
 */

require_once __DIR__ . '/email.php';
require_once __DIR__ . '/datos.php';

const TIPO_VERIFICACION_EMAIL = 'VERIFICACION_EMAIL';
const VALIDEZ_TOKEN_EMAIL = 24 * 3600; // segundos
/** Versión de la política de privacidad vigente (app.privacidad.version-actual del Java). */
const VERSION_PRIVACIDAD = '2026-12';
/** BCryptPasswordEncoder del Java usa fuerza 10 (PHP 8.4 usa 12 si no se dice). */
const COSTE_BCRYPT = 10;
/** bcrypt solo mira los primeros 72 bytes. */
const MAX_BYTES_BCRYPT = 72;

/**
 * Crea la cuenta (sin verificar) y manda el correo de verificación.
 * El límite de peticiones y el CAPTCHA ya se han comprobado en la ruta.
 */
function registrar(PDO $bd, array $datos, string $ip): void
{
    if (esCorreoTemporal($datos['email'])) {
        error(400, 'EMAIL_TEMPORAL', 'No se admiten correos temporales. Regístrate con tu correo habitual.');
    }
    $normalizado = normalizarEmail($datos['email']);
    $existe = $bd->prepare('SELECT 1 FROM usuarios WHERE email_normalizado = ?');
    $existe->execute([$normalizado]);
    if ($existe->fetchColumn() !== false) {
        error(409, 'EMAIL_YA_REGISTRADO', 'Ya existe una cuenta con ese email');
    }

    $email = recortar($datos['email']);
    $nombre = recortar($datos['nombre']);
    $hash = cifrarPassword($datos['password']);
    // Lo mismo que guarda el Java: las casillas como prueba del consentimiento (protección de datos)
    // y el HMAC de la IP, nunca la IP
    $ipHash = hashSeguro($ip);
    $version = versionPrivacidad();
    $ahora = fechaBd(time());
    $token = tokenAleatorio();

    try {
        $bd->beginTransaction();
        $bd->prepare(
            'INSERT INTO usuarios (email, email_normalizado, nombre, password_hash, rol, verificado, activo,
                                   fecha_registro, ip_registro_hash, privacidad_aceptada_en, privacidad_version,
                                   consentimiento_en, mayor_18_confirmado, version_sesion)
             VALUES (?, ?, ?, ?, ?, 0, 1, ?, ?, ?, ?, ?, 1, 0)'
        )->execute([$email, $normalizado, $nombre, $hash, 'USUARIO', $ahora, $ipHash, $ahora, $version, $ahora]);
        $usuarioId = (int) $bd->lastInsertId();
        guardarTokenVerificacion($bd, $usuarioId, $token);
        $bd->commit();
    } catch (PDOException $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        // Dos registros con el mismo email a la vez: el segundo choca con el UNIQUE. Como el Java (ManejadorErrores)
        if ($e->getCode() === '23000') {
            error_log('Registro: restricción de la BD violada: ' . $e->getMessage());
            error(409, 'CONFLICTO', 'La operación choca con datos existentes');
        }
        throw $e;
    }

    // Después de guardar, como el Java: nunca se manda un enlace de una cuenta que no se ha creado
    enviarCorreoVerificacion($usuarioId, $email, $nombre, $token);
}

/**
 * El enlace del correo. Devuelve "ok", "caducado" o "invalido", que la ruta pone en la
 * redirección a /verificacion.html?resultado=...
 */
function verificar(PDO $bd, string $token): string
{
    $consulta = $bd->prepare(
        'SELECT t.id, t.token, t.expira, t.usado, t.usuario_id, u.verificado
         FROM tokens_verificacion t JOIN usuarios u ON u.id = t.usuario_id
         WHERE t.token = ? AND t.tipo = ?'
    );
    $consulta->execute([$token, TIPO_VERIFICACION_EMAIL]);
    $fila = $consulta->fetch(PDO::FETCH_ASSOC);
    // hash_equals: que cuenten las mayúsculas aunque la columna no fuera utf8mb4_bin
    if ($fila === false || !hash_equals((string) $fila['token'], $token)) {
        return 'invalido';
    }

    $usado = (bool) $fila['usado'];
    $valido = !$usado && time() < marcaDeTiempo($fila['expira']);
    if (!$valido) {
        // Usado y con la cuenta ya verificada: es un doble clic en el enlace
        return $usado && (bool) $fila['verificado'] ? 'ok' : 'caducado';
    }

    $bd->beginTransaction();
    try {
        $bd->prepare('UPDATE tokens_verificacion SET usado = 1 WHERE id = ?')->execute([$fila['id']]);
        $bd->prepare('UPDATE usuarios SET verificado = 1 WHERE id = ?')->execute([$fila['usuario_id']]);
        $bd->commit();
    } catch (\Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        throw $e;
    }
    return 'ok';
}

/**
 * Otro correo de verificación, si la cuenta existe y no está verificada. Si no, no hace nada:
 * la ruta responde lo mismo, para no revelar qué emails están registrados.
 */
function reenviarVerificacion(PDO $bd, string $email): void
{
    $consulta = $bd->prepare('SELECT id, email, nombre, verificado FROM usuarios WHERE email_normalizado = ?');
    $consulta->execute([normalizarEmail($email)]);
    $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($usuario === false || (bool) $usuario['verificado']) {
        return;
    }

    $usuarioId = (int) $usuario['id'];
    $token = tokenAleatorio();
    $bd->beginTransaction();
    try {
        // Los enlaces anteriores dejan de valer: solo sirve el último
        invalidarTokensPendientes($bd, $usuarioId, TIPO_VERIFICACION_EMAIL);
        guardarTokenVerificacion($bd, $usuarioId, $token);
        $bd->commit();
    } catch (\Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        throw $e;
    }
    // Al email guardado, no al que se ha escrito (puede llevar +alias o mayúsculas)
    enviarCorreoVerificacion($usuarioId, $usuario['email'], $usuario['nombre'], $token);
}

/** Marca como usados los tokens de ese tipo que el usuario tenga sin usar. También le sirve a la parte 4. */
function invalidarTokensPendientes(PDO $bd, int $usuarioId, string $tipo): void
{
    $bd->prepare('UPDATE tokens_verificacion SET usado = 1 WHERE usuario_id = ? AND tipo = ? AND usado = 0')
        ->execute([$usuarioId, $tipo]);
}

/** De los de verificar el email se guarda el token tal cual (los de la contraseña, la parte 4 los guarda con HMAC). */
function guardarTokenVerificacion(PDO $bd, int $usuarioId, string $token): void
{
    $bd->prepare('INSERT INTO tokens_verificacion (usuario_id, token, tipo, expira, usado) VALUES (?, ?, ?, ?, 0)')
        ->execute([$usuarioId, $token, TIPO_VERIFICACION_EMAIL, fechaBd(time() + VALIDEZ_TOKEN_EMAIL)]);
}

/**
 * Manda el correo con el enlace (enviarVerificacion() es de la parte 6). Si falla, la cuenta ya está
 * creada: como en el Java, se apunta en el log y la persona puede pedir otro con «reenviar».
 */
function enviarCorreoVerificacion(int $usuarioId, string $email, string $nombre, string $token): void
{
    $enlace = urlPublica() . '/api/auth/verificar?token=' . $token;
    try {
        \enviarVerificacion($email, $nombre, $enlace);
    } catch (\Throwable $e) {
        error_log("No se pudo enviar el correo de verificación al usuario $usuarioId: " . $e->getMessage());
    }
}

/** Contraseña cifrada con bcrypt, como el Java. */
function cifrarPassword(string $password): string
{
    // Con 32 caracteres no debería pasar, pero con símbolos de 3 bytes (€, ★...) cabrían más de 72 bytes.
    // El Java falla ahí (500); PHP se quedaría solo con los 72 primeros sin avisar.
    if (strlen($password) > MAX_BYTES_BCRYPT) {
        error_log('Registro: contraseña de más de 72 bytes');
        error(500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => COSTE_BCRYPT]);
}

/** 32 bytes aleatorios en Base64 apto para URLs y sin "=": 43 caracteres, como el Java. */
function tokenAleatorio(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/** URL pública de la web, para los enlaces de los correos (app.url-publica del Java). Sin "/" al final. */
function urlPublica(): string
{
    $url = config('url_publica');
    if (!is_string($url) || $url === '') {
        throw new \RuntimeException('Falta url_publica en config.php');
    }
    return $url;
}

function versionPrivacidad(): string
{
    return (string) config('privacidad.version_actual', VERSION_PRIVACIDAD);
}

/** Marca de tiempo → DATETIME de la BD, en UTC. */
function fechaBd(int $marca): string
{
    return gmdate('Y-m-d H:i:s', $marca);
}

/** DATETIME de la BD (en UTC) → marca de tiempo. */
function marcaDeTiempo(string $fecha): int
{
    return (new \DateTimeImmutable($fecha, new \DateTimeZone('UTC')))->getTimestamp();
}
