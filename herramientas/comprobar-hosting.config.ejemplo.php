<?php
/**
 * Ajustes de comprobar-hosting.php (parte 5).
 *
 * Cópialo como comprobar-hosting.config.php EN EL HOSTING, junto al script, y rellénalo allí.
 * Ese archivo NO va a Git (está en herramientas/.gitignore) ni se pega en ningún chat.
 * Al acabar las comprobaciones se borran del hosting los dos archivos (ver docs/DESPLIEGUE.md).
 */

declare(strict_types=1);

return [
    // Clave para abrir la página: 24 caracteres o más, al azar. Sin ella el script no responde.
    'clave' => '',

    // Desde el día siguiente a esta fecha (UTC) el script responde 404, aunque se olvide borrarlo.
    'caduca' => '2026-12-06',

    // Base de datos del hosting (los datos del panel). Usuario vacío = no se prueba la BD.
    'bd' => [
        'host' => '',
        'puerto' => 3306,
        'nombre' => '',
        'usuario' => '',
        'password' => '',
    ],

    // Servidor de correo de la parte 6. Solo se comprueba que se llega a él y que acepta STARTTLS.
    'smtp' => [
        'host' => 'mail.victoriafp.com',
        'puerto' => 587,
    ],

    // Carpeta de las fotos (parte 8). Vacía = <carpeta pública>/imagenes
    'imagenes' => [
        'carpeta' => '',
        'url' => '/imagenes/',
    ],

    // Lo que NO se puede abrir desde fuera. Rutas desde la raíz del dominio.
    'urls_privadas' => [
        '/config.php',
        '/src/nucleo/',
        '/sql/esquema.sql',
        '/vendor/autoload.php',
        '/composer.json',
        '/.git/HEAD',
        '/cron/avisos.php',
    ],

    // Una ruta de la API para ver si /api/* llega a api/index.php (parte 1).
    'api_prueba' => '/api/fase',
];
