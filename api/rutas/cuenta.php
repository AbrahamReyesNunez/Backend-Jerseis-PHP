<?php
declare(strict_types=1);

/*
 * Parte 4 · Cambiar la contraseña (cuenta/CuentaController.java). POST /api/cuenta/borrar es de la
 * parte 12 (api/rutas/votos.php).
 */

require_once __DIR__ . '/../../src/auth/auth.php';

// Cierra las sesiones de los otros navegadores y devuelve un token NUEVO (el front guarda este)
ruta('POST', '/api/cuenta/cambiar-password', function (): void {
    $yo = usuarioActual();
    $datos = Auth\leerCambiarPassword(cuerpoJson());
    // Mismo límite que el login: también aquí se podrían probar contraseñas
    comprobarLimite(LIMITE_LOGIN);
    responder(200, Auth\cambiarPassword(bd(), (int) $yo['id'], $datos['actual'], $datos['nueva']));
});
