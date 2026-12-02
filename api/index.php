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
atenderPeticion();
