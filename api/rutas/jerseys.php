<?php
declare(strict_types=1);

/*
 * Parte 7 · Subir jerseys y "mis jerseys" (de JerseyController.java, solo estas 2 rutas).
 * GET /api/jerseys (la galería) es de la parte 9.
 *
 * Funciones de otras partes que usa este módulo.
 * Con el nombre del documento de reparto:
 *   Parte 1:  error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
 *             usuarioActual(): array             el usuario de la sesión, con su 'id'; si no hay: 401 NO_AUTENTICADO
 *   Parte 9:  exigirFase(string $accion, string ...$permitidas): string      devuelve la fase actual
 * Con un nombre propuesto (los mismos que la parte 10), que hay que ajustar cuando exista la versión buena:
 *   Parte 1:  ruta(string $metodo, string $ruta, callable $funcion)
 *             responder(int $http, mixed $datos): void
 *   Parte 2:  bd(): PDO                          con ERRMODE_EXCEPTION, utf8mb4, UTC y READ COMMITTED
 *   Parte 8:  procesarImagen(string $contenido): string
 *                 comprueba la foto (ProcesadorImagenes.procesar) y devuelve el JPEG limpio. Si no vale,
 *                 lanza FotoNoValida (clase global, extends RuntimeException) con la propiedad pública
 *                 $codigo (FORMATO_NO_VALIDO, FOTO_ILEGIBLE...) y el mensaje del Java. No llama a error():
 *                 la parte 7 tiene que añadir "Foto de detrás: " al mensaje de la segunda foto.
 *             guardarImagen(string $nombre, string $contenido): void
 *             borrarImagen(string $nombre): void
 *             urlImagen(string $nombre): string
 */

require_once __DIR__ . '/../../src/jerseys/archivos.php';
require_once __DIR__ . '/../../src/jerseys/jerseys.php';

// En las dos, lo primero es la sesión: sin ella, 401 sin mirar nada más (como en el Java).

ruta('POST', '/api/jerseys', function (): void {
    $yo = usuarioActual();
    Jerseys\comprobarPeticionMultipart();
    responder(201, Jerseys\subirJersey(
        bd(),
        (int) $yo['id'],
        Jerseys\leerArchivo('foto'),
        Jerseys\leerArchivo('fotoTrasera')
    ));
});

ruta('GET', '/api/jerseys/mios', function (): void {
    $yo = usuarioActual();
    responder(200, Jerseys\misJerseys(bd(), (int) $yo['id']));
});
