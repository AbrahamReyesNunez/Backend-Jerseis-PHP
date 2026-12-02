<?php
/**
 * Cabeceras de seguridad y errores de PHP ocultos.
 *
 * Las cabeceras son las mismas que Spring Security pone por defecto en TODAS las respuestas
 * del Java (SeguridadConfig no las cambia). Se ponen desde PHP para que funcionen aunque el
 * hosting no tenga mod_headers; docs/parte-11-seguridad.md trae además el bloque de .htaccess.
 *
 * Uso: la parte 1 llama a las dos funciones al principio de api/index.php.
 */

declare(strict_types=1);

function aplicarCabecerasSeguridad(): void
{
    if (headers_sent()) {
        return;
    }
    header_remove('X-Powered-By'); // no decir qué versión de PHP hay
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('X-XSS-Protection: 0');
    header('Cache-Control: no-cache, no-store, max-age=0, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');
    // Los navegadores solo hacen caso a esta cabecera si llega por HTTPS
    header('Strict-Transport-Security: max-age=31536000 ; includeSubDomains');
}

/**
 * Un error de PHP no puede enseñar rutas, consultas ni contraseñas al visitante:
 * se apunta en el log del servidor y el cliente solo recibe el JSON de error.
 */
function ocultarErroresPhp(): void
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
}
