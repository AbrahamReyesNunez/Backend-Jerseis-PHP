<?php
/*
 * Quién hace la petición y qué puede hacer (equivale a FiltroJwt, UsuarioActual y SeguridadConfig).
 *
 * En una ruta:
 *     $yo = usuarioActual();        // ['id' => 5, 'email' => 'ana@...', 'rol' => 'USUARIO']; sin sesión, 401
 *     $admin = exigirRol('ADMIN');  // lo mismo, y 403 si no es admin
 *     $yo = usuarioActualOpcional();// en rutas públicas: el usuario, o null si no hay sesión
 *
 * La sesión viaja en la cabecera  "Authorization: Bearer <token>". El usuario se lee de la BD en
 * cada petición (como en el Java): si el admin bloquea una cuenta o le cambia el rol, se aplica al
 * momento, y si la persona cambia la contraseña, sus tokens viejos dejan de valer.
 *
 * IMPORTANTE: además, atenderPeticion() aplica ANTES de cada ruta las mismas reglas que
 * SeguridadConfig.java (comprobarAcceso(), abajo). Que el front oculte un botón no protege
 * nada: cualquiera puede llamar a la API con Postman o curl.
 */

declare(strict_types=1);

/**
 * El usuario de la sesión, o null si no hay sesión válida. Un token mal firmado, caducado o
 * viejo, o de una cuenta bloqueada, sin verificar o borrada, cuenta como "sin sesión".
 */
function usuarioActualOpcional(): ?array
{
    if (EstadoNucleo::$usuarioBuscado) {
        return EstadoNucleo::$usuario;
    }
    EstadoNucleo::$usuarioBuscado = true;

    $cabecera = cabeceraAutorizacion();
    if ($cabecera === null || !str_starts_with($cabecera, 'Bearer ')) {
        return null;
    }
    $token = leerToken(substr($cabecera, strlen('Bearer ')));
    if ($token === null) {
        return null;
    }

    $consulta = bd()->prepare(
        'SELECT id, email, rol, version_sesion, verificado, activo, borrada_en FROM usuarios WHERE id = ?'
    );
    $consulta->execute([$token['usuarioId']]);
    $fila = $consulta->fetch();
    if ($fila === false
        // Ha cambiado la contraseña después de crear este token: ya no vale
        || (int) $fila['version_sesion'] !== $token['versionSesion']
        // Usuario.puedeIniciarSesion() del Java: verificado, activo y sin borrar
        || !$fila['verificado'] || !$fila['activo'] || $fila['borrada_en'] !== null) {
        return null;
    }

    return EstadoNucleo::$usuario = [
        'id' => (int) $fila['id'],
        'email' => $fila['email'],
        'rol' => $fila['rol'],
    ];
}

/** El usuario de la sesión. Sin sesión válida: 401 NO_AUTENTICADO. */
function usuarioActual(): array
{
    return usuarioActualOpcional()
        ?? error(401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
}

/** El usuario de la sesión, si tiene ese rol ('ADMIN'). Sin sesión: 401. Con otro rol: 403 SIN_PERMISO. */
function exigirRol(string $rol): array
{
    $usuario = usuarioActual();
    if ($usuario['rol'] !== $rol) {
        error(403, 'SIN_PERMISO', 'No tienes permiso para hacer esto');
    }
    return $usuario;
}

// ----- Las reglas de SeguridadConfig.java -----

/** Públicas con cualquier método. */
const RUTAS_PUBLICAS = [
    '/api/auth/registro', '/api/auth/login', '/api/auth/google', '/api/auth/verificar',
    '/api/auth/reenviar-verificacion', '/api/auth/olvide-password', '/api/auth/restablecer-password',
];

/**
 * Públicas solo con GET: la fase, los ganadores (cuando ya se han publicado) y la galería.
 * Solo estas rutas exactas: /api/jerseys/mios sigue pidiendo sesión.
 */
const RUTAS_PUBLICAS_GET = ['/api/fase', '/api/resultados', '/api/jerseys'];

/** Todo lo que empieza así es solo del ADMIN (el jurado no tiene cuenta: el admin marca lo que decide). */
const PREFIJOS_SOLO_ADMIN = ['/api/ranking', '/api/jurado', '/api/admin'];

/** 'publica', 'admin' o 'sesion' (todo lo demás: basta con haber iniciado sesión). */
function nivelDeAcceso(string $metodo, string $ruta): string
{
    if (in_array($ruta, RUTAS_PUBLICAS, true)
        || ($metodo === 'GET' && in_array($ruta, RUTAS_PUBLICAS_GET, true))) {
        return 'publica';
    }
    foreach (PREFIJOS_SOLO_ADMIN as $prefijo) {
        if ($ruta === $prefijo || str_starts_with($ruta, $prefijo . '/')) {
            return 'admin';
        }
    }
    return 'sesion';
}

/**
 * Se aplica antes de buscar la ruta, como Spring Security: por eso una ruta que no existe da
 * 401 sin sesión (y 404 con ella), igual que el Java.
 */
function comprobarAcceso(string $metodo, string $ruta): void
{
    match (nivelDeAcceso($metodo, $ruta)) {
        'publica' => null,
        'admin' => exigirRol('ADMIN'),
        'sesion' => usuarioActual(),
    };
}
