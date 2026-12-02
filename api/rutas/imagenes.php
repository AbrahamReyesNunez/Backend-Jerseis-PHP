<?php
declare(strict_types=1);

/*
 * Parte 8 · Fotos. No tiene rutas propias: este archivo solo carga procesarImagen(), guardarImagen(),
 * borrarImagen() y urlImagen() (src/imagenes/imagenes.php) para las partes que las usan
 * (7 subir jerseys, 9 galería, 10 retirar jerseys, 12 borrar cuenta, 14 ranking y 15 resultados).
 *
 * Las fotos se sirven tal cual desde la carpeta imagenes/ (config 'imagenes.directorio'), que no
 * ejecuta nada: imagenes/.htaccess con Apache, o el bloque /imagenes/ de docs/nginx-ejemplo.conf.
 */

require_once __DIR__ . '/../../src/imagenes/imagenes.php';
