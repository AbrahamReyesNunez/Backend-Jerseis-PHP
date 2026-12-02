<?php
/*
 * Parte 8 · Fotos (traducción de imagen/ProcesadorImagenes.java, AlmacenImagenes.java y AlmacenLocal.java).
 *
 * Lo que usan las demás partes (funciones globales, con los nombres que ya llaman las partes 7, 9,
 * 10, 12, 14 y 15):
 *
 *   procesarImagen(string $contenido): string
 *       Comprueba la foto y devuelve un JPEG "limpio". Si no vale, lanza FotoNoValida (con ->codigo y
 *       el mensaje del Java). No llama a error(): la parte 7 añade "Foto de detrás: " a la segunda.
 *   guardarImagen(string $nombre, string $contenido): void      en config('imagenes.directorio')
 *   borrarImagen(string $nombre): void                           no falla si ya no existía
 *   urlImagen(string $nombre): string                            config('imagenes.url_base') . $nombre
 *
 * Qué hace procesarImagen(), como el Java:
 *   1. Comprueba que es de verdad un JPG o un PNG mirando sus primeros bytes, no la extensión:
 *      un .php renombrado a .jpg no pasa.
 *   2. Lee el ancho y el alto de la cabecera ANTES de decodificarla entera (imágenes "bomba").
 *   3. La decodifica con GD y la pone derecha (orientación EXIF de las fotos de móvil).
 *   4. La reduce a 1600 px de lado como mucho y la pinta sobre fondo blanco (los PNG transparentes).
 *   5. La vuelve a guardar como JPEG (calidad 85). Al recodificarla se PIERDEN los datos EXIF, también
 *      la ubicación GPS, y cualquier cosa escondida en el archivo.
 *
 * Diferencias con el Java:
 *   - No hay detección automática de caras ni de desnudos (OpenCV no existe en el hosting): el admin
 *     revisa las fotos a mano (docs/parte-08-fotos.md).
 *   - Además de los 50 millones de píxeles del Java, una foto que no cabe en la memoria de PHP
 *     (memory_limit) da el mismo error, FOTO_DEMASIADO_GRANDE, en vez de tumbar la petición con un 500.
 *   - La orientación EXIF se lee a mano (unas líneas más abajo): la extensión exif de PHP puede no estar
 *     en el hosting.
 */

declare(strict_types=1);

const IMAGEN_LADO_MAXIMO = 1600;
const IMAGEN_LADO_MINIMO = 200;
/** Evita imágenes "bomba" que agotan la memoria (como el Java). */
const IMAGEN_PIXELES_MAXIMOS = 50_000_000;
const IMAGEN_CALIDAD_JPEG = 85;

