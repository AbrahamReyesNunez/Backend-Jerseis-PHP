<?php
/*
 * Parte 13 · Avisos por correo (aviso/TareaAvisos.java). Lo ejecuta el cron del hosting CADA MINUTO:
 *
 *     php /ruta/al/backend/cron/avisos.php
 *
 * En cada vuelta: si acaba de empezar la votación, el cierre o los resultados, prepara el aviso para
 * todos (una sola vez), y manda los siguientes 10 correos pendientes. Todo está en src/avisos/avisos.php.
 *
 * Solo se puede ejecutar desde la línea de comandos: desde el navegador responde 404. La carpeta cron/
 * va fuera de la carpeta pública (docs/DESPLIEGUE.md).
 * Sale con 0 si todo va bien y con 1 si algo falla (el detalle, en el log de PHP).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/nucleo/arranque.php';
require_once RAIZ_BACKEND . '/src/avisos/avisos.php';

try {
    $hecho = Avisos\ejecutar(bd());
    // Solo se escribe algo si ha pasado algo (el cron suele mandar por correo lo que se escriba)
    if ($hecho['preparados'] + $hecho['descartados'] + $hecho['enviados'] + $hecho['fallidos'] > 0) {
        echo sprintf("Fase %s: %d preparados, %d descartados, %d enviados, %d fallidos\n", $hecho['fase'],
            $hecho['preparados'], $hecho['descartados'], $hecho['enviados'], $hecho['fallidos']);
    }
    exit(0);
} catch (Throwable $e) {
    error_log('cron/avisos.php: ' . $e);
    fwrite(STDERR, "Error en los avisos: {$e->getMessage()}\n");
    exit(1);
}
