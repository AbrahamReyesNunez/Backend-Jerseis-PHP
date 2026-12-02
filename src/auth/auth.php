<?php
declare(strict_types=1);

namespace Auth;

use PDO;

/*
 * Parte 4 · Login, contraseñas y Google.
 * Traducción de auth/AuthService.java (login, olvidePassword, restablecerPassword y entrarConGoogle),
 * cuenta/CuentaService.java (cambiarPassword) y los DTO de AuthDtos.java y CuentaDtos.java.
 *
 * Usa de la parte 3 (src/registro/): normalizarEmail(), esCorreoTemporal(), esEmailValido(),
 * tokenAleatorio(), cifrarPassword(), invalidarTokensPendientes(), urlPublica(), versionPrivacidad()
 * y las validaciones texto(), casilla(), enBlanco() y largoJava(). Así las reglas de las contraseñas
 * (8 a 32 caracteres, decisión del equipo) están en un solo sitio.
 * Del núcleo: crearToken(), segundosDeValidezToken(), hashSeguro(), datosInvalidos(), error().
 * De la parte 6: enviarRecuperacionPassword().
 */

require_once __DIR__ . '/../registro/registro.php';
require_once __DIR__ . '/google.php';

use function Registro\casilla;
use function Registro\cifrarPassword;
use function Registro\enBlanco;
use function Registro\esCorreoTemporal;
use function Registro\esEmailValido;
use function Registro\invalidarTokensPendientes;
use function Registro\largoJava;
use function Registro\normalizarEmail;
use function Registro\recortar;
use function Registro\texto;
use function Registro\tokenAleatorio;
use function Registro\urlPublica;
use function Registro\versionPrivacidad;

use const Registro\MAX_PASSWORD;
use const Registro\MIN_PASSWORD;

const TIPO_RECUPERAR_PASSWORD = 'RECUPERAR_PASSWORD';
/** El enlace para cambiar la contraseña caduca antes que el de verificar: 1 hora. */
const VALIDEZ_TOKEN_PASSWORD = 3600;
/** Largo del nombre al crear la cuenta con Google: las mismas reglas que el registro. */
const MIN_NOMBRE = 2;
const MAX_NOMBRE = 60;
/** bcrypt (coste 10) de una contraseña al azar que no es de nadie: ver login(). */
const HASH_PARA_IGUALAR_TIEMPO = '$2y$10$NQtC5gZWIiRUeKjF9.T.XOaF1E/a1tVszwV5RSeNQzuALlJORhkr2';

// ===================== Lo que entra (las validaciones de los DTO) =====================

/** LoginRequest: { "email": "...", "password": "..." }, los dos @NotBlank. */
function leerLogin(array $cuerpo): array
{
    $email = texto($cuerpo, 'email');
    $password = texto($cuerpo, 'password');
    $campos = [];
    if (enBlanco($email)) {
        $campos['email'] = 'no debe estar vacío';
    }
    if (enBlanco($password)) {
        $campos['password'] = 'no debe estar vacío';
    }
    if ($campos !== []) {
        \datosInvalidos($campos);
    }
    return ['email' => $email, 'password' => $password];
}

/** OlvidePasswordRequest: { "email": "..." }. */
function leerOlvide(array $cuerpo): string
{
    $email = texto($cuerpo, 'email');
    if (enBlanco($email)) {
        \datosInvalidos(['email' => 'El email es obligatorio']);
    }
    if (!esEmailValido($email)) {
        \datosInvalidos(['email' => 'debe ser una dirección de correo electrónico con formato correcto']);
    }
    return $email;
}

/** RestablecerPasswordRequest: { "token": "...", "password": "..." }. */
function leerRestablecer(array $cuerpo): array
{
    $token = texto($cuerpo, 'token');
    $password = texto($cuerpo, 'password');
    $campos = [];
    if (enBlanco($token)) {
        $campos['token'] = 'Falta el token del enlace';
    } elseif (largoJava($token) > 100) {
        $campos['token'] = 'el tamaño debe estar entre 0 y 100';
    }
    $error = errorPasswordNueva($password, 'La contraseña es obligatoria');
    if ($error !== null) {
        $campos['password'] = $error;
    }
    if ($campos !== []) {
        \datosInvalidos($campos);
    }
    return ['token' => $token, 'password' => $password];
}

