<?php
declare(strict_types=1);

/*
 * Pruebas independientes de la parte 8. No necesitan MySQL ni el hosting:
 * usan una carpeta temporal y la configuración CONFIG_JERSEYS.
 *
 * Ejecutar desde la raíz del repositorio:
 *     php pruebas/imagenes/casos.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!extension_loaded('gd')) {
    fwrite(STDERR, "FALLO: las pruebas de la parte 8 necesitan la extensión GD.\n");
    exit(2);
}

$temporal = sys_get_temp_dir() . '/jerseys-imagenes-' . bin2hex(random_bytes(8));
$carpetaFotos = $temporal . '/imagenes';
if (!mkdir($temporal, 0700, true)) {
    fwrite(STDERR, "No se pudo crear la carpeta temporal de las pruebas.\n");
    exit(2);
}
$configPruebas = $temporal . '/config.php';
$config = [
    'url_publica' => 'http://localhost:8080',
    'imagenes' => [
        'directorio' => $carpetaFotos,
        'url_base' => '/imagenes/',
    ],
];
file_put_contents($configPruebas, '<?php return ' . var_export($config, true) . ';');
putenv('CONFIG_JERSEYS=' . $configPruebas);

register_shutdown_function(static function () use ($temporal): void {
    if (!is_dir($temporal)) {
        return;
    }
    $iterador = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temporal, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterador as $elemento) {
        $elemento->isDir() ? @rmdir($elemento->getPathname()) : @unlink($elemento->getPathname());
    }
    @rmdir($temporal);
});

require_once __DIR__ . '/../../src/nucleo/arranque.php';
require_once __DIR__ . '/../../src/imagenes/imagenes.php';

$fallos = 0;
$pasados = 0;

function caso(string $nombre, callable $prueba): void
{
    global $fallos, $pasados;
    try {
        $prueba();
        $pasados++;
        echo "OK    $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "FALLO $nombre: {$e->getMessage()}\n";
    }
}

function exigir(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

function esperarErrorFoto(string $contenido, string $codigo): void
{
    try {
        procesarImagen($contenido);
    } catch (FotoNoValida $e) {
        exigir($e->codigo === $codigo, "Se esperaba $codigo y llegó {$e->codigo}");
        return;
    }
    throw new RuntimeException("Se esperaba FotoNoValida($codigo)");
}

/** Crea una PNG con fondo transparente y un rectángulo rojo opaco. */
function pngPrueba(int $ancho, int $alto): string
{
    $imagen = imagecreatetruecolor($ancho, $alto);
    imagealphablending($imagen, false);
    imagesavealpha($imagen, true);
    $transparente = imagecolorallocatealpha($imagen, 0, 0, 0, 127);
    imagefilledrectangle($imagen, 0, 0, $ancho - 1, $alto - 1, $transparente);
    imagealphablending($imagen, true);
    $rojo = imagecolorallocate($imagen, 220, 20, 30);
    imagefilledrectangle($imagen, 40, 40, min($ancho - 1, 120), min($alto - 1, 120), $rojo);
    ob_start();
    imagepng($imagen);
    $contenido = (string) ob_get_clean();
    imagedestroy($imagen);
    return $contenido;
}

/** Crea una JPEG válida. */
function jpegPrueba(int $ancho, int $alto): string
{
    $imagen = imagecreatetruecolor($ancho, $alto);
    $fondo = imagecolorallocate($imagen, 30, 80, 140);
    imagefilledrectangle($imagen, 0, 0, $ancho - 1, $alto - 1, $fondo);
    ob_start();
    imagejpeg($imagen, null, 90);
    $contenido = (string) ob_get_clean();
    imagedestroy($imagen);
    return $contenido;
}

/** Añade un APP1 EXIF con Orientation y una etiqueta GPS simulada. */
function jpegConExifPrueba(string $jpeg, int $orientacion): string
{
    // TIFF little-endian: IFD0 (Orientation + GPSInfoIFDPointer) y un GPS IFD con GPSVersionID.
    $desplazamientoGps = 8 + 2 + (2 * 12) + 4;
    $ifd0 = pack('v', 2)
        . pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', $orientacion) . pack('v', 0)
        . pack('v', 0x8825) . pack('v', 4) . pack('V', 1) . pack('V', $desplazamientoGps)
        . pack('V', 0);
    $gpsIfd = pack('v', 1)
        . pack('v', 0x0000) . pack('v', 1) . pack('V', 4) . pack('C4', 2, 3, 0, 0)
        . pack('V', 0);
    $tiff = 'II' . pack('v', 42) . pack('V', 8) . $ifd0 . $gpsIfd;
    $payload = "Exif\0\0" . $tiff;
    $longitudSegmento = strlen($payload) + 2;
    return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', $longitudSegmento) . $payload . substr($jpeg, 2);
}

/** PNG mínimo con cabecera IHDR, suficiente para comprobar el límite sin reservar 50 MP. */
function pngCabeceraPrueba(int $ancho, int $alto): string
{
    $chunk = static function (string $tipo, string $datos): string {
        $contenido = $tipo . $datos;
        return pack('N', strlen($datos)) . $contenido . hash('crc32b', $contenido, true);
    };
    $ihdr = pack('N2', $ancho, $alto) . pack('C5', 8, 2, 0, 0, 0);
    // IDAT contiene los datos de un píxel. getimagesize solo lee la cabecera; el procesador
    // debe rechazar las dimensiones por el límite de píxeles antes de intentar decodificarlo.
    $idat = gzcompress("\0\x00\x00\x00");
    return "\x89PNG\r\n\x1A\n"
        . $chunk('IHDR', $ihdr)
        . $chunk('IDAT', $idat)
        . $chunk('IEND', '');
}

