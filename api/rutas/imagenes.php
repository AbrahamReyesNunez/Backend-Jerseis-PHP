<?php
declare(strict_types=1);

/*
 * Parte 8 · Carga de las funciones compartidas de imágenes.
 *
 * Esta parte no tiene rutas HTTP propias. El núcleo carga automáticamente todos los archivos
 * api/rutas/*.php; aprovechamos este punto de carga para que las funciones de fotos estén
 * disponibles cuando se ejecuten las rutas de las partes 7 y 10.
 */
require_once __DIR__ . '/../../src/imagenes/imagenes.php';