/** CambiarPasswordRequest: { "passwordActual": "...", "passwordNueva": "..." }. */
function leerCambiarPassword(array $cuerpo): array
{
    $actual = texto($cuerpo, 'passwordActual');
    $nueva = texto($cuerpo, 'passwordNueva');
    $campos = [];
    if (enBlanco($actual)) {
        $campos['passwordActual'] = 'Escribe tu contraseña actual';
    }
    $error = errorPasswordNueva($nueva, 'La contraseña nueva es obligatoria');
    if ($error !== null) {
        $campos['passwordNueva'] = $error;
    }
    if ($campos !== []) {
        \datosInvalidos($campos);
    }
    return ['actual' => $actual, 'nueva' => $nueva];
}

/** GoogleRequest: credential obligatorio; el nombre y las casillas solo hacen falta la primera vez. */
function leerGoogle(array $cuerpo): array
{
    $credencial = texto($cuerpo, 'credential');
    $datos = [
        'credential' => $credencial,
        'nombre' => texto($cuerpo, 'nombre'),
        'mayorDe18' => casilla($cuerpo, 'mayorDe18'),
        'aceptaPrivacidad' => casilla($cuerpo, 'aceptaPrivacidad'),
        'aceptaConsentimiento' => casilla($cuerpo, 'aceptaConsentimiento'),
    ];
    if (enBlanco($credencial)) {
        \datosInvalidos(['credential' => 'Falta el token de Google']);
    }
    if (largoJava($credencial) > 4096) {
        \datosInvalidos(['credential' => 'el tamaño debe estar entre 0 y 4096']);
    }
    return $datos;
}

/** Las reglas de una contraseña nueva: las mismas que el registro (parte 3). null si vale. */
function errorPasswordNueva(?string $password, string $siFalta): ?string
{
    if (enBlanco($password)) {
        return $siFalta;
    }
    if (largoJava($password) < MIN_PASSWORD || largoJava($password) > MAX_PASSWORD) {
        return 'La contraseña debe tener entre ' . MIN_PASSWORD . ' y ' . MAX_PASSWORD . ' caracteres';
    }
    return null;
}

// ===================== Login y "yo" =====================