$nombreFoto = '123e4567-e89b-42d3-a456-426614174000.jpg';

caso('Archivo vacío: FOTO_VACIA', static function (): void {
    esperarErrorFoto('', 'FOTO_VACIA');
});

caso('Contenido que no es JPG ni PNG: FORMATO_NO_VALIDO', static function (): void {
    esperarErrorFoto('esto no es una fotografía', 'FORMATO_NO_VALIDO');
});

caso('Cabecera JPG reconocible pero imagen ilegible: FOTO_ILEGIBLE', static function (): void {
    esperarErrorFoto("\xFF\xD8\xFF\x00datos rotos", 'FOTO_ILEGIBLE');
});

caso('Imagen con menos de 200 px en un lado: FOTO_DEMASIADO_PEQUENA', static function (): void {
    esperarErrorFoto(pngPrueba(150, 300), 'FOTO_DEMASIADO_PEQUENA');
});

caso('Imagen de más de 50 millones de píxeles: FOTO_DEMASIADO_GRANDE', static function (): void {
    esperarErrorFoto(pngCabeceraPrueba(10000, 6000), 'FOTO_DEMASIADO_GRANDE');
});

caso('JPG válido se conserva como JPEG', static function (): void {
    $jpeg = procesarImagen(jpegPrueba(400, 300));
    $datos = getimagesizefromstring($jpeg);
    exigir($datos !== false && $datos[2] === IMAGETYPE_JPEG, 'El resultado no es un JPEG válido');
    exigir($datos[0] === 400 && $datos[1] === 300, 'Se han alterado las dimensiones de la imagen');
});

caso('PNG válido se convierte a JPEG', static function (): void {
    $jpeg = procesarImagen(pngPrueba(400, 300));
    $datos = getimagesizefromstring($jpeg);
    exigir($datos !== false && $datos[2] === IMAGETYPE_JPEG, 'El PNG no se convirtió a JPEG');
});

caso('PNG transparente se compone sobre fondo blanco', static function (): void {
    $jpeg = procesarImagen(pngPrueba(400, 300));
    $imagen = imagecreatefromstring($jpeg);
    exigir($imagen instanceof GdImage, 'No se pudo abrir el JPEG resultante');
    $color = imagecolorat($imagen, 10, 10);
    $rojo = ($color >> 16) & 0xFF;
    $verde = ($color >> 8) & 0xFF;
    $azul = $color & 0xFF;
    imagedestroy($imagen);
    exigir($rojo >= 245 && $verde >= 245 && $azul >= 245, 'La zona transparente no quedó blanca');
});

caso('Imagen grande se reduce a un máximo de 1600 px', static function (): void {
    $jpeg = procesarImagen(jpegPrueba(2000, 1000));
    $datos = getimagesizefromstring($jpeg);
    exigir($datos !== false && $datos[0] === 1600 && $datos[1] === 800, 'La foto no se redujo a 1600x800');
});

caso('JPEG de móvil: aplica orientación EXIF 6 y elimina los metadatos GPS', static function (): void {
    $original = jpegConExifPrueba(jpegPrueba(300, 400), 6);
    exigir(imagenOrientacionExif($original) === 6, 'No se ha leído la orientación EXIF');
    exigir(str_contains($original, "Exif\0\0"), 'La foto de prueba no contiene EXIF');
    $jpeg = procesarImagen($original);
    $datos = getimagesizefromstring($jpeg);
    exigir($datos !== false && $datos[0] === 400 && $datos[1] === 300, 'No se ha aplicado el giro EXIF');
    exigir(!str_contains($jpeg, "Exif\0\0"), 'El resultado conserva el bloque EXIF');
});

caso('guardarImagen crea el archivo en la carpeta configurada', static function () use ($nombreFoto): void {
    $jpeg = procesarImagen(jpegPrueba(400, 300));
    guardarImagen($nombreFoto, $jpeg);
    exigir(is_file(config('imagenes.directorio') . DIRECTORY_SEPARATOR . $nombreFoto), 'No se creó el archivo');
});

caso('urlImagen construye la URL pública esperada', static function () use ($nombreFoto): void {
    exigir(
        urlImagen($nombreFoto) === 'http://localhost:8080/imagenes/' . $nombreFoto,
        'URL devuelta: ' . urlImagen($nombreFoto)
    );
});

caso('borrarImagen elimina el archivo y tolera que ya no exista', static function () use ($nombreFoto): void {
    borrarImagen($nombreFoto);
    exigir(!is_file(config('imagenes.directorio') . DIRECTORY_SEPARATOR . $nombreFoto), 'El archivo no se borró');
    borrarImagen($nombreFoto);
});

caso('No permite path traversal al consultar una URL', static function (): void {
    try {
        urlImagen('../../config.php');
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Se aceptó un nombre con ../');
});

caso('No permite path traversal al borrar archivos', static function (): void {
    try {
        borrarImagen('../../config.php');
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Se aceptó un nombre con ../');
});

caso('.htaccess bloquea PHP y añade cabeceras seguras', static function (): void {
    $archivo = __DIR__ . '/../../imagenes/.htaccess';
    $contenido = file_get_contents($archivo);
    exigir(is_string($contenido), 'No existe imagenes/.htaccess');
    foreach (['php[0-9]*', 'phtml', 'phar', 'Require all denied', 'max-age=300', 'nosniff'] as $texto) {
        exigir(str_contains($contenido, $texto), "Falta '$texto' en imagenes/.htaccess");
    }
});

echo "\nResultado: $pasados pruebas correctas; $fallos fallidas.\n";
exit($fallos === 0 ? 0 : 1);