/** Una foto que no vale. $codigo es el del Java (FORMATO_NO_VALIDO, FOTO_ILEGIBLE...). */
final class FotoNoValida extends RuntimeException
{
    public function __construct(public readonly string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

/** ProcesadorImagenes.procesar(): la foto lista para publicar, en JPEG. */
function procesarImagen(string $contenido): string
{
    if ($contenido === '') {
        throw new FotoNoValida('FOTO_VACIA', 'No has enviado ninguna foto');
    }
    $esJpg = esJpg($contenido);
    if (!$esJpg && !esPng($contenido)) {
        throw new FotoNoValida('FORMATO_NO_VALIDO', 'La foto debe ser JPG o PNG');
    }

    // Solo la cabecera (ancho y alto), sin decodificar la imagen entera
    $cabecera = @getimagesizefromstring($contenido);
    if ($cabecera === false || !in_array($cabecera[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
        || $cabecera[0] < 1 || $cabecera[1] < 1) {
        throw fotoIlegible();
    }
    [$ancho, $alto] = $cabecera;
    if ($ancho * $alto > IMAGEN_PIXELES_MAXIMOS || !cabeEnMemoria($ancho, $alto)) {
        throw new FotoNoValida('FOTO_DEMASIADO_GRANDE', 'La foto tiene demasiados píxeles');
    }
    if (min($ancho, $alto) < IMAGEN_LADO_MINIMO) {
        throw new FotoNoValida('FOTO_DEMASIADO_PEQUENA',
            'La foto debe medir al menos ' . IMAGEN_LADO_MINIMO . ' px de lado');
    }

    // Con @: un archivo roto da avisos de GD, y el núcleo convierte los avisos en errores (500)
    $imagen = @imagecreatefromstring($contenido);
    if ($imagen === false) {
        throw fotoIlegible();
    }
    if ($esJpg) {
        $imagen = ponerDerecha($imagen, orientacionExif($contenido));
    }
    return codificarJpeg(reducirSobreBlanco($imagen));
}

/** AlmacenLocal.guardar(): guarda la foto ya procesada con ese nombre. */
function guardarImagen(string $nombre, string $contenido): void
{
    $ruta = rutaImagen($nombre);
    $carpeta = dirname($ruta);
    if (!is_dir($carpeta) && !@mkdir($carpeta, 0755, true) && !is_dir($carpeta)) {
        throw new RuntimeException('No se pudo crear la carpeta de las fotos');
    }
    // Primero en un archivo temporal y después se renombra: nadie puede ver la foto a medio escribir
    $temporal = $carpeta . '/.' . $nombre . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($temporal, $contenido, LOCK_EX) !== strlen($contenido)) {
        @unlink($temporal);
        throw new RuntimeException('No se pudo guardar la imagen');
    }
    @chmod($temporal, 0644);
    if (!@rename($temporal, $ruta)) {
        @unlink($temporal);
        throw new RuntimeException('No se pudo guardar la imagen');
    }
}

/** AlmacenLocal.borrar(): borra la foto. No falla si ya no existía. */
function borrarImagen(string $nombre): void
{
    $ruta = rutaImagen($nombre);
    if (is_file($ruta) && !@unlink($ruta) && is_file($ruta)) {
        throw new RuntimeException('No se pudo borrar la imagen');
    }
}

/** La dirección en la que se ve la foto (JerseyService.url del Java): imagenes.url_base + nombre. */
function urlImagen(string $nombre): string
{
    $base = (string) config('imagenes.url_base', '/imagenes/');
    return (str_ends_with($base, '/') ? $base : $base . '/') . $nombre;
}

// ===================== Por dentro =====================

/**
 * La ruta del archivo dentro de imagenes.directorio. Evita "path traversal": un nombre como
 * "../config.php" no puede salir de la carpeta (AlmacenLocal.resolver del Java).
 */
function rutaImagen(string $nombre): string
{
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*(\.[A-Za-z0-9]+)?$/', $nombre) !== 1) {
        throw new InvalidArgumentException('Nombre de archivo no permitido');
    }
    $carpeta = rtrim((string) config('imagenes.directorio', ''), '/\\');
    if ($carpeta === '') {
        throw new RuntimeException('Falta imagenes.directorio en config.php');
    }
    return $carpeta . '/' . $nombre;
}

function fotoIlegible(): FotoNoValida
{
    return new FotoNoValida('FOTO_ILEGIBLE', 'No se ha podido leer la foto');
}

/** "Números mágicos": los primeros bytes de cada formato (como el Java). */
function esJpg(string $b): bool
{
    return strlen($b) > 3 && $b[0] === "\xFF" && $b[1] === "\xD8" && $b[2] === "\xFF";
}

function esPng(string $b): bool
{
    return strlen($b) > 8 && $b[0] === "\x89" && substr($b, 1, 3) === 'PNG';
}

/**
 * ¿Cabe la foto decodificada en la memoria que le queda a PHP? GD usa 4 bytes por píxel, más lo que
 * necesitan las librerías de JPEG y PNG y la copia reducida. Sin esto, una foto de móvil enorme con
 * poca memory_limit tumbaría la petición (error fatal) en vez de dar un 400.
 */
function cabeEnMemoria(int $ancho, int $alto): bool
{
    $limite = trim((string) ini_get('memory_limit'));
    if ($limite === '' || $limite === '-1') {
        return true;
    }
    $numero = (int) $limite;
    $bytes = match (strtoupper(substr($limite, -1))) {
        'G' => $numero * 1024 ** 3,
        'M' => $numero * 1024 ** 2,
        'K' => $numero * 1024,
        default => $numero,
    };
    $necesario = $ancho * $alto * 5 + IMAGEN_LADO_MAXIMO * IMAGEN_LADO_MAXIMO * 4 + 16 * 1024 * 1024;
    return $necesario <= $bytes - memory_get_usage();
}

/**
 * La orientación EXIF de un JPEG (1 = ya está derecha; 2 a 8, girada o en espejo). Se busca a mano
 * el bloque APP1 "Exif" y, dentro, la etiqueta 0x0112 del primer directorio (IFD0).
 */
function orientacionExif(string $jpeg): int
{
    $largo = strlen($jpeg);
    $pos = 2; // después de FF D8
    while ($pos + 4 <= $largo) {
        if ($jpeg[$pos] !== "\xFF") {
            return 1;
        }
        $marca = ord($jpeg[$pos + 1]);
        if ($marca === 0xD9 || $marca === 0xDA) {
            return 1; // fin de la imagen o empiezan los datos: ya no hay metadatos
        }
        if ($marca === 0xFF) {
            $pos++; // relleno
            continue;
        }
        $tamano = unpack('n', substr($jpeg, $pos + 2, 2))[1];
        if ($marca === 0xE1 && substr($jpeg, $pos + 4, 6) === "Exif\0\0") {
            return orientacionTiff(substr($jpeg, $pos + 10, max(0, $tamano - 8)));
        }
        $pos += 2 + $tamano;
    }
    return 1;
}

/** La etiqueta Orientation de una cabecera TIFF (la que va dentro del bloque Exif). */
function orientacionTiff(string $tiff): int
{
    $largo = strlen($tiff);
    if ($largo < 8) {
        return 1;
    }
    [$f16, $f32] = match (substr($tiff, 0, 2)) {
        'II' => ['v', 'V'], // little endian (Intel)
        'MM' => ['n', 'N'], // big endian (Motorola)
        default => [null, null],
    };
    if ($f16 === null) {
        return 1;
    }
    $ifd = unpack($f32, substr($tiff, 4, 4))[1];
    if ($ifd < 8 || $ifd + 2 > $largo) {
        return 1;
    }
    $entradas = unpack($f16, substr($tiff, $ifd, 2))[1];
    for ($i = 0; $i < $entradas; $i++) {
        $entrada = $ifd + 2 + $i * 12;
        if ($entrada + 12 > $largo) {
            return 1;
        }
        if (unpack($f16, substr($tiff, $entrada, 2))[1] === 0x0112) {
            $valor = unpack($f16, substr($tiff, $entrada + 8, 2))[1];
            return $valor >= 1 && $valor <= 8 ? $valor : 1;
        }
    }
    return 1;
}

/** Gira o da la vuelta a la foto según su orientación EXIF (como hace Thumbnailator en el Java). */
function ponerDerecha(GdImage $imagen, int $orientacion): GdImage
{
    // imagerotate() gira en sentido contrario a las agujas del reloj
    if (in_array($orientacion, [2, 4, 5, 7], true)) {
        imageflip($imagen, $orientacion === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
    }
    $grados = match ($orientacion) {
        3 => 180,
        5, 8 => 90,
        6, 7 => 270,
        default => 0,
    };
    if ($grados === 0) {
        return $imagen;
    }
    $girada = imagerotate($imagen, $grados, 0);
    if ($girada === false) {
        throw fotoIlegible();
    }
    return $girada;
}

/** Como mucho 1600 px de lado, sin deformarla, y pintada sobre fondo blanco (el JPEG no tiene transparencia). */
function reducirSobreBlanco(GdImage $imagen): GdImage
{
    if (!imageistruecolor($imagen)) {
        imagepalettetotruecolor($imagen); // los PNG con paleta: así su transparencia se mezcla bien
    }
    $ancho = imagesx($imagen);
    $alto = imagesy($imagen);
    $escala = min(1.0, IMAGEN_LADO_MAXIMO / max($ancho, $alto));
    $nuevoAncho = max(1, (int) round($ancho * $escala));
    $nuevoAlto = max(1, (int) round($alto * $escala));

    $lienzo = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
    imagefilledrectangle($lienzo, 0, 0, $nuevoAncho - 1, $nuevoAlto - 1, imagecolorallocate($lienzo, 255, 255, 255));
    imagealphablending($lienzo, true);
    imagecopyresampled($lienzo, $imagen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
    return $lienzo;
}

/** La imagen en JPEG (calidad 85, como el Java): sin EXIF ni nada del archivo original. */
function codificarJpeg(GdImage $imagen): string
{
    ob_start();
    try {
        $ok = imagejpeg($imagen, null, IMAGEN_CALIDAD_JPEG);
    } finally {
        $jpeg = (string) ob_get_clean();
    }
    if (!$ok || $jpeg === '') {
        throw new RuntimeException('No se pudo codificar la foto en JPEG');
    }
    return $jpeg;
}
