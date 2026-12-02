<?php
/*
 * ÚNICO PUNTO DE ENTRADA DE LA API: todas las peticiones /api/... llegan aquí.
 *  - Con Apache, por el .htaccess de esta carpeta.
 *  - Con nginx, por la regla "location ^~ /api/" de docs/nginx-ejemplo.conf (parte 5).
 *  - En vuestro ordenador, sin Apache:  php -S localhost:8080 api/index.php
 *
 * Solo busca dónde está el resto del backend (src/, vendor/, api/rutas/, config.php) y lo arranca:
 *  - Lo normal: esta carpeta api/ está dentro del backend, como en el repositorio.
 *  - Si en el hosting lo privado va FUERA de la carpeta pública, se crea aquí al lado un archivo
 *    "ruta-del-backend.php" (no va a Git) con la carpeta privada:
 *        <?php return '/ruta/completa/a/la/carpeta/privada';
 */

declare(strict_types=1);

$raiz = is_file(__DIR__ . '/ruta-del-backend.php')
    ? require __DIR__ . '/ruta-del-backend.php'
    : dirname(__DIR__);

require_once $raiz . '/src/nucleo/arranque.php';

// Solo en vuestro ordenador (php -S): las fotos de imagenes/, como las servía el backend Java en local
// (el front con Live Server las pide a http://localhost:8080/imagenes/...). En el hosting las sirve el
// servidor web (Apache o nginx) directamente y nunca llegan aquí.
if (PHP_SAPI === 'cli-server'
    && preg_match('#^/imagenes/([A-Za-z0-9][A-Za-z0-9_-]*\.jpg)$#', (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), $foto) === 1) {
    $archivo = rtrim((string) config('imagenes.directorio', ''), '/\\') . '/' . $foto[1];
    if (!is_file($archivo)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($archivo));
    readfile($archivo);
    exit;
}

atenderPeticion();
