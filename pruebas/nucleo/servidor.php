<?php
/*
 * SOLO PARA PRUEBAS: el backend con las rutas de prueba del núcleo (rutas.php) en lugar de las de
 * api/rutas/. Lo arranca casos.php con el servidor de desarrollo de PHP (php -S), y se niega a
 * funcionar en cualquier otro (en el hosting no se sube la carpeta pruebas/).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../src/nucleo/arranque.php';
atenderPeticion([__DIR__ . '/rutas.php']);
