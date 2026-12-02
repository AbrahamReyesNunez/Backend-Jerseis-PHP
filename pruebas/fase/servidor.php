<?php
/*
 * SOLO PARA PRUEBAS: el backend de verdad (núcleo de la parte 1) con solo las rutas de la parte 9.
 * Lo arranca casos.php con el servidor de desarrollo de PHP (php -S) y la configuración temporal de
 * la variable CONFIG_JERSEYS. Se niega a funcionar en cualquier otro servidor (en el hosting no se
 * sube la carpeta pruebas/). Igual que pruebas/nucleo/servidor.php.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../src/nucleo/arranque.php';
atenderPeticion([__DIR__ . '/../../api/rutas/fase.php']);
