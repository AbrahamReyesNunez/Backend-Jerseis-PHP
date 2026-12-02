<?php
/*
 * ARRANQUE DEL BACKEND (parte 1 · núcleo).
 *
 * Carga el núcleo y deja PHP igual para todos: horas en UTC, errores fuera de la respuesta...
 * Lo usan api/index.php en cada petición y los scripts de línea de comandos (cron/avisos.php):
 *     require_once __DIR__ . '/../src/nucleo/arranque.php';
 *
 * Qué da el núcleo (cada archivo explica lo suyo):
 *   router.php        ruta()
 *   respuestas.php    responder(), sinContenido(), redirigir()
 *   errores.php       error(), datosInvalidos(), jsonInvalido(), parametroInvalido(), faltaArchivo(),
 *                     archivoDemasiadoGrande(), esViolacionDeRestriccion()
 *   contrasenas.php   hashPassword()
 *   peticion.php      cuerpoJson(), parametro(), idDeLaUrl()
 *   sesion.php        usuarioActual(), usuarioActualOpcional(), exigirRol()
 *   jwt.php           crearToken(), segundosDeValidezToken()
 *   bd.php            bd(), enTransaccion()
 *   cliente.php       datosCliente(), hashSeguro()
 *   fechas.php        ahora(), fechaIso(), fechaBd()
 *   configuracion.php config()
 */

declare(strict_types=1);

if (defined('RAIZ_BACKEND')) {
    return; // ya cargado
}

if (PHP_VERSION_ID < 80200) {
    error_log('El backend necesita PHP 8.2 o más nuevo (el hosting tiene 8.4). Este es ' . PHP_VERSION);
    http_response_code(500);
    exit(1);
}

/** La carpeta del backend: la que tiene src/, vendor/, api/rutas/ y config.php */
define('RAIZ_BACKEND', dirname(__DIR__, 2));

// Ningún error de PHP llega al visitante (rutas, consultas, contraseñas...): van al log del servidor.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
// En el log, las trazas de los errores sin los valores de los parámetros (podrían ser contraseñas)
ini_set('zend.exception_ignore_args', '1');
error_reporting(E_ALL);
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// Un aviso de PHP (variable sin definir, índice que no existe...) es un error de verdad, como en
// Java: para la petición y responde 500. Lo que se silencia con @ no cuenta. Los avisos de
// "obsoleto" (E_DEPRECATED) solo van al log: los dan a veces las librerías.
set_error_handler(static function (int $nivel, string $mensaje, string $archivo, int $linea): bool {
    if (!(error_reporting() & $nivel) || ($nivel & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
        return false;
    }
    throw new ErrorException($mensaje, 0, $nivel, $archivo, $linea);
});

// Librerías (firebase/php-jwt y phpmailer). Si no está vendor/, falla al usarlas, con un aviso claro.
if (is_file(RAIZ_BACKEND . '/vendor/autoload.php')) {
    require_once RAIZ_BACKEND . '/vendor/autoload.php';
}

require_once __DIR__ . '/estado.php';
require_once __DIR__ . '/configuracion.php';
require_once __DIR__ . '/errores.php';
require_once __DIR__ . '/respuestas.php';
require_once __DIR__ . '/peticion.php';
require_once __DIR__ . '/fechas.php';
require_once __DIR__ . '/bd.php';
require_once __DIR__ . '/cliente.php';
require_once __DIR__ . '/jwt.php';
require_once __DIR__ . '/contrasenas.php';
require_once __DIR__ . '/sesion.php';
require_once __DIR__ . '/router.php';
require_once __DIR__ . '/atender.php';

// Parte 11 (seguridad): la IP real detrás de Cloudflare y las cabeceras de seguridad de todas las
// respuestas. Se carga aquí porque lo necesitan todas las rutas, no una en concreto.
if (is_file(RAIZ_BACKEND . '/src/seguridad/seguridad.php')) {
    require_once RAIZ_BACKEND . '/src/seguridad/seguridad.php';
}
