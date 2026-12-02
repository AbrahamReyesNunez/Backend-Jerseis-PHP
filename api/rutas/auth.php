<?php
declare(strict_types=1);

/*
 * Parte 4 · Login, contraseñas y Google (de auth/AuthController.java: login, yo, olvide-password,
 * restablecer-password y google). Registro, verificar y reenviar son de la parte 3 (registro.php).
 *
 * Como en el Java: primero se lee y valida el cuerpo (un 400 no gasta intentos), después el límite de
 * peticiones (parte 11) y por último lo demás. Google se comprueba fuera de la transacción.
 */

require_once __DIR__ . '/../../src/auth/auth.php';

ruta('POST', '/api/auth/login', function (): void {
    $datos = Auth\leerLogin(cuerpoJson());
    comprobarLimite(LIMITE_LOGIN);
    responder(200, Auth\login(bd(), $datos['email'], $datos['password']));
});

ruta('GET', '/api/auth/yo', function (): void {
    $yo = usuarioActual();
    responder(200, Auth\yo(bd(), (int) $yo['id']));
});

// Lo mismo exista o no la cuenta: no se revela qué emails están registrados
ruta('POST', '/api/auth/olvide-password', function (): void {
    $email = Auth\leerOlvide(cuerpoJson());
    comprobarLimite(LIMITE_RECUPERAR_PASSWORD);
    Auth\olvidePassword(bd(), $email);
    responder(200, ['mensaje' => 'Si hay una cuenta con ese email, te hemos enviado un enlace para cambiar '
        . 'la contraseña. Revisa tu correo (y el spam).']);
});

ruta('POST', '/api/auth/restablecer-password', function (): void {
    $datos = Auth\leerRestablecer(cuerpoJson());
    Auth\restablecerPassword(bd(), $datos['token'], $datos['password']);
    responder(200, ['mensaje' => 'Contraseña cambiada. Ya puedes iniciar sesión con la nueva.']);
});

// «Continuar con Google»: entra con el ID token del botón de Google, o crea la cuenta
ruta('POST', '/api/auth/google', function (): void {
    $datos = Auth\leerGoogle(cuerpoJson());
    comprobarLimite(LIMITE_LOGIN);
    $cuenta = Auth\comprobarTokenGoogle($datos['credential']);
    responder(200, Auth\entrarConGoogle(bd(), $cuenta, $datos, datosCliente()['ip']));
});