/** AuthService.login(): el JWT, o 401 / 403. Mismo mensaje si falla el email o la contraseña. */
function login(PDO $bd, string $email, string $password): array
{
    $consulta = $bd->prepare('SELECT id, email, nombre, rol, password_hash, verificado, activo, version_sesion
                              FROM usuarios WHERE email_normalizado = ?');
    $consulta->execute([normalizarEmail($email)]);
    $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
    // Si el email no existe, se compara igual con un hash cualquiera: así tarda lo mismo y por el
    // tiempo de respuesta no se puede saber qué emails están registrados.
    $correcta = password_verify($password, $usuario === false ? HASH_PARA_IGUALAR_TIEMPO : $usuario['password_hash']);
    if ($usuario === false || !$correcta) {
        \error(401, 'CREDENCIALES_INCORRECTAS', 'Email o contraseña incorrectos');
    }
    if (!(bool) $usuario['verificado']) {
        \error(403, 'CUENTA_NO_VERIFICADA', 'Tienes que confirmar tu email antes de entrar. Revisa tu correo.');
    }
    if (!(bool) $usuario['activo']) {
        \error(403, 'CUENTA_BLOQUEADA', 'Tu cuenta está bloqueada');
    }
    return respuestaLogin($usuario);
}

/** GET /api/auth/yo: UsuarioResponse del usuario de la sesión. */
function yo(PDO $bd, int $usuarioId): array
{
    return usuarioResponse(cargarUsuario($bd, $usuarioId, false));
}

/** LoginResponse: el token, cuántos segundos vale y quién es. */
function respuestaLogin(array $usuario): array
{
    return [
        'token' => \crearToken((int) $usuario['id'], (int) $usuario['version_sesion']),
        'expiraEnSegundos' => \segundosDeValidezToken(),
        'usuario' => usuarioResponse($usuario),
    ];
}

/** UsuarioResponse: id, email, nombre y rol. Nada más (ni hashes ni IPs). */
function usuarioResponse(array $usuario): array
{
    return [
        'id' => (int) $usuario['id'],
        'email' => $usuario['email'],
        'nombre' => $usuario['nombre'],
        'rol' => $usuario['rol'],
    ];
}

/** El usuario, o 404 USUARIO_NO_ENCONTRADO. Con $bloquear, la fila queda bloqueada (FOR UPDATE). */
function cargarUsuario(PDO $bd, int $usuarioId, bool $bloquear): array
{
    $consulta = $bd->prepare('SELECT id, email, nombre, rol, password_hash, verificado, activo, version_sesion
                              FROM usuarios WHERE id = ?' . ($bloquear ? ' FOR UPDATE' : ''));
    $consulta->execute([$usuarioId]);
    $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($usuario === false) {
        \error(404, 'USUARIO_NO_ENCONTRADO', 'Usuario no encontrado');
    }
    return $usuario;
}

// ===================== Contraseñas =====================

/**
 * «¿Has olvidado tu contraseña?»: si hay una cuenta activa con ese email, le manda un enlace (1 hora).
 * Si no, no hace nada: la ruta responde lo mismo, para no revelar qué emails están registrados.
 * Del token se guarda su HMAC (hashSeguro), no el token: el de verdad solo va en el correo.
 */
function olvidePassword(PDO $bd, string $email): void
{
    $consulta = $bd->prepare('SELECT id, email, nombre, activo FROM usuarios WHERE email_normalizado = ?');
    $consulta->execute([normalizarEmail($email)]);
    $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($usuario === false || !(bool) $usuario['activo']) {
        return;
    }
    $token = tokenAleatorio();
    \enTransaccion(function (PDO $bd) use ($usuario, $token): void {
        // Solo vale el último enlace que se pida
        invalidarTokensPendientes($bd, (int) $usuario['id'], TIPO_RECUPERAR_PASSWORD);
        $bd->prepare('INSERT INTO tokens_verificacion (usuario_id, token, tipo, expira, usado) VALUES (?, ?, ?, ?, 0)')
            ->execute([(int) $usuario['id'], \hashSeguro($token), TIPO_RECUPERAR_PASSWORD,
                gmdate('Y-m-d H:i:s', time() + VALIDEZ_TOKEN_PASSWORD)]);
    });
    // Una página del FRONT con el formulario, no una ruta de la API: si el antivirus del correo
    // "abre" el enlace para revisarlo, no gasta el token. Se manda después del commit (parte 6).
    $enlace = urlPublica() . '/restablecer-password.html?token=' . $token;
    \enviarRecuperacionPassword($usuario['email'], $usuario['nombre'], $enlace);
}

/** Pone la contraseña nueva con el token del enlace. Cierra todas las sesiones abiertas de esa cuenta. */
function restablecerPassword(PDO $bd, string $token, string $password): void
{
    $hash = cifrarPassword($password); // bcrypt es lento a propósito: fuera de la transacción
    \enTransaccion(function (PDO $bd) use ($token, $hash): void {
        // La fila del token queda bloqueada: dos peticiones a la vez con el mismo enlace no pasan las dos
        $consulta = $bd->prepare('SELECT t.id, t.usuario_id, t.usado, t.expira, u.activo
                                  FROM tokens_verificacion t JOIN usuarios u ON u.id = t.usuario_id
                                  WHERE t.token = ? AND t.tipo = ? FOR UPDATE');
        $consulta->execute([\hashSeguro($token), TIPO_RECUPERAR_PASSWORD]);
        $fila = $consulta->fetch(PDO::FETCH_ASSOC);
        if ($fila === false || (bool) $fila['usado']) {
            \error(400, 'ENLACE_NO_VALIDO',
                'Este enlace no es válido o ya se ha usado. Pide otro desde «¿Has olvidado tu contraseña?».');
        }
        if (time() >= (new \DateTimeImmutable($fila['expira'], new \DateTimeZone('UTC')))->getTimestamp()) {
            \error(400, 'ENLACE_CADUCADO',
                'Este enlace ha caducado (dura 1 hora). Pide otro desde «¿Has olvidado tu contraseña?».');
        }
        if (!(bool) $fila['activo']) {
            \error(403, 'CUENTA_BLOQUEADA', 'Tu cuenta está bloqueada');
        }
        $bd->prepare('UPDATE tokens_verificacion SET usado = 1 WHERE id = ?')->execute([(int) $fila['id']]);
        invalidarTokensPendientes($bd, (int) $fila['usuario_id'], TIPO_RECUPERAR_PASSWORD);
        ponerPassword($bd, (int) $fila['usuario_id'], $hash);
    });
}

/**
 * Cambia la contraseña sabiendo la actual. Cierra las demás sesiones y devuelve un token NUEVO
 * (el front lo guarda en lugar del anterior).
 */
function cambiarPassword(PDO $bd, int $usuarioId, string $actual, string $nueva): array
{
    return \enTransaccion(function (PDO $bd) use ($usuarioId, $actual, $nueva): array {
        $usuario = cargarUsuario($bd, $usuarioId, true);
        if (!password_verify($actual, $usuario['password_hash'])) {
            \error(400, 'PASSWORD_INCORRECTA', 'La contraseña no es correcta');
        }
        ponerPassword($bd, $usuarioId, cifrarPassword($nueva));
        return respuestaLogin(cargarUsuario($bd, $usuarioId, false));
    });
}

/**
 * Usuario.cambiarPassword(): la contraseña nueva, version_sesion + 1 (los JWT de antes dejan de valer)
 * y la cuenta verificada (el enlace llegó a su correo, así que es suyo).
 */
function ponerPassword(PDO $bd, int $usuarioId, string $hash): void
{
    $bd->prepare('UPDATE usuarios SET password_hash = ?, version_sesion = version_sesion + 1, verificado = 1
                  WHERE id = ?')->execute([$hash, $usuarioId]);
}

// ===================== «Continuar con Google» =====================

/**
 * AuthService.entrarConGoogle(): entra si ya tiene cuenta y, si no, la crea. Devuelve el mismo JWT
 * que el login. $google llega ya comprobada por comprobarTokenGoogle() (fuera de la transacción).
 *
 * @param array{id: string, email: string} $google
 */
function entrarConGoogle(PDO $bd, array $google, array $datos, ?string $ip): array
{
    return \enTransaccion(function (PDO $bd) use ($google, $datos, $ip): array {
        $consulta = $bd->prepare('SELECT id FROM usuarios WHERE google_sub = ? FOR UPDATE');
        $consulta->execute([$google['id']]);
        $id = $consulta->fetchColumn();
        // 1) Ya ha entrado antes con Google; si no, 2) se enlaza con su cuenta o 3) se crea
        $usuarioId = $id !== false ? (int) $id : enlazarOCrear($bd, $google, $datos, $ip);
        $usuario = cargarUsuario($bd, $usuarioId, false);
        if (!(bool) $usuario['activo']) {
            \error(403, 'CUENTA_BLOQUEADA', 'Tu cuenta está bloqueada');
        }
        return respuestaLogin($usuario);
    });
}

function enlazarOCrear(PDO $bd, array $google, array $datos, ?string $ip): int
{
    $normalizado = normalizarEmail($google['email']);
    $consulta = $bd->prepare('SELECT id, verificado, google_sub FROM usuarios WHERE email_normalizado = ? FOR UPDATE');
    $consulta->execute([$normalizado]);
    $mismoEmail = $consulta->fetch(PDO::FETCH_ASSOC);

    // 2) Ya tenía cuenta con contraseña y ese email verificado: es suya, se enlaza
    if ($mismoEmail !== false && (bool) $mismoEmail['verificado']) {
        if ($mismoEmail['google_sub'] !== null) {
            // Otra cuenta de Google tiene ahora ese email (p. ej. una empresa lo ha reasignado)
            \error(409, 'EMAIL_CON_OTRA_CUENTA_DE_GOOGLE',
                'Ese email ya está enlazado con otra cuenta de Google. Entra con tu email y contraseña.');
        }
        $bd->prepare('UPDATE usuarios SET google_sub = ?, verificado = 1 WHERE id = ?')
            ->execute([$google['id'], (int) $mismoEmail['id']]);
        return (int) $mismoEmail['id'];
    }

    // 3) Cuenta nueva: un nombre elegido por la persona y las mismas casillas que en el registro
    $nombre = $datos['nombre'];
    if (enBlanco($nombre) || !($datos['mayorDe18'] && $datos['aceptaPrivacidad'] && $datos['aceptaConsentimiento'])) {
        \error(400, 'REGISTRO_GOOGLE_INCOMPLETO',
            'Para crear tu cuenta, elige tu nombre, confirma que tienes 18 años o más y acepta la '
            . 'política de privacidad y el consentimiento.');
    }
    $nombre = recortar($nombre);
    if (largoJava($nombre) < MIN_NOMBRE || largoJava($nombre) > MAX_NOMBRE) {
        \error(400, 'NOMBRE_NO_VALIDO', 'El nombre debe tener entre 2 y 60 caracteres');
    }
    if (esCorreoTemporal($google['email'])) {
        \error(400, 'EMAIL_TEMPORAL', 'No se admiten correos temporales. Regístrate con tu correo habitual.');
    }
    // Contraseña aleatoria que nadie conoce: si quiere una, la pone con «¿Has olvidado tu contraseña?»
    $passwordQueNadieSabe = cifrarPassword(tokenAleatorio());
    $ahora = gmdate('Y-m-d H:i:s');
    $ipHash = \hashSeguro($ip);
    $version = versionPrivacidad();

    if ($mismoEmail === false) {
        $bd->prepare(
            'INSERT INTO usuarios (email, email_normalizado, nombre, password_hash, rol, verificado, activo,
                                   fecha_registro, ip_registro_hash, privacidad_aceptada_en, privacidad_version,
                                   consentimiento_en, mayor_18_confirmado, version_sesion, google_sub)
             VALUES (?, ?, ?, ?, ?, 1, 1, ?, ?, ?, ?, ?, 1, 0, ?)'
        )->execute([$google['email'], $normalizado, $nombre, $passwordQueNadieSabe, 'USUARIO', $ahora, $ipHash,
            $ahora, $version, $ahora, $google['id']]);
        return (int) $bd->lastInsertId();
    }

    // Había una cuenta SIN verificar con ese email: nadie demostró que fuera suyo (pudo crearla otra
    // persona) y, sin verificar, no ha podido entrar ni subir ni votar. Pasa a ser de quien lo ha
    // demostrado con Google: con su nombre, sus casillas y sin la contraseña de antes.
    $bd->prepare(
        'UPDATE usuarios SET nombre = ?, password_hash = ?, version_sesion = version_sesion + 1, verificado = 1,
                google_sub = ?, privacidad_aceptada_en = ?, privacidad_version = ?, consentimiento_en = ?,
                mayor_18_confirmado = 1, ip_registro_hash = ?
         WHERE id = ?'
    )->execute([$nombre, $passwordQueNadieSabe, $google['id'], $ahora, $version, $ahora, $ipHash,
        (int) $mismoEmail['id']]);
    return (int) $mismoEmail['id'];
}
