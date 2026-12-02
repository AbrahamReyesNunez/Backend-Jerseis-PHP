<?php
/*
 * Pasa TODAS las pruebas del backend, una detrás de otra, y dice cuáles fallan.
 *
 *     php pruebas/todas.php
 *
 * Necesita MySQL (o el MariaDB de XAMPP) encendido: las variables BD_HOST, BD_PUERTO, BD_USUARIO y
 * BD_PASSWORD (por defecto 127.0.0.1, 3306, root y sin contraseña, como XAMPP) valen para todas.
 * Cada prueba usa su propia base de datos de pruebas: no toca la vuestra ni vuestro config.php.
 *
 * OJO: con display_errors = On (el php.ini de XAMPP), el caso 15c de pruebas/jerseys (petición de más
 * de 21 MB) falla: PHP escribe su aviso antes de que empiece el backend. En el hosting tiene que
 * estar en Off (parte 11), y con Off pasa.
 * Sale con 0 si todo va bien y con 1 si falla alguna.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$host = getenv('BD_HOST') ?: '127.0.0.1';
$puerto = getenv('BD_PUERTO') ?: '3306';
$usuario = getenv('BD_USUARIO') ?: 'root';
$password = (string) getenv('BD_PASSWORD');

// La parte 11 usa otras variables y una base de datos ya creada
$entorno = getenv();
$entorno['PRUEBAS_DSN'] = "mysql:host=$host;port=$puerto;dbname=jerseys_pruebas;charset=utf8mb4";
$entorno['PRUEBAS_USUARIO'] = $usuario;
$entorno['PRUEBAS_PASSWORD'] = $password;
$mysql = new PDO("mysql:host=$host;port=$puerto;charset=utf8mb4", $usuario, $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mysql->exec('CREATE DATABASE IF NOT EXISTS jerseys_pruebas CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');

$pruebas = [
    'Parte 1 · núcleo' => 'pruebas/nucleo/casos.php',
    'Parte 2 · base de datos' => 'pruebas/bd/casos.php',
    'Parte 3 · registro' => 'pruebas/registro/casos.php',
    'Parte 4 · Google' => 'pruebas/auth/google.php',
    'Parte 6 · correos' => 'pruebas/correo/casos.php',
    'Parte 7 · subir jerseys' => 'pruebas/jerseys/casos.php',
    'Parte 8 · fotos' => 'pruebas/imagenes/casos.php',
    'Parte 9 · fases y galería' => 'pruebas/fase/casos.php',
    'Parte 10 · moderación' => 'pruebas/moderacion/casos.php',
    'Parte 11 · seguridad' => 'pruebas/seguridad/probar.php',
    'Parte 14 · ranking' => 'pruebas/ranking/probar.php',
    'Parte 15 · jurado' => 'pruebas/jurado/prueba_jurado.php',
    'Todo junto (de la subida a los resultados)' => 'pruebas/flujo/casos.php',
    'Contrato con el front (main.js)' => 'pruebas/front/casos.php',
];

$raiz = dirname(__DIR__);
$fallan = [];
foreach ($pruebas as $nombre => $archivo) {
    $inicio = microtime(true);
    $proceso = proc_open([PHP_BINARY, $archivo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias, $raiz, $entorno);
    $normal = (string) stream_get_contents($tuberias[1]);
    $salida = $normal . stream_get_contents($tuberias[2]);
    fclose($tuberias[1]);
    fclose($tuberias[2]);
    $codigo = proc_close($proceso);
    // La última línea con contenido suele ser el resumen ("45 de 45 casos bien", "Todo bien"...)
    $lineas = array_values(array_filter(array_map('trim', explode("\n", $normal)),
        fn($l) => $l !== '' && !str_starts_with($l, 'Warning:') && !str_starts_with($l, 'PHP Warning:')));
    $resumen = $lineas === [] ? '' : end($lineas);
    printf("%-4s %-44s %5.1f s  %s\n", $codigo === 0 ? 'OK' : 'MAL', $nombre, microtime(true) - $inicio,
        mb_substr($resumen, 0, 60));
    if ($codigo !== 0) {
        $fallan[$nombre] = $salida;
    }
}

$mysql->exec('DROP DATABASE IF EXISTS jerseys_pruebas');

foreach ($fallan as $nombre => $salida) {
    echo "\n===== $nombre =====\n" . $salida;
}
echo "\n" . (count($pruebas) - count($fallan)) . ' de ' . count($pruebas) . " pruebas bien.\n";
exit($fallan === [] ? 0 : 1);
